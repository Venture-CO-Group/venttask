import { describe, expect, it } from 'vitest'
import { dueDate, dueState, filterTasks, groupTasks, newTaskTarget, sortTasks } from './view'
import type { BoardTask, Section } from './types'

const task = (over: Partial<BoardTask>): BoardTask => ({
  id: over.id ?? 'T', title: 'Task', assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null,
  completed: false, completed_at: null, version: 1, created_at: '2026-11-01T00:00:00Z', section_id: 'S1', position: 'V',
  subtasks: { total: 0, done: 0 }, ...over,
})
const today = '2026-11-26' // a Thursday

describe('dueState', () => {
  it('tells overdue, today and later apart (all-day dates are plain dates)', () => {
    expect(dueState(task({ due_on: '2026-11-25' }), today)).toBe('overdue')
    expect(dueState(task({ due_on: '2026-11-26' }), today)).toBe('today')
    expect(dueState(task({ due_on: '2026-11-27' }), today)).toBe('later')
    expect(dueState(task({ due_on: '2026-11-20', completed: true }), today)).toBe('later')
    expect(dueState(task({}), today)).toBe('none')
  })
})

describe('timed due dates follow the user time zone (Budapest, UTC, Mexico City)', () => {
  // 2026-11-26T23:30Z is Nov 27 00:30 in Budapest, Nov 26 23:30 in UTC, Nov 26 17:30 in Mexico City.
  const timed = task({ due_at: '2026-11-26T23:30:00Z' })
  it.each([
    ['Europe/Budapest', '2026-11-27', 'later'],
    ['UTC', '2026-11-26', 'today'],
    ['America/Mexico_City', '2026-11-26', 'today'],
  ])('%s', (zone, day, state) => {
    expect(dueDate(timed, zone)).toBe(day)
    expect(dueState(timed, today, zone)).toBe(state)
  })

  it('never moves an all-day date', () => {
    for (const zone of ['Europe/Budapest', 'UTC', 'America/Mexico_City']) expect(dueDate(task({ due_on: '2026-11-26' }), zone)).toBe('2026-11-26')
  })
})

describe('filterTasks', () => {
  const tasks = [
    task({ id: 'mine', assignee_sub: 'me', due_on: '2026-11-27' }),
    task({ id: 'late', assignee_sub: 'ann', due_on: '2026-11-20' }),
    task({ id: 'done', assignee_sub: 'me', completed: true }),
    task({ id: 'next-week', due_on: '2026-12-05' }),
  ]
  const ids = (list: BoardTask[]) => list.map((t) => t.id)

  it('keeps everything without a filter', () => {
    expect(ids(filterTasks(tasks, {}, 'me', today, 1))).toEqual(['mine', 'late', 'done', 'next-week'])
  })

  it('narrows to my tasks, this week (Mon–Sun) and overdue', () => {
    expect(ids(filterTasks(tasks, { mine: true }, 'me', today, 1))).toEqual(['mine', 'done'])
    expect(ids(filterTasks(tasks, { week: true }, 'me', today, 1))).toEqual(['mine'])
    expect(ids(filterTasks(tasks, { overdue: true }, 'me', today, 1))).toEqual(['late'])
  })

  it('filters by assignees and status', () => {
    expect(ids(filterTasks(tasks, { assignees: ['ann'] }, 'me', today, 1))).toEqual(['late'])
    expect(ids(filterTasks(tasks, { status: 'open' }, 'me', today, 1))).toEqual(['mine', 'late', 'next-week'])
    expect(ids(filterTasks(tasks, { status: 'done' }, 'me', today, 1))).toEqual(['done'])
  })

  it('starts the week on Sunday when the user does', () => {
    const sunday = [task({ id: 'sun', due_on: '2026-11-22' })]
    expect(ids(filterTasks(sunday, { week: true }, 'me', today, 0))).toEqual(['sun'])
    expect(ids(filterTasks(sunday, { week: true }, 'me', today, 1))).toEqual([])
  })
})

describe('sortTasks', () => {
  const tasks = [
    task({ id: 'b', title: 'beta', position: 'a', priority: 'low', due_on: '2026-12-01' }),
    task({ id: 'a', title: 'Alpha', position: 'c', priority: 'urgent', due_on: null }),
    task({ id: 'c', title: 'gamma', position: 'b', priority: 'high', due_at: '2026-11-28T10:00:00Z' }),
  ]
  const ids = (list: BoardTask[]) => list.map((t) => t.id)

  it('keeps the manual order by default and sorts by due (empty last), priority and title', () => {
    expect(ids(sortTasks(tasks, undefined, 'en'))).toEqual(['b', 'c', 'a'])
    expect(ids(sortTasks(tasks, { field: 'due', dir: 'asc' }, 'en'))).toEqual(['c', 'b', 'a'])
    expect(ids(sortTasks(tasks, { field: 'priority', dir: 'desc' }, 'en'))).toEqual(['a', 'c', 'b'])
    expect(ids(sortTasks(tasks, { field: 'title', dir: 'asc' }, 'en'))).toEqual(['a', 'b', 'c'])
  })
})

describe('groupTasks', () => {
  const sections: Section[] = [
    { id: 'S1', name: 'To do', position: 'a', is_done_column: false, wip_limit: null },
    { id: 'S2', name: 'Done', position: 'b', is_done_column: true, wip_limit: null },
  ]

  it('groups by section in section order, with an empty group for a section without tasks', () => {
    const groups = groupTasks([task({ id: 'x', section_id: 'S1' })], sections, 'section', today)
    expect(groups.map((g) => [g.key, g.tasks.length])).toEqual([['S1', 1], ['S2', 0]])
  })

  it('puts tasks without a section into a group of their own', () => {
    const groups = groupTasks([task({ id: 'x', section_id: null })], sections, 'section', today)
    expect(groups.map((g) => g.key)).toEqual(['S1', 'S2', 'none'])
  })

  it('groups by assignee, priority and due bucket', () => {
    const tasks = [task({ id: 'a', assignee_sub: 'ann', priority: 'high', due_on: '2026-11-20' }), task({ id: 'b', priority: 'low' })]
    expect(groupTasks(tasks, sections, 'assignee', today).map((g) => g.key)).toEqual(['ann', 'none'])
    expect(groupTasks(tasks, sections, 'priority', today).map((g) => g.key)).toEqual(['high', 'low'])
    expect(groupTasks(tasks, sections, 'due', today).map((g) => g.key)).toEqual(['overdue', 'none'])
  })
})

describe('newTaskTarget (B5: “New task” always creates, at the top of the first visible group)', () => {
  const s1: Section = { id: 'S1', name: 'To do', position: 'a', is_done_column: false, wip_limit: null }
  const s2: Section = { id: 'S2', name: 'Doing', position: 'b', is_done_column: false, wip_limit: null }
  const a = task({ id: 'A', section_id: 'S1' })
  const b = task({ id: 'B', section_id: 'S2', assignee_sub: 'sub-ada', priority: 'high' })

  it('list by section: the first group, above its first task', () => {
    expect(newTaskTarget('list', groupTasks([a, b], [s1, s2], 'section', today), 'section', today)).toEqual({ section_id: 'S1', before_id: 'A' })
  })

  it('a project with no sections: the “No section” group', () => {
    expect(newTaskTarget('list', groupTasks([], [], 'section', today), 'section', today)).toEqual({ section_id: null })
    expect(newTaskTarget('board', [], 'section', today)).toEqual({ section_id: null })
  })

  it('an empty first section: into it', () => {
    expect(newTaskTarget('board', groupTasks([b], [s1, s2], 'section', today), 'section', today)).toEqual({ section_id: 'S1' })
  })

  it('grouped by something else: the first visible group, with its value', () => {
    expect(newTaskTarget('list', groupTasks([b], [s1, s2], 'assignee', today), 'assignee', today)).toEqual({ section_id: 'S2', before_id: 'B', assignee_sub: 'sub-ada' })
    expect(newTaskTarget('list', groupTasks([b], [s1, s2], 'priority', today), 'priority', today)).toEqual({ section_id: 'S2', before_id: 'B', priority: 'high' })
    expect(newTaskTarget('list', groupTasks([task({ id: 'C', due_on: today })], [s1], 'due', today), 'due', today)).toEqual({ section_id: 'S1', before_id: 'C', due_on: today })
  })

  it('calendar: today', () => {
    expect(newTaskTarget('calendar', groupTasks([a], [s1], 'section', today), 'section', today)).toEqual({ section_id: 'S1', before_id: 'A', due_on: today })
  })
})
