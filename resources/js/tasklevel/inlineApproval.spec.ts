import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { reactive } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import DayApproval from './DayApproval.vue'
import InboxApproval from './InboxApproval.vue'
import { dropUndo } from './approvalUndo'

/*
 * M6.10 — approvals everywhere (Figma 153:25694; dev notes 1–2 of 153:25985): the My Day row and the
 * Inbox item decide inline through the panel's one endpoint and optional comment; after the decision
 * the row shows the result, who and why, and Undo for the server's 60 s; the requester's rejected
 * one offers "Ask again".
 */
let calls: [string, string, unknown, Record<string, string>][]
let refuse = 0
enableAutoUnmount(afterEach)
beforeEach(async () => {
  calls = []
  refuse = 0
  await loadNamespace('approvals')
  dropUndo('T1')
  useToast().clear()
  vi.stubGlobal('matchMedia', (q: string) => ({ matches: wide && q.includes('1024'), addEventListener: () => undefined, removeEventListener: () => undefined }))
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const body = init.body ? JSON.parse(String(init.body)) : null
    calls.push([init.method ?? 'GET', url, body, (init.headers ?? {}) as Record<string, string>])
    if (refuse) return new Response(JSON.stringify({ message: 'no', code: null }), { status: refuse })
    if (url.endsWith('/approval')) return new Response(JSON.stringify({ data: { id: 'T1', title: 'Approve brand guide v2', version: 2, completed: body.decision === 'approved', approval_status: body.decision, approval_decided_by: 'me', approval_decided_at: '2026-12-01T13:02:00Z', approval_comment: body.comment ?? null }, undo_token: 'U1' }))
    if (url.endsWith('/ask-again')) return new Response(JSON.stringify({ data: { id: 'T1', title: 'Approve brand guide v2', version: 3, completed: false, approval_status: 'pending', approval_decided_by: null, approval_decided_at: null, approval_comment: null } }))
    if (url.startsWith('/api/v1/undo/')) return new Response(JSON.stringify({ ok: true }))
    return new Response('{}')
  }))
})
afterEach(() => vi.unstubAllGlobals())
let wide = true

const item = (over: Record<string, unknown> = {}) => reactive({
  id: 'T1', title: 'Approve brand guide v2', version: 1, completed: false, type: 'approval', assignee_sub: 'me', created_by: 'anna',
  approval_status: 'pending', approval_decided_by: null, approval_decided_at: null, approval_comment: null, workspace: { slug: 'alpha' }, ...over,
})
const day = (task = item(), locale = 'en') => mount(DayApproval, {
  props: { item: task as never, href: '/w/alpha?task=T1', me: 'me', people: { anna: 'Anna Kovács', tamas: 'Tamás Vezér' }, meta: ['Marketing Q4'], due: 'Dec 2', locale, timeZone: 'UTC' },
  global: { provide: { [I18N_KEY as symbol]: createI18n(locale) } },
})

describe('My Day approval row', () => {
  it('waiting for me: the meta line and Approve · Changes · Reject inline from 1024 px', async () => {
    wide = true
    const w = day()
    await flushPromises()
    expect(w.text()).toContain('Marketing Q4 · asked by Anna Kovács · due Dec 2')
    expect(w.findAll('[data-testid^="approval-"]').map((b) => b.text())).toEqual(expect.arrayContaining(['Approve', 'Changes', 'Reject']))
  })

  it('below 1024 px one "Decide" opens the bar', async () => {
    wide = false
    const w = day()
    await flushPromises()
    expect(w.find('[data-testid="approval-approve"]').exists()).toBe(false)
    await w.get('[data-testid="approval-decide"]').trigger('click')
    expect(w.find('[data-testid="approval-approve"]').exists()).toBe(true)
    wide = true
  })

  it('decides with the optional comment (If-Match), then shows the result with Undo; Undo takes it back', async () => {
    const task = item()
    const w = day(task)
    await flushPromises()
    await w.get('[data-testid="approval-changes"]').trigger('click')
    await w.get('[data-testid="approval-comment"]').setValue('Fix the hero crop')
    await w.get('form').trigger('submit')
    await flushPromises()
    const [method, url, body, headers] = calls[0]!
    expect([method, url, body, headers['If-Match']]).toEqual(['POST', '/api/v1/w/alpha/tasks/T1/approval', { decision: 'changes_requested', comment: 'Fix the hero crop' }, '"1"'])
    expect(w.get('[data-testid="approval-outcome"]').text()).toContain('You asked for changes · “Fix the hero crop”')
    expect(w.text()).toContain('Changes requested')
    await w.get('[data-testid="approval-undo"]').trigger('click')
    await flushPromises()
    expect(calls.at(-1)![1]).toBe('/api/v1/undo/U1')
    expect(task.approval_status).toBe('pending')
    expect(task.version).toBe(3) // the Undo was a write too: the next decision's If-Match is right at once
    expect(w.find('[data-testid="approval-approve"]').exists()).toBe(true)
  })

  it('jumps back with an error toast when the server refuses (never silent)', async () => {
    refuse = 500
    const task = item()
    const w = day(task)
    await flushPromises()
    await w.get('[data-testid="approval-approve"]').trigger('click')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(task.approval_status).toBe('pending')
    expect(useToast().toasts.some((x) => x.variant === 'error')).toBe(true)
  })

  it('the requester sees a rejection with the reason and asks again', async () => {
    const task = item({ assignee_sub: 'tamas', created_by: 'me', approval_status: 'rejected', approval_decided_by: 'tamas', approval_decided_at: '2026-12-01T13:02:00Z', approval_comment: 'Out of scope this quarter', version: 2 })
    const w = day(task)
    await flushPromises()
    expect(w.text()).toContain('Rejected by Tamás Vezér · “Out of scope this quarter”')
    expect(w.text()).toContain('Rejected')
    expect(w.find('[data-testid="approval-undo"]').exists()).toBe(false)
    await w.get('[data-testid="approval-ask-again"]').trigger('click')
    await flushPromises()
    expect(calls[0]!.slice(0, 2)).toEqual(['POST', '/api/v1/w/alpha/tasks/T1/approval/ask-again'])
    expect(task.approval_status).toBe('pending')
  })

  it('speaks Hungarian', async () => {
    const w = day(item(), 'hu')
    await flushPromises()
    expect(w.text()).toContain('kérte: Anna Kovács')
    expect(w.text()).toContain('Jóváhagyás')
  })
})

describe('Inbox approval item', () => {
  const inbox = (task = item({ note: 'Logo spacing fixed, please check page 4.' })) => mount(InboxApproval, {
    props: { task: task as never, slug: 'alpha', actor: 'Anna', me: 'me', locale: 'en', timeZone: 'UTC', when: '2 h', createdAt: '2026-12-01T11:00:00Z' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
  it('asks, quotes the request note and offers Approve · Request changes · Reject · Open', async () => {
    const w = inbox()
    await flushPromises()
    expect(w.text()).toContain('Anna asked you to approve “Approve brand guide v2”')
    expect(w.text()).toContain('“Logo spacing fixed, please check page 4.”')
    expect(w.findAll('button').map((b) => b.text())).toEqual(expect.arrayContaining(['Approve', 'Request changes', 'Reject', 'Open']))
    await w.get('[data-testid="approval-open"]').trigger('click')
    expect(w.emitted('open')).toHaveLength(1)
  })
  it('approves through the same endpoint and shows "You approved" with Undo', async () => {
    const w = inbox()
    await flushPromises()
    await w.get('[data-testid="approval-approve"]').trigger('click')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(calls[0]!.slice(0, 3)).toEqual(['POST', '/api/v1/w/alpha/tasks/T1/approval', { decision: 'approved' }])
    expect(w.text()).toContain('You approved · Dec 1')
    expect(w.find('[data-testid="approval-undo"]').exists()).toBe(true)
  })
})
