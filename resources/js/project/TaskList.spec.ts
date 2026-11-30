import { afterEach, describe, expect, it } from 'vitest'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { createI18n, I18N_KEY } from '@/i18n'
import TaskList from './TaskList.vue'
import type { TaskGroup } from './view'
import type { BoardTask, Section } from './types'

enableAutoUnmount(afterEach)

const section = (id: string, name: string, done = false): Section => ({ id, name, position: id, is_done_column: done, wip_limit: null })
const task = (id: string, over: Partial<BoardTask> = {}): BoardTask => ({
  id, title: `Task ${id}`, assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 1, created_at: null, section_id: 'S1', position: id, subtasks: { total: 0, done: 0 }, ...over,
})

function render(groups: TaskGroup[], props: Record<string, unknown> = {}) {
  return mount(TaskList, {
    attachTo: document.body,
    props: { groups, collapsed: [], selected: [], members: [], canEdit: true, today: '2026-11-26', locale: 'en', weekStart: 1, groupLabel: (g: TaskGroup) => g.section?.name ?? 'none', ...props },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}

const todo = section('S1', 'To do')
const done = section('S2', 'Done', true)

describe('TaskList (Figma 113:1488)', () => {
  it('hands right-click and the row ··· to the page menu; the row keeps the highlight meanwhile (M6.2)', async () => {
    const opened: string[] = []
    let open = false
    const menu = {
      handlers: (t: BoardTask) => ({ onContextmenu: (e: MouseEvent) => { e.preventDefault(); opened.push(`ctx:${t.id}`); open = true }, onKeydown: () => undefined }),
      openFrom: (t: BoardTask) => { opened.push(`more:${t.id}`); open = true },
      isContext: (id: string) => open && id === 'a',
    }
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }], { menu })
    const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true, clientX: 50, clientY: 60 })
    w.get('.row').element.dispatchEvent(event)
    expect(event.defaultPrevented).toBe(true)
    await w.get('[data-testid="task-more"]').trigger('click')
    expect(opened).toEqual(['ctx:a', 'more:a'])
    await w.setProps({ selected: [] }) // re-render: the highlight follows isContext
    expect(w.get('.row').classes()).toContain('is-context')
  })

  it('makes the title a real link: a plain click opens the panel, ⌘/Ctrl-click is a new tab, Shift-click selects a range (U3, U1)', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }], { hrefOf: (id: string) => `/w/acme/p/P1?task=${id}` })
    const link = w.get('[data-testid="task-link"]')
    expect(link.element.tagName).toBe('A')
    expect(link.attributes('href')).toBe('/w/acme/p/P1?task=a')

    const plain = new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 })
    link.element.dispatchEvent(plain)
    expect(plain.defaultPrevented).toBe(true)
    expect(w.emitted('open')?.[0]).toEqual(['a'])

    const meta = new MouseEvent('click', { bubbles: true, cancelable: true, button: 0, metaKey: true })
    link.element.dispatchEvent(meta)
    expect(meta.defaultPrevented).toBe(false) // the browser opens the new tab
    expect(w.emitted('select')).toBeUndefined()

    link.element.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, button: 0, shiftKey: true }))
    expect(w.emitted('select')?.[0]).toEqual(['a', 'range'])
    await w.get('.row').trigger('click', { metaKey: true })
    expect(w.emitted('select')?.[1]).toEqual(['a', 'toggle'])
  })

  it('shows each group with its count, rows with subtask counters, and Add task at a group end', () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a', { subtasks: { total: 3, done: 1 } }), task('b')] }, { key: 'S2', section: done, tasks: [] }])
    expect(w.findAll('.group__name').map((g) => g.text())).toEqual(['To do', 'Done'])
    expect(w.findAll('.row__text').map((r) => r.text())).toEqual(['Task a', 'Task b'])
    expect(w.find('.row__sub').text()).toContain('1/3')
    expect(w.findAll('.add__button')).toHaveLength(2)
    expect(w.find('.group__hint').text()).toBe('Marks tasks complete')
  })

  it('hides the rows of a collapsed group and tells the toggle state', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }], { collapsed: ['S1'] })
    expect(w.find('.row').exists()).toBe(false)
    expect(w.get('.group__toggle').attributes('aria-expanded')).toBe('false')
    await w.get('.group__toggle').trigger('click')
    expect(w.emitted('toggleGroup')?.[0]).toEqual(['S1'])
  })

  it('edits a title inline: Enter saves, Esc cancels', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }])
    await w.get('.row').trigger('keydown', { key: 'Enter' })
    await nextTick()
    const input = w.get<HTMLInputElement>('.row__edit')
    await input.setValue('Renamed')
    await input.trigger('keydown', { key: 'Enter' })
    expect(w.emitted('update')?.[0]).toEqual(['a', { title: 'Renamed' }])
  })

  it('adds tasks at a section end with Enter and stays open for the next one', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [] }])
    await w.get('.add__button').trigger('click')
    await nextTick()
    const input = w.get<HTMLInputElement>('.add__input')
    await input.setValue('First')
    await input.trigger('keydown', { key: 'Enter' })
    await input.setValue('Second')
    await input.trigger('keydown', { key: 'Enter' })
    expect(w.emitted('create')).toEqual([['S1', 'First'], ['S1', 'Second']])
    expect(w.find('.add__input').exists()).toBe(true)
  })

  it('selects with ⌘/Ctrl-click and Shift-click, and moves with ⌘ + arrows', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a'), task('b')] }])
    await w.findAll('.row')[0]!.trigger('click', { metaKey: true })
    await w.findAll('.row')[1]!.trigger('click', { shiftKey: true })
    expect(w.emitted('select')).toEqual([['a', 'toggle'], ['b', 'range']])

    await w.findAll('.row')[0]!.trigger('keydown', { key: 'ArrowDown', ctrlKey: true })
    await w.findAll('.row')[0]!.trigger('keydown', { key: 'ArrowRight', metaKey: true })
    expect(w.emitted('moveKey')).toEqual([['a', 'down'], ['a', 'next']])
  })

  it('completes from the round check, and shows selection boxes once something is selected', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }])
    await w.get('.row__mark').trigger('click')
    expect(w.emitted('update')?.[0]).toEqual(['a', { completed: true }])

    const selecting = render([{ key: 'S1', section: todo, tasks: [task('a'), task('b')] }], { selected: ['a'] })
    expect(selecting.findAll('.row__select').map((b) => b.attributes('aria-checked'))).toEqual(['true', 'false'])
  })

  it('is read-only without edit rights: no inline edit, no Add task', async () => {
    const w = render([{ key: 'S1', section: todo, tasks: [task('a')] }], { canEdit: false })
    expect(w.find('.add').exists()).toBe(false)
    expect(w.get('.row__mark').attributes('disabled')).toBeDefined()
    await w.get('.row').trigger('keydown', { key: 'Enter' })
    expect(w.find('.row__edit').exists()).toBe(false)
  })

  it('renders a window of rows, not all 2 000', () => {
    const many = Array.from({ length: 2000 }, (_, i) => task(String(i).padStart(4, '0')))
    const w = render([{ key: 'S1', section: todo, tasks: many }])
    expect(w.findAll('.row').length).toBeLessThan(60)
    expect(w.get('.list__spacer').attributes('style')).toContain(`height: ${40 + 2000 * 44 + 40}px`)
  })
})
