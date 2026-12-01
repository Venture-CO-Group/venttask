import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import TaskTimeRows from './TaskTimeRows.vue'
import TaskTimeSection from './TaskTimeSection.vue'
import { useTaskTime } from './useTaskTime'
import { setTimer, timer } from './timer'
import { useContextMenu } from '@/composables/useContextMenu'
import type { TaskTimeSummary } from './api'

enableAutoUnmount(afterEach)

/** M6.4 T5 (Figma 142:21718): the panel's estimate and time rows, the time section. */
const entry = (over: object) => ({ id: 'E1', task_id: 'T1', sub: 'me', name: 'Tamás Vezér', mine: true, source: 'manual', spent_on: '2026-11-30', started_at: '2026-11-30T08:30:00Z', ended_at: '2026-11-30T10:10:00Z', minutes: 100, running: false, note: 'Copy variants A/B', ...over })
function summary(over: Partial<TaskTimeSummary> = {}): TaskTimeSummary {
  return {
    task_id: 'T1', estimate_minutes: 360, total_minutes: 260, task_minutes: 220, subtasks_minutes: 40, my_minutes: 100, can_log: true, sees_all: false, running: null,
    entries: [entry({}) as never, entry({ id: 'E2', sub: 'anna', name: 'Anna Kovács', mine: false, spent_on: '2026-11-29', started_at: null, ended_at: null, minutes: 120, note: 'DE / RU length check' }) as never],
    ...over,
  }
}
let deleteStatus = 200
const calls: string[] = []
beforeEach(() => {
  calls.length = 0
  deleteStatus = 200
  useToast().clear()
  setTimer(null)
  timer.conflict = null
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push(`${init.method ?? 'GET'} ${url}`)
    const json = (b: unknown, s = 200) => new Response(JSON.stringify(b), { status: s })
    if (init.method === 'DELETE') return deleteStatus === 200 ? json({ undo_token: 'x'.repeat(43) }) : json({ message: 'no' }, deleteStatus)
    if (url === '/api/v1/me/timer') return json({ data: { workspace: { name: 'Venture Co', slug: 'venture-co' }, task_id: 'T9', started_at: '2026-11-30T09:00:00Z' } })
    if (url.endsWith('/take-over')) return json({ data: entry({ id: 'E9', running: true }), stopped: { minutes: 72, workspace: 'Venture Co' }, undo_token: 'U1' }, 201)
    return json({ data: summary() })
  }))
})
afterEach(() => vi.unstubAllGlobals())
const global = { provide: { [I18N_KEY as symbol]: createI18n('en') } }

describe('the estimate and time rows', () => {
  it('shows the estimate and the logged time, and takes "1h 30m" as 90 minutes', async () => {
    const w = mount(defineComponent({ setup: () => () => h('dl', [h(TaskTimeRows, { estimate: 360, summary: summary(), canEdit: true, running: true, title: 'Hero' })]) }), { global, attachTo: document.body })
    expect(w.get('[data-testid=estimate-value]').text()).toBe('6 h')
    expect(w.get('[data-testid=time-row]').text()).toBe('4 h 20 m logged · ▶ running')
    await w.get('[data-testid=estimate-value]').trigger('click')
    const rows = w.findComponent(TaskTimeRows)
    const input = document.querySelector<HTMLInputElement>('[data-testid=estimate-input]')!
    input.value = '1h 30m'
    input.dispatchEvent(new Event('input'))
    input.form!.dispatchEvent(new Event('submit'))
    await flushPromises()
    expect(rows.emitted('estimate')).toEqual([[90]])
  })

  it('refuses what is not a duration, and an empty field removes the estimate', async () => {
    const w = mount(defineComponent({ setup: () => () => h('dl', [h(TaskTimeRows, { estimate: 360, summary: summary(), canEdit: true, running: false, title: 'Hero' })]) }), { global, attachTo: document.body })
    await w.get('[data-testid=estimate-value]').trigger('click')
    const input = document.querySelector<HTMLInputElement>('[data-testid=estimate-input]')!
    input.value = 'soon'
    input.dispatchEvent(new Event('input'))
    input.form!.dispatchEvent(new Event('submit'))
    await flushPromises()
    expect(document.querySelector('#estimate-error')).not.toBeNull()
    input.value = ''
    input.dispatchEvent(new Event('input'))
    input.form!.dispatchEvent(new Event('submit'))
    await flushPromises()
    expect(w.findComponent(TaskTimeRows).emitted('estimate')).toEqual([[null]])
  })
})

describe('the time section', () => {
  function render() {
    let time!: ReturnType<typeof useTaskTime>
    const w = mount(defineComponent({
      setup() {
        time = useTaskTime(() => 'alpha', ref('T1'))
        return () => time.summary.value
          ? h(TaskTimeSection, { slug: 'alpha', task: { id: 'T1', title: 'Hero' }, projectId: 'P1', summary: time.summary.value, today: '2026-11-30', locale: 'en', timeZone: 'UTC', log: time.log, update: time.update, remove: time.remove })
          : h('p')
      },
    }), { global, attachTo: document.body })
    return { w, time: () => time }
  }

  /** The ··· menu of an entry row (Figma 155:25889): what it offers. */
  async function menuOf(row: { get: (s: string) => { trigger: (e: string) => Promise<void> } }) {
    await row.get('[data-testid=time-entry-more]').trigger('click')
    const { state } = useContextMenu()
    return state.items.map((i) => i.key)
  }

  it('says "Logged … · est …", lists entries with date · source, and a ··· menu only where I may act (M6.10)', async () => {
    const { w } = render()
    await vi.waitFor(() => expect(w.find('[data-testid=time-heading]').exists()).toBe(true))
    expect(w.get('[data-testid=time-heading]').text()).toBe('Logged 4 h 20 m · est 6 h')
    const rows = w.findAll('[data-testid=time-entry]')
    expect(rows.map((r) => r.get('.entry__title').text())).toEqual(['Copy variants A/B', 'DE / RU length check'])
    expect(rows.map((r) => r.get('.entry__meta').text())).toEqual(['Today · manual', 'Yesterday · manual'])
    expect(await menuOf(rows[0]!)).toEqual(['edit', 'delete'])
    expect(rows[1]!.find('[data-testid=time-entry-more]').exists()).toBe(false)
  })

  it('deletes my entry at once with a 10 s Undo naming its time — and puts it back when refused', async () => {
    const { w, time } = render()
    await vi.waitFor(() => expect(w.find('[data-testid=time-entry-more]').exists()).toBe(true))
    await w.get('[data-testid=time-entry-more]').trigger('click')
    const { state } = useContextMenu()
    state.onSelect?.(state.items.find((i) => i.key === 'delete')!)
    expect(time().summary.value?.total_minutes).toBe(160)
    await flushPromises()
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'undo', title: 'Time entry deleted (1 h 40 m)', duration: 10_000 })

    deleteStatus = 500
    const again = render()
    await vi.waitFor(() => expect(again.w.find('[data-testid=time-entry-more]').exists()).toBe(true))
    await again.w.get('[data-testid=time-entry-more]').trigger('click')
    state.onSelect?.(state.items.find((i) => i.key === 'delete')!)
    await flushPromises()
    expect(again.time().summary.value?.entries.some((e) => e.id === 'E1')).toBe(true)
    expect(again.time().summary.value?.total_minutes).toBe(260)
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })

  it('keeps a deleted entry gone when an earlier edit\'s reload answers late (closing review: m6-time mobile flake)', async () => {
    const { w, time } = render()
    await vi.waitFor(() => expect(w.find('[data-testid=time-entry-more]').exists()).toBe(true))
    // The edit's reload is slow: it answers only after the delete went through.
    let answer!: () => void
    const late = new Promise<void>((resolve) => (answer = resolve))
    const fetchMock = globalThis.fetch as unknown as ReturnType<typeof vi.fn>
    const original = fetchMock.getMockImplementation() as (url: string, init: RequestInit) => Promise<Response>
    let slowed = false
    fetchMock.mockImplementation(async (url: string, init: RequestInit) => {
      if (!slowed && (init.method ?? 'GET') === 'GET' && url.includes('/time')) {
        slowed = true
        const res = await original(url, init)
        await late
        return res
      }
      return original(url, init)
    })
    const entryE1 = time().summary.value!.entries[0]!
    const edited = time().update(entryE1, { minutes: 50 } as never, 50)
    await flushPromises()
    await time().remove(entryE1)
    answer()
    await edited
    await flushPromises()
    expect(time().summary.value?.entries.some((e) => e.id === 'E1')).toBe(false)
  })

  it('shows the "running elsewhere" block with the workspace, and switches from it (M6.10, Figma 155:26137)', async () => {
    const { w } = render()
    await vi.waitFor(() => expect(document.querySelector('[data-testid=time-section]')).not.toBeNull())
    timer.conflict = { taskId: 'T1', title: 'Hero', slug: 'alpha' }
    await vi.waitFor(() => expect(w.find('[data-testid=timer-elsewhere]').text()).toContain('Venture Co'))
    const block = w.get('[data-testid=timer-elsewhere]')
    expect(block.text()).toContain('Timer running in “Venture Co”')
    expect(block.text()).toContain('Hero — only one timer can run at a time across your workspaces.')
    expect(block.get('[data-testid=timer-elsewhere-open]').attributes('href')).toBe('/w/venture-co?task=T9')
    await block.get('[data-testid=timer-take-over]').trigger('click')
    await flushPromises()
    expect(calls).toContain('POST /api/v1/w/alpha/tasks/T1/timer/take-over')
  })
})
