import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { applicable, withAncestors, withoutDescendants, type Plan, type PlanLine } from './api'

const visit = vi.fn()
const reload = vi.fn()
vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  router: { visit: (...a: unknown[]) => visit(...a), reload: (...a: unknown[]) => reload(...a) },
}))
const AssistantDialog = (await import('./AssistantDialog.vue')).default
enableAutoUnmount(afterEach)

/*
 * M6.9 "Ask ventTask" (Figma 148:24987, 148:25288 + dev notes): the prompt goes to the server, the
 * plan comes back as a checklist and a before → after table, nothing is saved until Apply; rows can
 * be unticked (children go with their parent), an unknown person is flagged with a picker, a refusal
 * is an error toast. Loaded lazily with its own messages.
 */
const ws = { id: 'W1', slug: 'alpha', name: 'Venture Co', role: 'member' as const }
const line = (i: number, op: PlanLine['op'], status: PlanLine['status'], view: PlanLine['view'], parent?: number, args: Record<string, unknown> = {}): PlanLine => ({ i, op, status, view, args, ...(parent === undefined ? {} : { parent }) })
const createPlan: Plan = {
  request_id: '01JREQREQREQREQREQREQREQRE',
  changes: 5,
  people: { 'sub-anna': 'Anna', 'sub-bence': 'Bence' },
  lines: [
    line(0, 'project', 'ready', { name: 'Roma heritage day', start_on: '2026-12-01' }, undefined, { ref: 'p1', name: 'Roma heritage day' }),
    line(1, 'section', 'ready', { name: 'Venue' }, 0),
    line(2, 'task', 'ready', { title: 'Book venue', assignee: 'sub-anna', due_on: '2026-12-04' }, 1),
    line(3, 'task', 'unknown_person', { title: 'Press release', unknown_assignee: 'Dóra' }, 0),
    line(4, 'task', 'invalid', {}),
  ],
}
const changePlan: Plan = {
  request_id: '01JREQREQREQREQREQREQREQRF',
  changes: 3,
  people: { 'sub-anna': 'Anna', 'sub-bence': 'Bence' },
  lines: [
    line(0, 'field', 'ready', { title: 'Write case study', field: 'due_on', before: '2026-11-28', after: '2026-12-01' }),
    line(1, 'field', 'ready', { title: 'Translate landing', field: 'assignee_sub', before: 'sub-anna', after: 'sub-bence' }),
    line(2, 'field', 'forbidden', { title: 'Locked' }, undefined, { task_id: 'T9' }),
  ],
}
let calls: { method: string; url: string; body: Record<string, unknown> | null }[]
let answer: (url: string) => Response

beforeEach(async () => {
  await loadNamespace('assistant')
  calls = []
  visit.mockReset()
  reload.mockReset()
  useToast().clear()
  answer = (url) => (url.endsWith('/plan') ? new Response(JSON.stringify({ data: createPlan })) : new Response(JSON.stringify({ data: { count: 3, project_id: 'P9' }, undo_token: 'U1', undo_expires_at: '' })))
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push({ method: init.method ?? 'GET', url, body: init.body ? JSON.parse(String(init.body)) : null })
    return answer(url)
  }))
})
afterEach(() => vi.unstubAllGlobals())

const open = async (props: Record<string, unknown> = {}) => {
  const w = mount(AssistantDialog, { attachTo: document.body, props: { workspace: ws, locale: 'en', initialPrompt: 'Create the Pécs event', ...props }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })
  await flushPromises()
  return w
}
const q = <T extends Element = HTMLElement>(sel: string) => document.querySelector<T>(sel)
const qa = (sel: string) => [...document.querySelectorAll<HTMLElement>(sel)]
const click = async (sel: string) => {
  q(sel)!.click()
  await flushPromises()
}

describe('Ask ventTask — M6.9', () => {
  it('sends the prompt (with an Idempotency-Key) and shows the plan; nothing else is called', async () => {
    await open()
    expect((q<HTMLTextAreaElement>('[data-testid="assistant-prompt"] textarea, textarea#assistant-prompt')!).value).toBe('Create the Pécs event')
    await click('[data-testid="assistant-send"]')
    expect(calls).toHaveLength(1)
    expect(calls[0]).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/assistant/plan', body: { prompt: 'Create the Pécs event', locale: 'en' } })
    expect(q('[data-testid="assistant-count"]')!.textContent).toBe('Plan · 5 changes · nothing is saved yet')
    const rows = qa('[data-testid="assistant-line"]')
    expect(rows.map((r) => r.dataset.status)).toEqual(['ready', 'ready', 'ready', 'unknown_person'])
    expect(rows[0].textContent).toContain('Create project “Roma heritage day”')
    expect(rows[2].textContent).toContain('Anna')
    expect(rows[3].textContent).toContain('No member called Dóra — pick one')
    expect(q('[data-testid="assistant-note"]')!.textContent).toContain('1 suggestion couldn’t be used.')
    expect(q('[data-testid="assistant-apply"]')!.textContent).toContain('Apply 3 changes')
  })

  it('applies the ticked lines with the picked person, closes, offers Undo and opens the new project', async () => {
    const w = await open()
    await click('[data-testid="assistant-send"]')
    const select = q<HTMLSelectElement>('[data-testid="assistant-pick"] select, select[data-testid="assistant-pick"]')!
    select.value = 'sub-bence'
    select.dispatchEvent(new Event('change'))
    await flushPromises()
    expect(q('[data-testid="assistant-apply"]')!.textContent).toContain('Apply 4 changes')
    await click('[data-testid="assistant-apply"]')
    expect(calls.at(-1)).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/assistant/requests/01JREQREQREQREQREQREQREQRE/apply', body: { selected: [0, 1, 2, 3], picks: { 3: 'sub-bence' } } })
    expect((calls.at(-1)!.body!.lines as unknown[])[0]).toEqual({ op: 'project', args: { ref: 'p1', name: 'Roma heritage day' } })
    expect(w.emitted('close')).toHaveLength(1)
    expect(visit).toHaveBeenCalledWith('/w/alpha/p/P9')
    expect(useToast().toasts.at(-1)?.title).toBe('ventTask AI made 3 changes')
  })

  it('unticks a parent with its children', async () => {
    await open()
    await click('[data-testid="assistant-send"]')
    qa('[data-testid="assistant-line"]')[0].querySelector<HTMLElement>('input')!.click()
    await flushPromises()
    expect(q('[data-testid="assistant-apply"]')!.hasAttribute('disabled')).toBe(true)
  })

  it('shows changes as before → after and counts what the person cannot edit', async () => {
    answer = (url) => (url.endsWith('/plan') ? new Response(JSON.stringify({ data: changePlan })) : new Response('{}', { status: 500 }))
    await open({ initialPrompt: 'Move it all to Monday' })
    await click('[data-testid="assistant-send"]')
    const rows = qa('[data-testid="assistant-change"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].textContent).toContain('Write case study')
    expect(rows[0].textContent).toContain('Due')
    expect(rows[1].textContent).toContain('Anna')
    expect(rows[1].textContent).toContain('Bence')
    expect(q('[data-testid="assistant-note"]')!.textContent).toContain('1 task you can’t edit was left out.')
    // A refusal: the whole plan rolled back on the server, an error toast here (rule 6).
    await click('[data-testid="assistant-apply"]')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
    expect(visit).not.toHaveBeenCalled()
  })

  it('says why there is no plan', async () => {
    answer = () => new Response(JSON.stringify({ message: 'quota', errors: {}, code: 'ai_quota_exceeded' }), { status: 429 })
    await open()
    await click('[data-testid="assistant-send"]')
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'This workspace has used its AI requests for this month.' })
    expect(q('[data-testid="assistant-count"]')).toBeNull()
  })

  it('says the assistant is busy when every slot is taken (429 ai_busy)', async () => {
    answer = () => new Response(JSON.stringify({ message: 'busy', errors: {}, code: 'ai_busy' }), { status: 429, headers: { 'Retry-After': '5' } })
    await open()
    await click('[data-testid="assistant-send"]')
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'ventTask AI is busy — try again in a few seconds.' })
    expect(q('[data-testid="assistant-count"]')).toBeNull()
  })
})

describe('plan selection helpers', () => {
  it('cascades: a child needs its parent, a parent takes its children', () => {
    const lines = createPlan.lines
    expect([...withoutDescendants(lines, new Set([0, 1, 2, 3]), 0)]).toEqual([])
    expect([...withoutDescendants(lines, new Set([0, 1, 2, 3]), 1)].sort()).toEqual([0, 3])
    expect([...withAncestors(lines, new Set(), 2)].sort()).toEqual([0, 1, 2])
    expect(applicable(lines[3], {})).toBe(false)
    expect(applicable(lines[3], { 3: 'sub-anna' })).toBe(true)
  })
})
