import { afterEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import TaskBoard from './TaskBoard.vue'
import type { TaskGroup } from './view'
import type { BoardTask, Section } from './types'

enableAutoUnmount(afterEach)

const section = (id: string, name: string, over: Partial<Section> = {}): Section => ({ id, name, position: id, is_done_column: false, wip_limit: null, ...over })
const task = (id: string, sectionId = 'S1'): BoardTask => ({
  id, title: `Task ${id}`, assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 1, created_at: null, section_id: sectionId, position: id, subtasks: { total: 0, done: 0 },
})

function render(columns: TaskGroup[], props: Record<string, unknown> = {}) {
  return mount(TaskBoard, {
    attachTo: document.body,
    props: { columns, members: [], canEdit: true, canManage: true, today: '2026-11-26', locale: 'en', weekStart: 1, overLimit: () => false, ...props },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}

/** jsdom has no layout: give columns and cards their rectangles. */
function layout(el: Element, rect: Partial<DOMRect>) {
  ;(el as HTMLElement).getBoundingClientRect = () => ({ top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0, x: 0, y: 0, toJSON: () => ({}), ...rect }) as DOMRect
}

const todo = section('S1', 'To do')
const doing = section('S2', 'In progress', { wip_limit: 1 })

describe('TaskBoard (Figma 113:2662, 113:3350)', () => {
  it('shows a column per section with its cards and counts', () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a'), task('b')] }, { key: 'S2', section: doing, tasks: [task('c', 'S2')] }])
    expect(w.findAll('.column__name').map((c) => c.text())).toEqual(['To do', 'In progress'])
    expect(w.findAll('[data-column-id="S1"] .card__title').map((c) => c.text())).toEqual(['Task a', 'Task b'])
  })

  it('turns the count amber over the WIP limit, with a spoken note — and blocks nothing', () => {
    const w = render([{ key: 'S2', section: doing, tasks: [task('c', 'S2'), task('d', 'S2')] }], { overLimit: (id: string) => id === 'S2' })
    const count = w.get('[data-column-id="S2"] .count')
    expect(count.classes()).toContain('is-over')
    expect(count.text()).toContain('Over the WIP limit of 1')
    expect(w.find('[data-column-id="S2"] .column__addbtn').exists()).toBe(true)
  })

  it('drags a card into another column after the card under the pointer', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }, { key: 'S2', section: doing, tasks: [task('c', 'S2'), task('d', 'S2')] }])
    layout(w.get('[data-column-id="S1"]').element, { left: 0, right: 200 })
    layout(w.get('[data-column-id="S2"]').element, { left: 220, right: 420 })
    layout(w.get('[data-card-id="c"]').element, { top: 100, height: 60 })
    layout(w.get('[data-card-id="d"]').element, { top: 170, height: 60 })

    await w.get('[data-card-id="a"]').trigger('pointerdown', { button: 0, clientX: 50, clientY: 120 })
    window.dispatchEvent(new PointerEvent('pointermove', { clientX: 300, clientY: 165 }))
    await w.vm.$nextTick()
    expect(w.get('[data-column-id="S2"]').classes()).toContain('is-target')
    expect(w.find('[data-column-id="S2"] .gap').exists()).toBe(true)
    expect(w.get('[data-card-id="a"]').classes()).toContain('is-lifted')

    window.dispatchEvent(new PointerEvent('pointerup'))
    expect(w.emitted('drop')?.[0]).toEqual(['a', 'S2', { afterId: 'c' }])
  })

  it('cancels a drag with Escape', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }])
    layout(w.get('[data-column-id="S1"]').element, { left: 0, right: 200 })
    await w.get('[data-card-id="a"]').trigger('pointerdown', { button: 0, clientX: 10, clientY: 10 })
    window.dispatchEvent(new PointerEvent('pointermove', { clientX: 60, clientY: 60 }))
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    window.dispatchEvent(new PointerEvent('pointerup'))
    expect(w.emitted('drop')).toBeUndefined()
  })

  it('moves a focused card with ⌘ + arrows', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }])
    await w.get('[data-card-id="a"]').trigger('keydown', { key: 'ArrowRight', metaKey: true })
    expect(w.emitted('moveKey')?.[0]).toEqual(['a', 'next'])
  })

  it('offers no drag, add or menu without edit rights', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }], { canEdit: false, canManage: false })
    await w.get('[data-card-id="a"]').trigger('pointerdown', { button: 0, clientX: 10, clientY: 10 })
    window.dispatchEvent(new PointerEvent('pointermove', { clientX: 90, clientY: 90 }))
    await w.vm.$nextTick()
    expect(w.find('.ghost').exists()).toBe(false)
    expect(w.find('.column__addbtn').exists()).toBe(false)
    expect(w.find('.column--new').exists()).toBe(false)
  })

  describe('on a touch screen (Figma 122:11659)', () => {
    afterEach(() => vi.useRealTimers())
    const touch = (x: number, y: number) => ({ button: 0, pointerType: 'touch', clientX: x, clientY: y })

    it('lifts a card after a long press, then drags it like a mouse would', async () => {
      vi.useFakeTimers()
      const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }, { key: 'S2', section: doing, tasks: [task('c', 'S2')] }])
      layout(w.get('[data-column-id="S1"]').element, { left: 0, right: 200 })
      layout(w.get('[data-column-id="S2"]').element, { left: 220, right: 420 })
      layout(w.get('[data-card-id="c"]').element, { top: 100, height: 60 })

      await w.get('[data-card-id="a"]').trigger('pointerdown', touch(50, 120))
      vi.advanceTimersByTime(450)
      await w.vm.$nextTick()
      expect(w.get('[data-card-id="a"]').classes()).toContain('is-lifted')

      window.dispatchEvent(new PointerEvent('pointermove', { pointerType: 'touch', clientX: 300, clientY: 165 }))
      window.dispatchEvent(new PointerEvent('pointerup', { pointerType: 'touch' }))
      expect(w.emitted('drop')?.[0]).toEqual(['a', 'S2', { afterId: 'c' }])
      expect(w.emitted('open')).toBeUndefined()
    })

    it('leaves a swipe to the browser: moving before the press is long scrolls, nothing is dragged or opened', async () => {
      vi.useFakeTimers()
      const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }])
      await w.get('[data-card-id="a"]').trigger('pointerdown', touch(50, 120))
      window.dispatchEvent(new PointerEvent('pointermove', { pointerType: 'touch', clientX: 50, clientY: 160 }))
      vi.advanceTimersByTime(450)
      window.dispatchEvent(new PointerEvent('pointercancel', { pointerType: 'touch' }))
      await w.vm.$nextTick()
      expect(w.find('.is-lifted').exists()).toBe(false)
      expect(w.emitted('drop')).toBeUndefined()
      expect(w.emitted('open')).toBeUndefined()
    })

    it('opens the task on a tap — also for someone who may only read', async () => {
      const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }], { canEdit: false })
      await w.get('[data-card-id="a"]').trigger('pointerdown', touch(50, 120))
      expect(w.emitted('open')).toBeUndefined() // not on touch-down: that may be the start of a scroll
      window.dispatchEvent(new PointerEvent('pointerup', { pointerType: 'touch' }))
      expect(w.emitted('open')?.[0]).toEqual(['a'])
    })

    it('scrolls to the next column while a lifted card is held at the edge of the screen', async () => {
      vi.useFakeTimers()
      const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }, { key: 'S2', section: doing, tasks: [] }])
      const board = w.get('.board').element as HTMLElement
      layout(board, { left: 0, right: 360, width: 360 })
      layout(w.get('[data-column-id="S1"]').element, { left: 0, right: 330, width: 330 })
      layout(w.get('[data-column-id="S2"]').element, { left: 342, right: 672, width: 330 })
      const scrollBy = vi.fn()
      board.scrollBy = scrollBy as unknown as typeof board.scrollBy
      await w.get('[data-card-id="a"]').trigger('pointerdown', touch(50, 120))
      vi.advanceTimersByTime(450)
      window.dispatchEvent(new PointerEvent('pointermove', { pointerType: 'touch', clientX: 355, clientY: 120 }))
      vi.advanceTimersByTime(200)
      expect(scrollBy).toHaveBeenCalled()
      expect((scrollBy.mock.calls[0]![0] as ScrollToOptions).left).toBeGreaterThan(0)
      window.dispatchEvent(new PointerEvent('pointerup', { pointerType: 'touch' }))
    })
  })
})

describe('TaskBoard swimlanes and card appearance (M6.3, Figma 140:20912, 139:19947)', () => {
  const columns = [{ key: 'S1', section: todo, tasks: [task('a'), task('b')] }, { key: 'S2', section: doing, tasks: [] }]
  const lanes = [
    { key: 'u-a', label: 'Anna Kovács', person: true, note: '1 open', warn: false, columns: [{ key: 'S1', section: todo, tasks: [task('a')] }, { key: 'S2', section: doing, tasks: [] }] },
    { key: 'none', label: 'Unassigned', note: '1 open', warn: true, columns: [{ key: 'S1', section: todo, tasks: [task('b')] }, { key: 'S2', section: doing, tasks: [] }] },
  ]

  it('shows a header row of the columns, a row per lane, and a collapsed lane as one line with its count', () => {
    const w = render(columns, { lanes, collapsedLanes: ['none'] })
    expect(w.findAll('.lanes__col .column__name').map((c) => c.text())).toEqual(['To do', 'In progress'])
    expect(w.findAll('[data-lane-id="u-a"]').map((c) => c.attributes('data-column-id'))).toEqual(['S1', 'S2'])
    expect(w.find('[data-lane-id="none"]').exists()).toBe(false)
    expect(w.get('[data-lane="none"] .lane__head').attributes('aria-expanded')).toBe('false')
    expect(w.get('[data-lane="none"] .count').text()).toBe('1')
  })

  it('toggles a lane from its header', async () => {
    const w = render(columns, { lanes })
    await w.get('[data-lane="u-a"] .lane__head').trigger('click')
    expect(w.emitted('toggleLane')?.[0]).toEqual(['u-a'])
    expect(w.get('[data-lane="none"] .lane__note').classes()).toContain('is-warn')
  })

  it('drops a card into another lane and column — the lane comes with the drop', async () => {
    const w = render(columns, { lanes })
    layout(w.get('[data-lane-id="u-a"][data-column-id="S1"]').element, { left: 140, right: 360, top: 40, bottom: 140 })
    layout(w.get('[data-lane-id="u-a"][data-column-id="S2"]').element, { left: 372, right: 592, top: 40, bottom: 140 })
    layout(w.get('[data-lane-id="none"][data-column-id="S1"]').element, { left: 140, right: 360, top: 160, bottom: 260 })
    layout(w.get('[data-lane-id="none"][data-column-id="S2"]').element, { left: 372, right: 592, top: 160, bottom: 260 })
    await w.get('[data-card-id="a"]').trigger('pointerdown', { button: 0, clientX: 200, clientY: 80 })
    window.dispatchEvent(new PointerEvent('pointermove', { clientX: 450, clientY: 200 }))
    await w.vm.$nextTick()
    expect(w.get('[data-lane-id="none"][data-column-id="S2"]').classes()).toContain('is-target')
    window.dispatchEvent(new PointerEvent('pointerup'))
    expect(w.emitted('drop')?.[0]).toEqual(['a', 'S2', { beforeId: null }, 'none'])
  })

  it('hides what the card appearance switches off', () => {
    const shown = { ...task('a'), priority: 'high' as const, subtasks: { total: 2, done: 1 }, files: 3 }
    const all = render([{ key: 'S1', section: todo, tasks: [shown] }])
    expect(all.text()).toContain('1/2')
    const card = { cover: true, assignee: false, due: true, priority: false, labels: true, subtasks: false, files: false, fields: [] }
    const w = render([{ key: 'S1', section: todo, tasks: [shown] }], { card })
    expect(w.text()).not.toContain('1/2')
    expect(w.find('[data-card-id="a"] .card__sub [aria-hidden="true"]').exists()).toBe(false)
    expect(w.findAll('[data-card-id="a"] button').length).toBeLessThan(all.findAll('[data-card-id="a"] button').length)
  })
})
