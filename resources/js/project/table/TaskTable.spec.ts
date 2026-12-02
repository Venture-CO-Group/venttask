import { afterEach, beforeAll, describe, expect, it } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { useContextMenu } from '@/composables/useContextMenu'
import TaskTable from './TaskTable.vue'
import type { TaskGroup } from '../view'
import type { BoardTask, Section } from '../types'
import type { ProjectExtras } from '@/fields/api'
import type { ColumnKey } from './columns'

enableAutoUnmount(afterEach)
beforeAll(() => loadNamespace('table'))

const section = (id: string, name: string): Section => ({ id, name, position: id, is_done_column: false, wip_limit: null })
const task = (id: string, over: Partial<BoardTask> = {}): BoardTask => ({
  id, title: `Task ${id}`, assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 1, created_at: null, section_id: 'S1', position: id, subtasks: { total: 0, done: 0 }, ...over,
})
const todo = section('S1', 'To do')
const F1 = '01J0000000000000000000000A'
const extras: ProjectExtras = {
  fields: [{ id: F1, project_id: 'P', name: 'Budget', type: 'number', show_on_cards: false, options: [] }],
  values: { a: { [F1]: 1200 } },
  labels: {},
  editable: true,
}

function render(tasks: BoardTask[], props: Record<string, unknown> = {}) {
  const groups: TaskGroup[] = [{ key: 'S1', section: todo, tasks }]
  return mount(TaskTable, {
    attachTo: document.body,
    props: {
      groups, collapsed: [], selected: [], columns: ['title', 'due', 'priority', `field:${F1}`] as ColumnKey[], widths: {}, levels: [], group: 'section',
      members: [], sections: [todo], labels: [], extras, canEdit: true, today: '2026-12-02', locale: 'en', weekStart: 1,
      groupLabel: (g: TaskGroup) => g.section?.name ?? 'none', columnName: (k: ColumnKey) => (k.startsWith('field:') ? 'Budget' : k),
      hrefOf: (id: string) => `/w/acme/p/P/table?task=${id}`,
      ...props,
    },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}
const key = (el: Element, k: string, init: KeyboardEventInit = {}) => el.dispatchEvent(new KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true, ...init }))
const cell = (w: ReturnType<typeof render>, id: string, col: number) => w.get(`[data-task-id="${id}"] [data-col="${col}"]`).element as HTMLElement

describe('TaskTable (Figma 167:26614)', () => {
  it('shows the chosen columns in order with a pinned Title, the sort level on its header, and a custom field value', async () => {
    const w = render([task('a')], { levels: [{ field: 'due', dir: 'asc' }, { field: 'priority', dir: 'desc' }] })
    await flushPromises()
    const headers = w.findAll('[role="columnheader"]').map((h) => h.text())
    expect(headers.slice(1, 5)).toEqual(['title', 'due1', 'priority2', 'Budget'])
    expect(w.get('[data-col="1"]').classes()).toContain('is-title')
    expect(w.findAll('[role="columnheader"]')[2]!.attributes('aria-sort')).toBe('ascending')
    expect(cell(w, 'a', 4).textContent).toContain('1,200')
  })

  it('moves focus with the arrows and Tab, edits the title with Enter and saves it (dev notes 2, 3)', async () => {
    const w = render([task('a'), task('b')])
    await flushPromises()
    cell(w, 'a', 1).focus()
    key(cell(w, 'a', 1), 'ArrowDown')
    await flushPromises()
    expect(document.activeElement).toBe(cell(w, 'b', 1))
    key(cell(w, 'b', 1), 'ArrowRight')
    await flushPromises()
    expect(document.activeElement).toBe(cell(w, 'b', 2))
    key(cell(w, 'b', 2), 'Tab', { shiftKey: true })
    await flushPromises()
    expect(document.activeElement).toBe(cell(w, 'b', 1))

    key(cell(w, 'b', 1), 'Enter')
    await flushPromises()
    const input = w.get('[data-testid="cell-input"]')
    await input.setValue('Renamed')
    await input.trigger('keydown', { key: 'Enter' })
    expect(w.emitted('edit')?.[0]).toEqual(['b', 'title', 'Renamed'])
    await flushPromises()
    expect(w.find('[data-testid="cell-input"]').exists()).toBe(false)
    expect(document.activeElement).toBe(cell(w, 'b', 1))
  })

  it('Esc cancels an edit; Tab saves it and goes on to the next cell', async () => {
    const w = render([task('a')])
    await flushPromises()
    cell(w, 'a', 1).focus()
    key(cell(w, 'a', 1), 'Enter')
    await flushPromises()
    await w.get('[data-testid="cell-input"]').setValue('Nope')
    await w.get('[data-testid="cell-input"]').trigger('keydown', { key: 'Escape' })
    expect(w.emitted('edit')).toBeUndefined()

    key(cell(w, 'a', 1), 'Enter')
    await flushPromises()
    await w.get('[data-testid="cell-input"]').setValue('Yes')
    await w.get('[data-testid="cell-input"]').trigger('keydown', { key: 'Tab' })
    await flushPromises()
    expect(w.emitted('edit')?.[0]).toEqual(['a', 'title', 'Yes'])
    expect(document.activeElement).toBe(cell(w, 'a', 2))
  })

  it('Shift+Space selects the row; the header box selects every shown task', async () => {
    const w = render([task('a'), task('b')])
    await flushPromises()
    cell(w, 'a', 2).focus()
    key(cell(w, 'a', 2), ' ', { shiftKey: true })
    expect(w.emitted('select')?.[0]).toEqual(['a', 'toggle'])
    await w.get('[data-testid="select-all"]').trigger('click')
    expect(w.emitted('selectAll')?.[0]).toEqual([['a', 'b']])
  })

  it('read-only: no editor opens, the cells say so (dev note 5, Figma 170:27248)', async () => {
    const w = render([task('a', { due_on: '2026-12-12' })], { canEdit: false })
    await flushPromises()
    cell(w, 'a', 1).focus()
    key(cell(w, 'a', 1), 'Enter')
    await flushPromises()
    expect(w.find('[data-testid="cell-input"]').exists()).toBe(false)
    expect(cell(w, 'a', 2).getAttribute('aria-readonly')).toBe('true')
    expect(w.findAll('.tc__lock').length).toBeGreaterThan(0)
    expect(w.find('[data-testid="select-all"]').exists()).toBe(false)
  })

  it('the header menu sorts, adds a then-by level, groups and hides (dev note 4)', async () => {
    const w = render([task('a')], { levels: [{ field: 'due', dir: 'asc' }] })
    await flushPromises()
    const menu = useContextMenu()
    await w.get('[data-testid="col-priority"]').trigger('click')
    expect(menu.state.items.map((i) => i.key)).toEqual(['asc', 'desc', 'then', 'group', 'hide', 'left', 'right'])
    menu.state.onSelect!(menu.state.items.find((i) => i.key === 'then')!)
    expect(w.emitted('sort')?.[0]).toEqual([[{ field: 'due', dir: 'asc' }, { field: 'priority', dir: 'asc' }]])
    menu.state.onSelect!(menu.state.items.find((i) => i.key === 'group')!)
    expect(w.emitted('group')?.[0]).toEqual(['priority'])
    menu.state.onSelect!(menu.state.items.find((i) => i.key === 'hide')!)
    expect(w.emitted('layout')?.[0]).toEqual([{ columns: ['title', 'due', `field:${F1}`] }])
    menu.close()

    // Title can't be hidden or moved.
    await w.get('[data-testid="col-title"]').trigger('click')
    expect(menu.state.items.map((i) => i.key)).toEqual(['asc', 'desc', 'then'])
    menu.close()
  })

  it('resizes a column from the keyboard and moves it with Alt+→', async () => {
    const w = render([task('a')])
    await flushPromises()
    key(w.get('[data-testid="resize-due"]').element, 'ArrowRight', { shiftKey: true })
    expect(w.emitted('layout')?.[0]).toEqual([{ widths: { due: 152 } }])
    key(w.get('[data-testid="col-due"]').element, 'ArrowRight', { altKey: true })
    await nextTick()
    expect(w.emitted('layout')?.[1]).toEqual([{ columns: ['title', 'priority', 'due', `field:${F1}`] }])
  })

  it('renders only a window of 1000 tasks (dev note 5)', async () => {
    const tasks = Array.from({ length: 1000 }, (_, i) => task(`t${String(i).padStart(4, '0')}`))
    const w = render(tasks)
    await flushPromises()
    expect(w.findAll('.tr').length).toBeLessThan(60)
    expect(w.get('[role="grid"]').attributes('aria-rowcount')).toBe('1001')
  })

  it('says when nothing matches the filters and clears them; shows skeleton rows while loading', async () => {
    const w = render([], { filtered: true })
    await flushPromises()
    expect(w.get('[data-testid="table-empty"]').text()).toContain('No tasks match these filters')
    await w.get('[data-testid="table-clear-filters"]').trigger('click')
    expect(w.emitted('clearFilters')).toHaveLength(1)
    await w.setProps({ loading: true })
    expect(w.find('[data-testid="table-loading"]').exists()).toBe(true)
  })
})
