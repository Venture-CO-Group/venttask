import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import TaskTimeline from './TaskTimeline.vue'
import type { BoardTask, Section } from './types'
import type { UpdateOutcome } from './useProjectBoard'

enableAutoUnmount(afterEach)

const sections: Section[] = [
  { id: 'S1', name: 'Design', position: 'a', is_done_column: false, wip_limit: null },
  { id: 'S2', name: 'Build', position: 'b', is_done_column: false, wip_limit: null },
]
const task = (id: string, over: Partial<BoardTask> = {}): BoardTask => ({
  id, title: id, assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 1, created_at: null, section_id: 'S1', position: id, subtasks: { total: 0, done: 0 }, ...over,
})
const tasks = (): BoardTask[] => [
  task('Wireframes', { start_on: '2026-12-01', due_on: '2026-12-04', completed: true }),
  task('Visual design', { start_on: '2026-12-03', due_on: '2026-12-09', blocked_by: ['Wireframes'] }),
  task('Sign-off', { due_on: '2026-12-10', type: 'milestone', blocked_by: ['Visual design'] }),
  task('QA pass', { due_on: '2026-12-12', section_id: 'S2' }),
  task('Press kit', { section_id: 'S2' }),
  task('Analytics', { start_on: '2026-12-09', section_id: 'S2' }),
]

// jsdom has no layout: the probe that measures a day and a row answers like the week zoom (56 × 40).
const width = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'offsetWidth')!
const height = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'offsetHeight')!
beforeAll(async () => {
  await loadNamespace('timeline')
  Object.defineProperty(HTMLElement.prototype, 'offsetWidth', { configurable: true, get(this: HTMLElement) { return this.classList.contains('tl__probe') ? 56 : 0 } })
  Object.defineProperty(HTMLElement.prototype, 'offsetHeight', { configurable: true, get(this: HTMLElement) { return this.classList.contains('tl__probe') ? 40 : 0 } })
})
afterAll(() => {
  Object.defineProperty(HTMLElement.prototype, 'offsetWidth', width)
  Object.defineProperty(HTMLElement.prototype, 'offsetHeight', height)
})
beforeEach(() => useToast().clear())

function render(props: Record<string, unknown> = {}, write = vi.fn<(id: string, changes: Record<string, unknown>) => Promise<UpdateOutcome>>().mockResolvedValue('ok')) {
  const w = mount(TaskTimeline, {
    attachTo: document.body,
    props: { tasks: tasks(), sections, groupBy: 'section', zoom: 'week', today: '2026-12-05', locale: 'en', weekStart: 1, timeZone: 'Europe/Budapest', canEdit: true, write, ...props },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
  return { w, write }
}
const item = (w: ReturnType<typeof render>['w'], id: string) => w.get(`[data-tl-task="${id}"]`)

describe('TaskTimeline (Figma 167:26618)', () => {
  it('draws a bar from start to due, a dot for a due date only, a diamond for a milestone; the rest waits in Unscheduled', async () => {
    const { w } = render()
    await flushPromises()
    expect(item(w, 'Visual design').classes()).toContain('is-bar')
    expect(item(w, 'Visual design').attributes()).toMatchObject({ 'data-from': '2026-12-03', 'data-to': '2026-12-09' })
    expect(item(w, 'Wireframes').classes()).toContain('is-done')
    expect(item(w, 'QA pass').classes()).toContain('is-dot')
    expect(item(w, 'Sign-off').classes()).toContain('is-milestone')
    expect(w.find('[data-tl-task="Press kit"]').exists()).toBe(false)
    expect(w.get('[data-testid="timeline-tray-toggle"]').text()).toBe('Unscheduled · 2')
    await w.get('[data-testid="timeline-tray-toggle"]').trigger('click')
    expect(w.findAll('[data-testid="timeline-tray-item"]').map((x) => x.text())).toEqual(['Press kitNo dates', 'AnalyticsStart only · Dec 9'])
  })

  it('groups the rows by section, collapsibly', async () => {
    const { w } = render()
    await flushPromises()
    expect(w.findAll('.tl__group-label').map((x) => x.text())).toEqual(['Design', 'Build'])
    await w.findAll('.tl__name--group')[0]!.trigger('click')
    expect(w.find('[data-tl-task="Visual design"]').exists()).toBe(false)
  })

  it('draws the dependency arrows; a successor that starts before its blocker ends is a conflict with an alert', async () => {
    const { w } = render()
    await flushPromises()
    expect(w.findAll('[data-testid="timeline-arrow"]')).toHaveLength(1)
    expect(w.findAll('[data-testid="timeline-conflict"]')).toHaveLength(1)
    expect(w.get('[data-testid="timeline-conflict-icon"]').attributes('aria-label')).toBe('Starts before “Wireframes” ends')
  })

  it('moves a bar a day with Alt+→ and resizes it with Shift+Alt+→ (If-Match through the board), with an Undo toast', async () => {
    const { w, write } = render()
    await flushPromises()
    await item(w, 'Visual design').trigger('keydown', { key: 'ArrowRight', altKey: true })
    expect(write).toHaveBeenLastCalledWith('Visual design', { due_on: '2026-12-10', start_on: '2026-12-04' })
    await item(w, 'Visual design').trigger('keydown', { key: 'ArrowLeft', altKey: true, shiftKey: true })
    expect(write).toHaveBeenLastCalledWith('Visual design', { due_on: '2026-12-08' })
    await flushPromises()
    expect(useToast().toasts[0]).toMatchObject({ variant: 'success', title: 'Dates changed' })
  })

  it('undoes to where a burst of changes began', async () => {
    const list = tasks()
    const write = vi.fn(async (id: string, changes: Record<string, unknown>): Promise<UpdateOutcome> => {
      Object.assign(list.find((x) => x.id === id)!, changes)
      return 'ok'
    })
    const { w } = render({ tasks: list }, write)
    await flushPromises()
    await item(w, 'Visual design').trigger('keydown', { key: 'ArrowRight', altKey: true })
    await flushPromises()
    await item(w, 'Visual design').trigger('keydown', { key: 'ArrowRight', altKey: true })
    await flushPromises()
    useToast().toasts[0]!.action!.onAction()
    await flushPromises()
    expect(write).toHaveBeenLastCalledWith('Visual design', { start_on: '2026-12-03', due_on: '2026-12-09' })
  })

  it('says it when the write is refused (Retry) and when someone else changed the task first', async () => {
    const write = vi.fn<(id: string, changes: Record<string, unknown>) => Promise<UpdateOutcome>>().mockResolvedValueOnce('failed').mockResolvedValueOnce('conflict')
    const { w } = render({}, write)
    await flushPromises()
    await item(w, 'QA pass').trigger('keydown', { key: 'ArrowRight', altKey: true })
    await flushPromises()
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error', title: 'Couldn’t move the task', description: 'It jumped back to Dec 12.', action: { label: 'Retry' } })
    useToast().clear()
    await item(w, 'QA pass').trigger('keydown', { key: 'ArrowRight', altKey: true })
    await flushPromises()
    expect(useToast().toasts[0]).toMatchObject({ variant: 'info', title: 'Changed by someone else meanwhile' })
  })

  it('drags a bar by whole days: dashed ghost and range tooltip while dragging, one write on drop', async () => {
    const { w, write } = render()
    await flushPromises()
    const bar = item(w, 'Visual design')
    await bar.trigger('pointerdown', { button: 0, clientX: 100, pointerId: 1 })
    await bar.trigger('pointermove', { clientX: 100 + 56 * 2 + 10, pointerId: 1 })
    expect(w.find('.tl__ghost').exists()).toBe(true)
    expect(w.get('.tl__tip').text()).toBe('Dec 5 → Dec 11 · 7 days')
    await bar.trigger('pointerup', { pointerId: 1 })
    await flushPromises()
    expect(write).toHaveBeenCalledTimes(1)
    expect(write).toHaveBeenCalledWith('Visual design', { due_on: '2026-12-11', start_on: '2026-12-05' })
    expect(w.find('.tl__ghost').exists()).toBe(false)
  })

  it('resizes from the end handle', async () => {
    const { w, write } = render()
    await flushPromises()
    const handle = item(w, 'Visual design').get('[data-edge="to"]')
    await handle.trigger('pointerdown', { button: 0, clientX: 300, pointerId: 1 })
    await item(w, 'Visual design').trigger('pointermove', { clientX: 300 + 56, pointerId: 1 })
    await item(w, 'Visual design').trigger('pointerup', { pointerId: 1 })
    await flushPromises()
    expect(write).toHaveBeenLastCalledWith('Visual design', { due_on: '2026-12-10' })
  })

  it('locks the bars of someone who may not edit: no handles, no drag, no key move', async () => {
    const { w, write } = render({ canEdit: false })
    await flushPromises()
    expect(item(w, 'Visual design').classes()).toContain('is-locked')
    expect(item(w, 'Visual design').find('[data-edge]').exists()).toBe(false)
    await item(w, 'Visual design').trigger('keydown', { key: 'ArrowRight', altKey: true })
    await item(w, 'Visual design').trigger('pointerdown', { button: 0, clientX: 100, pointerId: 1 })
    await item(w, 'Visual design').trigger('pointermove', { clientX: 300, pointerId: 1 })
    await item(w, 'Visual design').trigger('pointerup', { pointerId: 1 })
    expect(write).not.toHaveBeenCalled()
  })

  it('schedules an Unscheduled task on today from the keyboard (the drag’s equivalent)', async () => {
    const { w, write } = render()
    await flushPromises()
    await w.get('[data-testid="timeline-tray-toggle"]').trigger('click')
    await w.findAll('[data-testid="timeline-tray-item"]')[0]!.trigger('keydown', { key: 'ArrowRight', altKey: true })
    expect(write).toHaveBeenCalledWith('Press kit', { start_on: '2026-12-05', due_on: '2026-12-05' })
  })

  it('opens the task on a click, not after a drag', async () => {
    const { w } = render()
    await flushPromises()
    await item(w, 'QA pass').trigger('click', { button: 0 })
    expect(w.emitted('open')).toEqual([['QA pass']])
  })

  it('reads only on the phone: no tray, no Day zoom, a “View only” note', async () => {
    const { w, write } = render({ readOnly: true })
    await flushPromises()
    expect(w.find('[data-testid="timeline-tray-toggle"]').exists()).toBe(false)
    expect(w.find('[data-testid="timeline-zoom-day"]').exists()).toBe(false)
    expect(w.text()).toContain('View only')
    await item(w, 'Visual design').trigger('keydown', { key: 'ArrowRight', altKey: true })
    expect(write).not.toHaveBeenCalled()
  })

  it('shows the empty, loading and error states', async () => {
    const empty = render({ tasks: [task('Press kit')] }).w
    await flushPromises()
    expect(empty.get('[data-testid="timeline-empty"]').text()).toContain('Nothing on the timeline yet')
    expect(empty.get('[data-testid="timeline-empty"]').text()).toContain('Open Unscheduled · 1')
    expect(render({ loading: true }).w.find('[data-testid="timeline-loading"]').exists()).toBe(true)
    const failed = render({ tasks: [], failed: true }).w
    await failed.get('[data-testid="timeline-error"] button').trigger('click')
    expect(failed.emitted('retry')).toHaveLength(1)
  })

  it('review: from an empty timeline, a task scheduled from the tray gets a measured grid (drag, arrows)', async () => {
    const list = [task('Press kit'), task('Next', { blocked_by: ['Press kit'] })]
    const write = vi.fn(async (id: string, changes: Record<string, unknown>): Promise<UpdateOutcome> => {
      Object.assign(list.find((x) => x.id === id)!, changes)
      return 'ok'
    })
    const { w } = render({ tasks: list }, write)
    await flushPromises()
    expect(w.find('[data-testid="timeline-empty"]').exists()).toBe(true)
    expect(w.find('.tl__scroll').exists()).toBe(true) // a drop target even when empty
    await w.get('[data-testid="timeline-tray-toggle"]').trigger('click')
    for (const item of w.findAll('[data-testid="timeline-tray-item"]')) await item.trigger('keydown', { key: 'ArrowRight', altKey: true })
    await w.setProps({ tasks: list.map((x) => ({ ...x })) })
    await flushPromises()
    expect(w.find('[data-testid="timeline-empty"]').exists()).toBe(false)
    expect(w.findAll('[data-testid="timeline-arrow"]')).toHaveLength(1)
    const bar = item(w, 'Next')
    await bar.trigger('pointerdown', { button: 0, clientX: 100, pointerId: 1 })
    await bar.trigger('pointermove', { clientX: 160, pointerId: 1 })
    await bar.trigger('pointerup', { pointerId: 1 })
    await flushPromises()
    expect(write).toHaveBeenLastCalledWith('Next', { due_on: '2026-12-06', start_on: '2026-12-06' })
  })

  it('switches the zoom and draws the month scale with week ticks', async () => {
    const { w } = render()
    await flushPromises()
    await w.get('[data-testid="timeline-zoom-month"]').trigger('click')
    expect(w.emitted('zoom')).toEqual([['month']])
    const month = render({ zoom: 'month' }).w
    await flushPromises()
    expect(month.findAll('.tl__band').map((b) => b.text())).toContain('December 2026')
    expect(month.findAll('.tl__tick').length).toBeGreaterThan(4)
  })

  it.each(['Europe/Budapest', 'UTC', 'America/Mexico_City'])('puts an all-day bar on the same days in %s', async (zone) => {
    const { w } = render({ timeZone: zone })
    await flushPromises()
    expect(item(w, 'Visual design').attributes()).toMatchObject({ 'data-from': '2026-12-03', 'data-to': '2026-12-09' })
  })
})
