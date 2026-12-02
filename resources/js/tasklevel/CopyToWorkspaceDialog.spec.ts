import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import CopyToWorkspaceDialog from './CopyToWorkspaceDialog.vue'
import { otherWorkspaces } from './copyWorkspace'

enableAutoUnmount(afterEach)

/*
 * M7.13 (ADR-0026; Figma 167:26646 + dev notes 1–5): the target is one of my other workspaces (the
 * server's list), its projects come from it ("View only" ones block inline), Copy task posts once with
 * an Idempotency-Key — success "Copied to …" with Open, skipped fields named in an info toast, a
 * failure a danger toast whose Retry resends the same attempt.
 */
const workspaces = [
  { id: '01JWSA0000000000000000000A', slug: 'acme', name: 'Acme Studio', role: 'member' as const },
  { id: '01JWSB0000000000000000000B', slug: 'labs', name: 'Venture Labs', role: 'member' as const },
]
const destinations = {
  projects: [
    { id: '01JPRJ000000000000000000OP', name: 'Ops board', can_add: false, sections: [{ id: '01JSEC000000000000000000OA', name: 'Backlog' }] },
    { id: '01JPRJ000000000000000000Q1', name: 'Q1 launches', can_add: true, sections: [{ id: '01JSEC000000000000000000TD', name: 'To do' }, { id: '01JSEC000000000000000000IP', name: 'In progress' }] },
  ],
}
const answer = {
  data: { id: '01JTSK00000000000000000NEW', workspace: { id: workspaces[1].id, slug: 'labs', name: 'Venture Labs' }, project: { id: '01JPRJ000000000000000000Q1', name: 'Q1 launches' }, section: { id: '01JSEC000000000000000000TD', name: 'To do' }, tasks: 4 },
  skipped: { labels: [], fields: ['Budget (€)', 'Client'], assignees: 2 },
  undo_token: 'U1',
  undo_expires_at: '',
}
let calls: { method: string; url: string; body: Record<string, unknown> | null; key: string | null }[]
let copyStatus: number

beforeEach(async () => {
  await loadNamespace('projectops')
  calls = []
  copyStatus = 201
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const headers = (init.headers ?? {}) as Record<string, string>
    calls.push({ method: init.method ?? 'GET', url, body: init.body ? JSON.parse(String(init.body)) : null, key: headers['Idempotency-Key'] ?? null })
    if (url.endsWith('/copy-destinations')) return new Response(JSON.stringify(destinations))
    return copyStatus === 201
      ? new Response(JSON.stringify(answer), { status: 201 })
      : new Response(JSON.stringify({ message: 'x', errors: {}, code: copyStatus === 403 ? 'copy_project_read_only' : 'server_error' }), { status: copyStatus })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const open = async () => {
  const w = mount(CopyToWorkspaceDialog, {
    attachTo: document.body,
    props: { slug: 'acme', task: { id: '01JTSK0000000000000000SRC1', title: 'Translate landing to DE, RU, ES' }, subtasks: 3, workspaces },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
  await flushPromises()
  return w
}
const q = <T extends Element = HTMLElement>(sel: string) => document.querySelector<T>(sel)
const pick = async (sel: string, value: string) => {
  const select = q<HTMLSelectElement>(`${sel} select, select${sel}`)!
  select.value = value
  select.dispatchEvent(new Event('change'))
  await flushPromises()
}

describe('Copy to another workspace — M7.13 (Figma 167:26646)', () => {
  it('offers only my other workspaces; the current one is shown but not chosen; reads the projects of the target', async () => {
    expect(otherWorkspaces(workspaces, 'acme').map((w) => w.slug)).toEqual(['labs'])
    await open()
    const options = [...q<HTMLSelectElement>('[data-testid="copy-workspace-target"] select, select[data-testid="copy-workspace-target"]')!.options]
    expect(options.map((o) => [o.textContent?.trim(), o.disabled])).toEqual([['Venture Labs', false], ['Acme Studio — current workspace', true]])
    expect(calls[0]).toMatchObject({ method: 'GET', url: '/api/v1/w/labs/copy-destinations' })
    // The first project I may add to, its first section; all options on; the fixed info box.
    expect(q<HTMLSelectElement>('[data-testid="copy-workspace-project"] select, select[data-testid="copy-workspace-project"]')!.value).toBe('01JPRJ000000000000000000Q1')
    expect(q('[data-testid="copy-workspace-dialog"]')!.textContent).toContain('Subtasks (3)')
    expect(q('[data-testid="copy-workspace-dialog"]')!.textContent).toContain('@mentions and task links become plain text.')
  })

  it('blocks a "View only" project with an inline error', async () => {
    await open()
    await pick('[data-testid="copy-workspace-project"]', '01JPRJ000000000000000000OP')
    expect(q('[data-testid="copy-workspace-readonly"]')!.textContent).toContain('You can’t add tasks to “Ops board”. Pick another project.')
    expect(q<HTMLButtonElement>('[data-testid="copy-workspace-submit"]')!.disabled).toBe(true)
  })

  it('copies with an Idempotency-Key; success says where, with Open; skipped fields are named', async () => {
    const w = await open()
    q<HTMLButtonElement>('[data-testid="copy-workspace-submit"]')!.click()
    await flushPromises()

    const post = calls.find((c) => c.method === 'POST')!
    expect(post).toMatchObject({
      url: '/api/v1/w/acme/tasks/01JTSK0000000000000000SRC1/copy-to-workspace',
      body: { workspace_id: workspaces[1].id, project_id: '01JPRJ000000000000000000Q1', section_id: '01JSEC000000000000000000TD', options: { subtasks: true, description: true, labels: true, custom_fields: true, due_dates: true } },
    })
    expect(post.key).toMatch(/^[0-9a-f-]{36}$/)
    expect(w.emitted('close')).toHaveLength(1)
    const toasts = useToast().toasts
    expect(toasts.map((x) => [x.variant, x.title, x.description])).toEqual([
      ['success', 'Copied to Venture Labs', 'Q1 launches · To do — opens in that workspace.'],
      ['info', '2 custom fields skipped', '“Budget (€)” and “Client” couldn’t be matched there.'],
      ['info', '2 assignees left out', 'Only members of that workspace who can see the task stay assigned.'],
    ])
    expect(toasts[0].action?.label).toBe('Open')
  })

  it('says a failure with Retry, which sends the same attempt again (one copy at most)', async () => {
    copyStatus = 500
    await open()
    q<HTMLButtonElement>('[data-testid="copy-workspace-submit"]')!.click()
    await flushPromises()
    const failed = useToast().toasts.at(-1)!
    expect([failed.variant, failed.title, failed.description, failed.action?.label]).toEqual(['error', 'Couldn’t copy the task', 'Nothing was created. Try again.', 'Retry'])

    copyStatus = 201
    failed.action!.onAction()
    await flushPromises()
    const posts = calls.filter((c) => c.method === 'POST')
    expect(posts).toHaveLength(2)
    expect(posts[1].key).toBe(posts[0].key)
    expect(posts[1].body).toEqual(posts[0].body)
  })

  it('keeps the dialog open with the inline error when the project became read-only meanwhile', async () => {
    copyStatus = 403
    const w = await open()
    q<HTMLButtonElement>('[data-testid="copy-workspace-submit"]')!.click()
    await flushPromises()
    expect(w.emitted('close')).toBeUndefined()
    expect(q('[data-testid="copy-workspace-readonly"]')!.textContent).toContain('Q1 launches')
  })
})
