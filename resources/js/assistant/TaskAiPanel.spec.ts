import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import TaskAiPanel from './TaskAiPanel.vue'
import { daysUntil, type Breakdown, type SummaryResult } from './api'

enableAutoUnmount(afterEach)

/*
 * M7.12 (ADR-0025; Figma 167:26642): Claude in the task panel. Break down → a preview of subtasks
 * (all ticked), Apply N sends only the ticked ones, one Undo (60 s); Summarize → PLAIN TEXT (a link
 * and <b> stay literal text), Copy, Insert as comment sends exactly what was received; Stop aborts;
 * each error code has its own card; a refused Apply / Insert is an error toast and the preview stays.
 */
const task = (i: number, title: string, extra: Record<string, unknown> = {}, assignee?: string) => ({
  i,
  op: 'task' as const,
  status: 'ready' as const,
  args: { title, parent_id: 'T1', ...extra },
  view: { title, parent_title: 'Plan the launch', ...extra, ...(assignee ? { assignee } : {}) },
})
const breakdown: Breakdown = {
  request_id: '01JREQREQREQREQREQREQREQRE',
  parent: { id: 'T1', title: 'Plan the launch' },
  today: '2026-12-02',
  changes: 5,
  people: { 'sub-anna': 'Anna Kovács' },
  lines: [
    task(0, 'Draft the announcement', { due_on: '2026-12-05' }, 'sub-anna'),
    task(1, 'Book the venue', { due_on: '2026-12-02' }),
    task(2, 'Invite the press'),
    task(3, 'Order catering', { due_on: '2026-12-03' }),
    task(4, 'Print the badges'),
  ],
}
const summary: SummaryResult = {
  request_id: '01JREQREQREQREQREQREQREQRS',
  task_id: 'T1',
  comments: 3,
  summary: {
    bullets: ['The venue is booked, see https://example.com/venue now', 'Use <b>x</b> carefully'],
    next_steps: ['Send the invitations'],
    open_questions: [],
  },
}

let calls: { method: string; url: string; body: Record<string, unknown> | null; signal: AbortSignal | null; key: string | null }[]
let answer: (url: string) => Response | Promise<Response>

beforeEach(async () => {
  await loadNamespace('assistant')
  calls = []
  useToast().clear()
  answer = (url) => {
    if (url.endsWith('/breakdown')) return new Response(JSON.stringify({ data: breakdown }))
    if (url.endsWith('/summary')) return new Response(JSON.stringify({ data: summary }))
    if (url.endsWith('/comment')) return new Response(JSON.stringify({ data: { comment_id: 'C1' } }), { status: 201 })
    return new Response(JSON.stringify({ data: { count: 4, project_id: 'P1' }, undo_token: 'U1', undo_expires_at: '' }))
  }
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init: RequestInit) => {
      const headers = (init.headers ?? {}) as Record<string, string>
      calls.push({ method: init.method ?? 'GET', url, body: init.body ? JSON.parse(String(init.body)) : null, signal: init.signal ?? null, key: headers['Idempotency-Key'] ?? null })
      return answer(url)
    }),
  )
})
afterEach(() => vi.unstubAllGlobals())

const open = async (mode: 'breakdown' | 'summary', extra: Record<string, unknown> = {}) => {
  const w = mount(TaskAiPanel, {
    attachTo: document.body,
    props: { mode, taskId: 'T1', slug: 'alpha', locale: 'en', timeZone: 'Europe/Budapest', ...extra },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
  await flushPromises()
  return w
}
const q = <T extends Element = HTMLElement>(sel: string) => document.querySelector<T>(sel)
const qa = (sel: string) => [...document.querySelectorAll<HTMLElement>(sel)]
const click = async (sel: string) => {
  q(sel)!.click()
  await flushPromises()
}
const toasts = () => useToast().toasts

describe('Break down with Claude (Figma 167:26642)', () => {
  it('asks the server (Idempotency-Key, locale) and previews the subtasks, every row ticked, nothing else called', async () => {
    await open('breakdown')
    expect(calls).toHaveLength(1)
    expect(calls[0]).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/assistant/tasks/T1/breakdown', body: { locale: 'en' } })
    expect(calls[0].key).toMatch(/^[0-9a-f-]{36}$/)
    expect(q('[data-testid="task-ai-parent"]')!.textContent).toBe('Parent: Plan the launch · uses title + description')
    expect(q('[data-testid="task-ai-count"]')!.textContent).toBe('Suggested subtasks · 5')
    const rows = qa('[data-testid="task-ai-row"]')
    expect(rows).toHaveLength(5)
    expect(qa('[data-testid="task-ai-row"] input').every((i) => (i as HTMLInputElement).checked)).toBe(true)
    expect(rows[0].textContent).toContain('Draft the announcement')
    expect(rows[0].textContent).toContain('Due in 3 days')
    expect(rows[1].textContent).toContain('Due today')
    expect(rows[2].querySelector('[data-testid="task-ai-due"]')).toBeNull()
    expect(rows[0].querySelector('[title="Anna Kovács"]')).not.toBeNull()
    expect(q('[data-testid="task-ai-note"]')!.textContent).toContain('Nothing is created until you apply. Max 20 subtasks')
    expect(q('[data-testid="task-ai-apply"]')!.textContent).toContain('Apply 5')
  })

  it('unticking changes N (muted row), at 0 Apply is disabled', async () => {
    await open('breakdown')
    qa('[data-testid="task-ai-row"] input')[1].click()
    await flushPromises()
    expect(q('[data-testid="task-ai-apply"]')!.textContent).toContain('Apply 4')
    expect(qa('[data-testid="task-ai-row"]')[1].classList.contains('is-off')).toBe(true)
    for (const box of qa('[data-testid="task-ai-row"] input')) if ((box as HTMLInputElement).checked) box.click()
    await flushPromises()
    expect(q('[data-testid="task-ai-apply"]')!.textContent).toContain('Apply 0')
    expect(q('[data-testid="task-ai-apply"]')!.hasAttribute('disabled')).toBe(true)
  })

  it('Apply sends only the ticked indices, closes, offers Undo for 60 s and reads the subtasks again; Undo does too', async () => {
    const changed = vi.fn()
    const w = await open('breakdown', { onChanged: changed })
    qa('[data-testid="task-ai-row"] input')[1].click()
    await flushPromises()
    await click('[data-testid="task-ai-apply"]')
    const apply = calls[1]
    expect(apply).toMatchObject({ method: 'POST', url: `/api/v1/w/alpha/assistant/requests/${breakdown.request_id}/apply`, body: { selected: [0, 2, 3, 4], picks: {}, locale: 'en' } })
    expect((apply.body!.lines as unknown[]).length).toBe(5)
    expect(apply.key).not.toBeNull()
    expect(w.emitted('close')).toHaveLength(1)
    expect(changed).toHaveBeenCalledTimes(1)
    const offer = toasts().find((x) => x.title === '4 subtasks added')
    expect(offer, JSON.stringify(toasts().map((x) => x.title))).toBeDefined()
    expect(offer!.description).toBe('Undo within 60 seconds.')
    expect(offer!.duration).toBe(60_000)
    expect(offer!.action?.label).toBe('Undo')
    offer!.action!.onAction()
    await flushPromises()
    expect(calls[2]).toMatchObject({ method: 'POST', url: '/api/v1/undo/U1' })
    expect(changed).toHaveBeenCalledTimes(2)
  })

  it('Discard writes nothing and closes', async () => {
    const w = await open('breakdown')
    await click('[data-testid="task-ai-discard"]')
    expect(calls).toHaveLength(1)
    expect(w.emitted('close')).toHaveLength(1)
    expect(toasts()).toHaveLength(0)
  })

  it('a refused Apply is an error toast: the preview stays, nothing is closed or announced (rule 6)', async () => {
    const changed = vi.fn()
    const w = await open('breakdown', { onChanged: changed })
    answer = (url) => (url.endsWith('/apply') ? new Response(JSON.stringify({ message: 'raw', errors: {}, code: 'ai_plan_invalid' }), { status: 422 }) : new Response('{}'))
    await click('[data-testid="task-ai-apply"]')
    // An expired / changed preview: no prompt to resend here — the toast offers to ask Claude again.
    expect(toasts().map((x) => [x.variant, x.title])).toEqual([['error', 'This preview has expired or the task changed. Nothing was changed.']])
    expect(toasts()[0].action?.label).toBe('Ask Claude again')
    expect(w.emitted('close')).toBeUndefined()
    expect(changed).not.toHaveBeenCalled()
    expect(qa('[data-testid="task-ai-row"]')).toHaveLength(5)
    expect(q('[data-testid="task-ai-apply"]')!.hasAttribute('disabled')).toBe(false)
  })

  it('an unknown failure in Apply is the generic toast, never the raw message', async () => {
    await open('breakdown')
    answer = (url) => (url.endsWith('/apply') ? new Response(JSON.stringify({ message: 'SQLSTATE boom' }), { status: 500 }) : new Response('{}'))
    await click('[data-testid="task-ai-apply"]')
    expect(toasts()[0].variant).toBe('error')
    expect(toasts()[0].title).toBe('Something went wrong — nothing was changed.')
  })
})

describe('Summary (plain text only)', () => {
  it('renders sections as bullets; a link and <b> stay literal text — no <a>, no <b> in the card', async () => {
    await open('summary')
    expect(calls[0]).toMatchObject({ url: '/api/v1/w/alpha/assistant/tasks/T1/summary', body: { locale: 'en' } })
    const body = q('[data-testid="task-ai-summary"]')!
    expect(body.querySelector('a')).toBeNull()
    expect(body.querySelector('b')).toBeNull()
    expect(body.querySelector('[href]')).toBeNull()
    expect(body.textContent).toContain('see https://example.com/venue now')
    expect(body.textContent).toContain('Use <b>x</b> carefully')
    expect(qa('[data-testid="task-ai-summary"] h4').map((h) => h.textContent)).toEqual(['Next steps']) // an empty section is omitted
    expect(q('[data-testid="task-ai-badge"]')!.textContent).toBe('AI-generated')
    expect(q('[data-testid="task-ai-source"]')!.textContent).toBe('From the description and the last 50 comments you can see')
  })

  it('Copy writes a plain-text rendering and toasts "Copied"; a failure is an error toast', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } })
    await open('summary')
    await click('[data-testid="task-ai-copy"]')
    expect(writeText).toHaveBeenCalledWith('• The venue is booked, see https://example.com/venue now\n• Use <b>x</b> carefully\n\nNext steps\n• Send the invitations')
    expect(toasts().map((x) => [x.variant, x.title])).toEqual([['success', 'Copied']])
    writeText.mockRejectedValueOnce(new Error('denied'))
    await click('[data-testid="task-ai-copy"]')
    expect(toasts().at(-1)).toMatchObject({ variant: 'error', title: 'Couldn’t copy the summary' })
    expect(calls).toHaveLength(1) // nothing was written to the server
  })

  it('Insert as comment posts exactly the received summary, closes, toasts and refreshes the timeline', async () => {
    const inserted = vi.fn()
    const w = await open('summary', { onInserted: inserted })
    await click('[data-testid="task-ai-insert"]')
    expect(calls[1]).toMatchObject({ method: 'POST', url: `/api/v1/w/alpha/assistant/requests/${summary.request_id}/comment`, body: { task_id: 'T1', summary: summary.summary, locale: 'en' } })
    expect(calls[1].key).not.toBeNull()
    expect(w.emitted('close')).toHaveLength(1)
    expect(inserted).toHaveBeenCalledTimes(1)
    expect(toasts().map((x) => [x.variant, x.title])).toEqual([['success', 'Summary added as a comment']])
  })

  it('a refused Insert is an error toast and the card stays', async () => {
    const w = await open('summary')
    answer = (url) => (url.endsWith('/comment') ? new Response(JSON.stringify({ message: 'x', errors: {}, code: 'ai_plan_invalid' }), { status: 422 }) : new Response('{}'))
    await click('[data-testid="task-ai-insert"]')
    expect(toasts()[0].variant).toBe('error')
    expect(w.emitted('close')).toBeUndefined()
    expect(q('[data-testid="task-ai-summary"]')).not.toBeNull()
  })

  it('Discard posts nothing', async () => {
    const w = await open('summary')
    await click('[data-testid="task-ai-discard"]')
    expect(calls).toHaveLength(1)
    expect(w.emitted('close')).toHaveLength(1)
    expect(toasts()).toHaveLength(0)
  })
})

describe('Loading and Stop', () => {
  it('shows the line, three skeleton rows and Stop; Stop aborts the request and closes, nothing changed', async () => {
    answer = () => new Promise<Response>(() => undefined) // never answers
    const w = await open('summary')
    expect(q('[data-testid="task-ai-busy"]')!.textContent).toBe('Claude is summarizing…')
    expect(qa('[data-testid="task-ai-skeleton"]')).toHaveLength(3)
    expect(calls[0].signal!.aborted).toBe(false)
    await click('[data-testid="task-ai-stop"]')
    expect(calls[0].signal!.aborted).toBe(true)
    expect(w.emitted('close')).toHaveLength(1)
    expect(toasts()).toHaveLength(0)
  })

  it('waits past the server\'s 90 s deadline, gives up at 105 s with the failure card (aborted)', async () => {
    vi.useFakeTimers()
    try {
      vi.stubGlobal('fetch', vi.fn((url: string, init: RequestInit) => {
        calls.push({ method: init.method ?? 'GET', url, body: null, signal: init.signal ?? null, key: null })
        return new Promise<Response>((_resolve, reject) => init.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError'))))
      }))
      await open('summary')
      await vi.advanceTimersByTimeAsync(95_000)
      await flushPromises()
      expect(q('[data-testid="task-ai-busy"]')).not.toBeNull()
      expect(calls[0].signal!.aborted).toBe(false)
      await vi.advanceTimersByTimeAsync(10_000)
      await flushPromises()
      expect(calls[0].signal!.aborted).toBe(true)
      expect(q('[data-testid="task-ai-error"]')!.dataset.kind).toBe('failed')
    } finally {
      vi.useRealTimers()
    }
  })

  it('the breakdown says it is breaking it down', async () => {
    answer = () => new Promise<Response>(() => undefined)
    await open('breakdown')
    expect(q('[data-testid="task-ai-busy"]')!.textContent).toBe('Claude is breaking it down…')
  })
})

describe('Errors, in our words', () => {
  const fail = (status: number, code: string | null, headers: Record<string, string> = {}) => {
    answer = () => new Response(JSON.stringify({ message: 'upstream said something raw', errors: {}, ...(code ? { code } : {}) }), { status, headers })
  }
  const card = () => q('[data-testid="task-ai-error"]')!

  it('ai_failed: the failure card with Try again (asks again), never the API text', async () => {
    fail(502, 'ai_failed')
    await open('summary')
    expect(card().dataset.kind).toBe('failed')
    expect(card().textContent).toContain('Claude couldn’t finish the summary')
    expect(card().textContent).toContain('Nothing was changed. Try again in a moment.')
    expect(card().textContent).not.toContain('raw')
    fail(200, null)
    answer = () => new Response(JSON.stringify({ data: summary }))
    await click('[data-testid="task-ai-retry"]')
    expect(calls).toHaveLength(2)
    expect(q('[data-testid="task-ai-summary"]')).not.toBeNull()
  })

  it('the breakdown has its own failure title', async () => {
    fail(502, 'ai_failed')
    await open('breakdown')
    expect(card().textContent).toContain('Claude couldn’t finish the breakdown')
  })

  it('ai_daily_quota: the daily limit with the reset time in the person’s time zone', async () => {
    fail(429, 'ai_daily_quota', { 'Retry-After': '3600' })
    await open('summary', { timeZone: 'America/Mexico_City' })
    expect(card().dataset.kind).toBe('daily')
    expect(card().textContent).toContain('Daily AI limit reached')
    expect(card().textContent).toMatch(/Resets at \d{2}:\d{2} \(America\/Mexico_City\)\. Ask a workspace admin to raise the limit\./)
    expect(q('[data-testid="task-ai-retry"]')).toBeNull()
  })

  it('ai_quota_exceeded: the monthly limit', async () => {
    fail(429, 'ai_quota_exceeded')
    await open('summary')
    expect(card().dataset.kind).toBe('monthly')
    expect(card().textContent).toContain('Monthly AI limit reached')
  })

  it.each([
    ['ai_rate_limited', 'Too many requests — try again in a minute.'],
    ['ai_busy', 'ventTask AI is busy — try again in a few seconds.'],
  ])('%s: "try again shortly" in the failure card', async (code, text) => {
    fail(429, code)
    await open('summary')
    expect(card().dataset.kind).toBe('failed')
    expect(card().textContent).toContain(text)
  })

  it('ai_disabled: the off card (admins get the settings link)', async () => {
    fail(403, 'ai_disabled')
    await open('summary', { isAdmin: true })
    expect(card().dataset.kind).toBe('off')
    expect(card().textContent).toContain('AI is turned off in this workspace')
    expect(q('[data-testid="task-ai-settings-link"]')!.getAttribute('href')).toBe('/w/alpha/settings/ai')
  })

  it('ai_disabled for a member: the same words, no link', async () => {
    fail(403, 'ai_disabled')
    await open('summary')
    expect(q('[data-testid="task-ai-settings-link"]')).toBeNull()
    expect(card().textContent).toContain('Admins can enable it in Workspace settings → AI.')
  })

  it('ai_unavailable: "waiting for the AI key"', async () => {
    fail(503, 'ai_unavailable')
    await open('breakdown')
    expect(card().dataset.kind).toBe('unavailable')
    expect(card().textContent).toContain('Waiting for the AI key')
  })

  it.each([[403, null], [404, null]])('a plain %i is the generic failure card', async (status, code) => {
    fail(status, code)
    await open('summary')
    expect(card().dataset.kind).toBe('failed')
    expect(card().textContent).not.toContain('raw')
  })
})

describe('daysUntil', () => {
  it('counts whole days from the server’s today, across month ends, and ignores a missing date', () => {
    expect(daysUntil('2026-12-05', '2026-12-02')).toBe(3)
    expect(daysUntil('2026-12-02', '2026-12-02')).toBe(0)
    expect(daysUntil('2027-01-01', '2026-12-31')).toBe(1)
    expect(daysUntil('2026-12-01', '2026-12-02')).toBe(-1)
    expect(daysUntil(undefined, '2026-12-02')).toBeNull()
    expect(daysUntil('soon', '2026-12-02')).toBeNull()
  })
})
