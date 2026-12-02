import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { applicable, selectable, withAncestors, withoutDescendants, type Plan, type PlanLine } from './api'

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

const workspaceAdmin = { ...ws, role: 'admin' as const }

describe('Ask ventTask — M6.9 (Figma 148:24987, 148:25288; states 162:26520)', () => {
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
    expect(q('[data-testid="assistant-note"]')!.textContent).toContain('1 suggestion couldn’t be used.')
  })

  it('needs a person (162:26644): a warning step with "Pick a member", Apply disabled until resolved, counting the ticked steps', async () => {
    await open()
    await click('[data-testid="assistant-send"]')
    const person = q('[data-testid="assistant-person"]')!
    expect(person.textContent).toContain('“Press release” to “Dóra” — no match')
    expect(q('[data-testid="assistant-apply"]')!.textContent).toContain('Apply 3 of 4')
    expect(q('[data-testid="assistant-apply"]')!.hasAttribute('disabled')).toBe(true)
    expect(q('[data-testid="assistant-unresolved"]')!.textContent).toBe('Apply is disabled until every person is resolved.')
    // Unticking the step resolves it too.
    person.querySelector<HTMLElement>('input')!.click()
    await flushPromises()
    expect(q('[data-testid="assistant-apply"]')!.hasAttribute('disabled')).toBe(false)
    expect(q('[data-testid="assistant-unresolved"]')).toBeNull()
  })

  it('searches the members in the picker and applies the ticked lines with the picked person, then offers Undo and opens the new project', async () => {
    const w = await open()
    await click('[data-testid="assistant-send"]')
    await click('[data-testid="assistant-pick"]')
    const search = q<HTMLInputElement>('[data-testid="assistant-pick-search"] input, input[data-testid="assistant-pick-search"]')!
    expect(search.value).toBe('Dóra')
    search.value = 'ben'
    search.dispatchEvent(new Event('input'))
    await flushPromises()
    const options = qa('[data-testid="assistant-pick-option"]')
    expect(options.map((o) => o.querySelector('.ps__name')?.textContent)).toEqual(['Bence'])
    expect(document.body.textContent).not.toContain('@')
    options[0].click()
    await flushPromises()
    expect(q('[data-testid="assistant-pick"]')!.textContent).toContain('Bence')
    expect(q('[data-testid="assistant-apply"]')!.textContent).toContain('Apply 4 of 4')
    await click('[data-testid="assistant-apply"]')
    expect(calls.at(-1)).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/assistant/requests/01JREQREQREQREQREQREQREQRE/apply', body: { selected: [0, 1, 2, 3], picks: { 3: 'sub-bence' } } })
    expect((calls.at(-1)!.body!.lines as unknown[])[0]).toEqual({ op: 'project', args: { ref: 'p1', name: 'Roma heritage day' } })
    expect(w.emitted('close')).toHaveLength(1)
    expect(visit).toHaveBeenCalledWith('/w/alpha/p/P9')
    expect(useToast().toasts.at(-1)?.title).toBe('ventTask AI made 3 changes')
  })

  it('shows project membership, never an e-mail, in the picker', async () => {
    const plan: Plan = { ...createPlan, lines: [line(0, 'task', 'unknown_person', { title: 'Translate', unknown_assignee: 'Anna', project: 'Website relaunch', in_project: ['sub-anna'] }, undefined, { project_id: 'P1' })], people: { 'sub-anna': 'Anna Kovács', 'sub-annasz': 'Anna Szabó', 'sub-bence': 'Bence' } }
    answer = (url) => (url.endsWith('/plan') ? new Response(JSON.stringify({ data: plan })) : new Response('{}'))
    await open()
    await click('[data-testid="assistant-send"]')
    expect(q('[data-testid="assistant-person"]')!.textContent).toContain('— 2 matches')
    await click('[data-testid="assistant-pick"]')
    const options = qa('[data-testid="assistant-pick-option"]')
    expect(options).toHaveLength(2)
    expect(options[0].textContent).toContain('Website relaunch')
    expect(options[1].textContent).toContain('not in project')
  })

  it('unticks a parent with its children', async () => {
    await open()
    await click('[data-testid="assistant-send"]')
    qa('[data-testid="assistant-line"]')[0].querySelector<HTMLElement>('input')!.click()
    await flushPromises()
    expect(q('[data-testid="assistant-apply"]')!.hasAttribute('disabled')).toBe(true)
  })

  it('shows changes as before → after and counts what the person cannot edit; an Apply refusal is an error toast', async () => {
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
    await click('[data-testid="assistant-apply"]')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
    expect(visit).not.toHaveBeenCalled()
  })

  it('first open (162:26615): a helper and three example prompts that fill the input', async () => {
    await open({ initialPrompt: '' })
    expect(q('[data-testid="assistant-empty"]')!.textContent).toContain('You review every step before anything is saved.')
    const examples = qa('[data-testid="assistant-example"]')
    expect(examples).toHaveLength(3)
    examples[1].click()
    await flushPromises()
    expect(q<HTMLTextAreaElement>('textarea#assistant-prompt')!.value).toBe(examples[1].textContent!.trim())
    expect(calls).toHaveLength(0)
  })

  it('loading (162:26525): the prompt stays, four skeleton steps; Stop cancels and changes nothing', async () => {
    let release: (r: Response) => void = () => undefined
    vi.stubGlobal('fetch', vi.fn((_url: string, init: RequestInit) => new Promise<Response>((resolve, reject) => {
      release = resolve
      init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')))
    })))
    await open()
    q<HTMLElement>('[data-testid="assistant-send"]')!.click()
    await flushPromises()
    expect(q('[data-testid="assistant-busy"]')!.textContent).toContain('Claude is preparing a plan…')
    expect(qa('[data-testid="assistant-skeleton"]')).toHaveLength(4)
    expect(q<HTMLTextAreaElement>('textarea#assistant-prompt')!.value).toBe('Create the Pécs event')
    await click('[data-testid="assistant-stop"]')
    expect(q('[data-testid="assistant-busy"]')).toBeNull()
    expect(q('[data-testid="assistant-error"]')).toBeNull()
    release(new Response('{}'))
  })

  it('waits past the server\'s 90 s deadline, then gives up at 105 s with the error state — the prompt is kept', async () => {
    vi.useFakeTimers()
    try {
      vi.stubGlobal('fetch', vi.fn((_url: string, init: RequestInit) => new Promise<Response>((_resolve, reject) => {
        init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')))
      })))
      await open()
      q<HTMLElement>('[data-testid="assistant-send"]')!.click()
      // Still waiting after the server's whole-call deadline: its answer may still arrive (and counts).
      await vi.advanceTimersByTimeAsync(95_000)
      await flushPromises()
      expect(q('[data-testid="assistant-error"]')).toBeNull()
      expect(q('[data-testid="assistant-busy"]')).not.toBeNull()
      await vi.advanceTimersByTimeAsync(10_000)
      await flushPromises()
      expect(q('[data-testid="assistant-error"]')!.dataset.kind).toBe('failed')
      expect(q('[data-testid="assistant-error"]')!.textContent).toContain('Claude couldn’t finish the plan')
      expect(q<HTMLTextAreaElement>('textarea#assistant-prompt')!.value).toBe('Create the Pécs event')
    } finally {
      vi.useRealTimers()
    }
  })

  it('errors in place (162:26570): a failure with Try again, never the raw API text', async () => {
    answer = () => new Response(JSON.stringify({ message: 'upstream 529 overloaded', errors: {}, code: 'ai_failed' }), { status: 502 })
    await open()
    await click('[data-testid="assistant-send"]')
    const card = q('[data-testid="assistant-error"]')!
    expect(card.dataset.kind).toBe('failed')
    expect(card.textContent).toContain('Nothing was changed in your workspace. Your prompt is kept.')
    expect(card.textContent).not.toContain('overloaded')
    answer = (url) => (url.endsWith('/plan') ? new Response(JSON.stringify({ data: createPlan })) : new Response('{}'))
    await click('[data-testid="assistant-retry"]')
    expect(calls).toHaveLength(2)
    expect(q('[data-testid="assistant-error"]')).toBeNull()
    expect(q('[data-testid="assistant-count"]')).not.toBeNull()
  })

  it('the daily limit says when it resets, in the person\'s time zone (429 ai_daily_quota)', async () => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2026-12-01T21:00:00Z'))
    try {
      answer = () => new Response(JSON.stringify({ message: 'daily', errors: {}, code: 'ai_daily_quota' }), { status: 429, headers: { 'Retry-After': '10800' } })
      await open({ timeZone: 'Europe/Budapest' })
      await click('[data-testid="assistant-send"]')
      const card = q('[data-testid="assistant-error"]')!
      expect(card.dataset.kind).toBe('daily')
      expect(card.textContent).toContain('Daily AI limit reached')
      expect(card.textContent).toContain('Resets at 01:00 (Europe/Budapest). Ask a workspace admin to raise the limit.')
    } finally {
      vi.useRealTimers()
    }
  })

  it('the monthly quota and the busy server say so in the card', async () => {
    answer = () => new Response(JSON.stringify({ message: 'quota', errors: {}, code: 'ai_quota_exceeded' }), { status: 429 })
    await open()
    await click('[data-testid="assistant-send"]')
    expect(q('[data-testid="assistant-error"]')!.dataset.kind).toBe('monthly')
    expect(q('[data-testid="assistant-error"]')!.textContent).toContain('Monthly AI limit reached')
    answer = () => new Response(JSON.stringify({ message: 'busy', errors: {}, code: 'ai_busy' }), { status: 429, headers: { 'Retry-After': '5' } })
    await click('[data-testid="assistant-send"]')
    expect(q('[data-testid="assistant-error"]')!.textContent).toContain('ventTask AI is busy — try again in a few seconds.')
    expect(q('[data-testid="assistant-count"]')).toBeNull()
  })

  it('AI off and the Null driver read the same; only admins get the settings link', async () => {
    answer = () => new Response(JSON.stringify({ message: 'off', errors: {}, code: 'ai_unavailable' }), { status: 503 })
    await open()
    await click('[data-testid="assistant-send"]')
    expect(q('[data-testid="assistant-error"]')!.dataset.kind).toBe('off')
    expect(q('[data-testid="assistant-error"]')!.textContent).toContain('AI is turned off in this workspace')
    expect(q('[data-testid="assistant-settings-link"]')).toBeNull()
  })

  it('links an admin to Workspace settings → AI', async () => {
    answer = () => new Response(JSON.stringify({ message: 'off', errors: {}, code: 'ai_disabled' }), { status: 403 })
    await open({ workspace: workspaceAdmin })
    await click('[data-testid="assistant-send"]')
    expect(q<HTMLAnchorElement>('[data-testid="assistant-settings-link"]')!.getAttribute('href')).toBe('/w/alpha/settings/ai')
  })
})

describe('plan selection helpers', () => {
  it('cascades: a child needs its parent, a parent takes its children', () => {
    const lines = createPlan.lines
    expect([...withoutDescendants(lines, new Set([0, 1, 2, 3]), 0)]).toEqual([])
    expect([...withoutDescendants(lines, new Set([0, 1, 2, 3]), 1)].sort()).toEqual([0, 3])
    expect([...withAncestors(lines, new Set(), 2)].sort()).toEqual([0, 1, 2])
    expect(applicable(lines[3], {})).toBe(false)
    expect(selectable(lines[3])).toBe(true)
    expect(selectable(lines[4])).toBe(false)
    expect(applicable(lines[3], { 3: 'sub-anna' })).toBe(true)
  })
})
