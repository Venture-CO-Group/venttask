import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import TaskTimeRows from './TaskTimeRows.vue'
import TaskTimeSection from './TaskTimeSection.vue'
import { useTaskTime } from './useTaskTime'
import { setTimer } from './timer'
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
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push(`${init.method ?? 'GET'} ${url}`)
    const json = (b: unknown, s = 200) => new Response(JSON.stringify(b), { status: s })
    if (init.method === 'DELETE') return deleteStatus === 200 ? json({ undo_token: 'x'.repeat(43) }) : json({ message: 'no' }, deleteStatus)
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

  it('says logged of the estimate, lists the entries, and offers edit and delete only on mine', async () => {
    const { w } = render()
    await flushPromises()
    expect(w.get('.time__title').text()).toBe('TIME · 4 h 20 m of 6 h')
    const rows = w.findAll('[data-testid=time-entry]')
    expect(rows.map((r) => r.get('.entry__label').text())).toEqual(['Today 8:30 AM–10:10 AM · Copy variants A/B', 'Yesterday · DE / RU length check'])
    expect(rows[0]!.find('[data-testid=time-entry-delete]').exists()).toBe(true)
    expect(rows[1]!.find('[data-testid=time-entry-delete]').exists()).toBe(false)
    expect(w.get('[data-testid=time-export]').attributes('href')).toBe('/api/v1/w/alpha/time-entries/export')
  })

  it('deletes my entry at once with an Undo — and puts it back when refused', async () => {
    const { w, time } = render()
    await flushPromises()
    await w.get('[data-testid=time-entry-delete]').trigger('click')
    expect(time().summary.value?.total_minutes).toBe(160)
    await flushPromises()
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'undo', title: 'Time entry deleted' })

    deleteStatus = 500
    const again = render()
    await flushPromises()
    await again.w.get('[data-testid=time-entry-delete]').trigger('click')
    await flushPromises()
    expect(again.time().summary.value?.entries.some((e) => e.id === 'E1')).toBe(true)
    expect(again.time().summary.value?.total_minutes).toBe(260)
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })
})
