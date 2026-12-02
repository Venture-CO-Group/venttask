import { expect, test, type Page } from '@playwright/test'
import * as Y from 'yjs'
import { call, cleanUp, getTask, newProject, newTask, unique, workspace } from './support/app'

/**
 * M7.10 (ADR-0024), behind venttask.features.crdt (skipped while it is off — the endpoints are 404):
 * two browser contexts edit one task description through the CRDT log at the same time. Each
 * context is one client — its own Y.Doc here in the runner, its own session in the browser; the
 * server only orders the opaque updates. Both end on the same text within a second; a checkpoint
 * off the allowlist is refused; a /v1 PATCH resets the epoch and the next edit starts from it.
 * (The task panel switches to this in M7.11; its Playwright run covers the UI in five languages.)
 */
const b64 = (bytes: Uint8Array) => Buffer.from(bytes).toString('base64')
const bytes = (text: string) => new Uint8Array(Buffer.from(text, 'base64'))

interface Client {
  page: Page
  doc: Y.Doc
  seq: number
  epoch: number
}

async function open(page: Page, base: string): Promise<Client> {
  const { status, json } = await call<{ data: { epoch: number; seq: number; updates: { seq: number; update: string }[] } }>(page, 'GET', base)
  expect(status).toBe(200)
  const doc = new Y.Doc()
  for (const u of json.data.updates) Y.applyUpdate(doc, bytes(u.update))
  return { page, doc, seq: json.data.seq, epoch: json.data.epoch }
}

async function type(client: Client, base: string, at: number, words: string) {
  const before = Y.encodeStateVector(client.doc)
  client.doc.getText('t').insert(Math.min(at, client.doc.getText('t').length), words)
  const update = Y.encodeStateAsUpdate(client.doc, before)
  const { status, json } = await call<{ data: { seq: number } }>(client.page, 'POST', `${base}/updates`, { epoch: client.epoch, client_update_id: crypto.randomUUID(), update: b64(update) })
  expect(status).toBe(201)
  return json.data.seq
}

async function pull(client: Client, base: string) {
  const { json } = await call<{ data: { seq: number; snapshot: { state: string } | null; updates: { seq: number; update: string }[] } }>(client.page, 'GET', `${base}/updates?epoch=${client.epoch}&after=${client.seq}`)
  if (json.data.snapshot) Y.applyUpdate(client.doc, bytes(json.data.snapshot.state))
  for (const u of json.data.updates) Y.applyUpdate(client.doc, bytes(u.update))
  client.seq = json.data.seq
}

test.describe('shared editing infrastructure (M7.10)', () => {
  test('two contexts type at once and converge; checkpoint allowlist; reset after a PATCH', async ({ page, browser }, info) => {
    test.skip(info.project.name === 'mobile', 'one pair of contexts is enough (API-level)')
    await page.goto('/me/workspaces')
    const ws = await workspace(page)
    const project = await newProject(page, ws.slug)
    const task = await newTask(page, ws.slug, { title: unique('Shared'), project_id: project.id })
    const base = `/api/v1/w/${ws.slug}/crdt/task_description/${task.id}`
    const probe = await call(page, 'GET', base)
    test.skip(probe.status === 404, 'venttask.features.crdt is off in this environment')

    const other = await browser.newContext({ storageState: 'tests/e2e/.auth/user.json', ignoreHTTPSErrors: true })
    const second = await other.newPage()
    await second.goto('/me/workspaces')
    const a = await open(page, base)
    const b = await open(second, base)

    // Both type at the same moment, neither has seen the other's change.
    const started = Date.now()
    await Promise.all([type(a, base, 0, 'Anna was here. '), type(b, base, 0, 'Bence too. ')])
    await Promise.all([pull(a, base), pull(b, base)])
    const ms = Date.now() - started
    expect(a.doc.getText('t').toString()).toBe(b.doc.getText('t').toString())
    expect(a.doc.getText('t').toString()).toContain('Anna was here.')
    expect(a.doc.getText('t').toString()).toContain('Bence too.')
    expect(ms, 'both contexts converge within the limit').toBeLessThan(Number(process.env.E2E_LATENCY_MS ?? (process.env.CI ? 3000 : 1000)))

    // The checkpoint is the canonical text: validated against the allowlist.
    const words = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })
    const bad = await call(page, 'POST', `${base}/checkpoint`, { epoch: a.epoch, seq: a.seq, description: { type: 'doc', content: [{ type: 'image', attrs: { src: 'https://evil.example/x.png' } }] } })
    expect(bad.status).toBe(422)
    const good = await call<{ data: { version: number } }>(page, 'POST', `${base}/checkpoint`, { epoch: a.epoch, seq: a.seq, description: words('Anna was here. Bence too.') })
    expect(good.status).toBe(200)
    const saved = await getTask(page, ws.slug, task.id)
    expect(JSON.stringify(saved.description)).toContain('Anna was here. Bence too.')

    // A write from elsewhere (the /v1 PATCH) starts a new epoch: the old one's writes are refused.
    const patched = await call(page, 'PATCH', `/api/v1/w/${ws.slug}/tasks/${task.id}`, { description: words('Replaced by the API') }, { 'If-Match': `"${saved.version}"`, 'If-Match-Description': `"${saved.description_version}"` })
    expect(patched.status).toBe(200)
    const late = await call<{ code: string; epoch: number }>(second, 'POST', `${base}/updates`, { epoch: b.epoch, client_update_id: crypto.randomUUID(), update: b64(Y.encodeStateAsUpdate(b.doc)) })
    expect(late.status).toBe(409)
    expect(late.json.code).toBe('crdt_epoch_changed')
    const restarted = await call<{ data: { epoch: number; updates: unknown[]; canonical: { description: unknown } } }>(second, 'GET', base)
    expect(restarted.json.data.epoch).toBe(b.epoch + 1)
    expect(restarted.json.data.updates).toEqual([])
    expect(JSON.stringify(restarted.json.data.canonical.description)).toContain('Replaced by the API')

    await other.close()
    await cleanUp(page)
  })
})
