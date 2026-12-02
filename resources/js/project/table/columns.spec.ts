import { describe, expect, it } from 'vitest'
import type { CustomField } from '@/fields/api'
import type { BoardTask, Section } from '../types'
import {
  addSortLevel, cellText, columnWidth, filterKindOf, groupOf, hideColumn, levelsOf, moveColumn, pickerGroups, resolveColumns,
  setSortLevel, showColumn, sortKeyOf, sortRows, splitLevels, MAX_SORT_LEVELS,
} from './columns'

const field = (id: string, type: CustomField['type'], options: CustomField['options'] = []): CustomField => ({ id, project_id: 'P', name: `F ${id}`, type, show_on_cards: false, options })
const F1 = '01J0000000000000000000000A'
const F2 = '01J0000000000000000000000B'
const fields = [field(F1, 'number'), field(F2, 'select', [{ id: 'o1', name: 'Draft', color: 'task' }, { id: 'o2', name: 'Review', color: 'mail' }])]

const task = (id: string, over: Partial<BoardTask> = {}): BoardTask => ({
  id, title: `Task ${id}`, assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 1, created_at: null, section_id: 'S1', position: id, subtasks: { total: 0, done: 0 }, ...over,
})
const sections: Section[] = [
  { id: 'S1', name: 'To do', position: 'a', is_done_column: false, wip_limit: null },
  { id: 'S2', name: 'Doing', position: 'b', is_done_column: false, wip_limit: null },
]

describe('table columns (Figma 167:26614, dev note 1)', () => {
  it('shows the built-in default and every custom field when nothing is saved; Title is always first', () => {
    expect(resolveColumns(undefined, fields)).toEqual(['title', 'assignees', 'due', 'section', 'priority', 'labels', `field:${F1}`, `field:${F2}`])
    expect(resolveColumns(['due', 'priority'], fields)).toEqual(['title', 'due', 'priority'])
  })

  it('drops a saved column whose custom field is gone, and anything unknown', () => {
    expect(resolveColumns(['title', 'field:01J000000000000000000000ZZ', 'bogus', `field:${F2}`], fields)).toEqual(['title', `field:${F2}`])
  })

  it('never hides Title; shows a hidden column at the end; moves within the visible ones, Title pinned', () => {
    const cols = resolveColumns(undefined, [])
    expect(hideColumn(cols, 'title')).toEqual(cols)
    expect(hideColumn(cols, 'due')).not.toContain('due')
    expect(showColumn(['title', 'due'], 'logged')).toEqual(['title', 'due', 'logged'])
    expect(showColumn(['title', 'due'], 'due')).toEqual(['title', 'due'])
    expect(moveColumn(['title', 'due', 'priority'], 'priority', -1)).toEqual(['title', 'priority', 'due'])
    expect(moveColumn(['title', 'due', 'priority'], 'due', -1)).toEqual(['title', 'due', 'priority'])
    expect(moveColumn(['title', 'due', 'priority'], 'title', 1)).toEqual(['title', 'due', 'priority'])
  })

  it('groups the picker into built-in and custom fields, visible first in their order, search on the name', () => {
    const name = (key: string) => (key.startsWith('field:') ? `F ${key.slice(6)}` : key)
    const groups = pickerGroups(['title', 'priority', 'due'], fields, '', name, 'en')
    expect(groups.builtin.map((c) => [c.key, c.visible])).toEqual([
      ['title', true], ['priority', true], ['due', true], ['assignees', false], ['start', false], ['section', false], ['labels', false], ['completed', false], ['estimate', false], ['logged', false],
    ])
    expect(groups.custom.map((c) => c.key)).toEqual([`field:${F1}`, `field:${F2}`])
    expect(pickerGroups(['title'], fields, 'PRIO', name, 'en').builtin.map((c) => c.key)).toEqual(['priority'])
  })

  it('keeps a width between the limits, the default otherwise', () => {
    expect(columnWidth({}, 'title')).toBe(300)
    expect(columnWidth({ title: 20 }, 'title')).toBe(64)
    expect(columnWidth({ due: 9999 }, 'due')).toBe(640)
    expect(columnWidth({}, `field:${F1}`)).toBe(120)
  })

  it('knows which columns sort, group and filter', () => {
    expect(sortKeyOf('assignees', fields)).toBe('assignee')
    expect(sortKeyOf('labels', fields)).toBeNull()
    expect(sortKeyOf(`field:${F1}`, fields)).toBe(`field:${F1}`)
    expect(sortKeyOf(`field:${F2}`, [field(F2, 'multi_select')])).toBeNull()
    expect(groupOf('section')).toBe('section')
    expect(groupOf('assignees')).toBe('assignee')
    expect(groupOf('logged')).toBeNull()
    expect(filterKindOf('labels', fields)).toBe('labels')
    expect(filterKindOf(`field:${F2}`, fields)).toBe('field')
    expect(filterKindOf(`field:${F1}`, fields)).toBeNull()
  })
})

describe('multi-level sort (dev note 4: three levels at most)', () => {
  it('reads and writes the levels as sort + sort_then', () => {
    expect(levelsOf({})).toEqual([])
    expect(levelsOf({ sort: { field: 'position', dir: 'asc' } })).toEqual([])
    const levels = levelsOf({ sort: { field: 'due', dir: 'asc' }, sort_then: [{ field: 'priority', dir: 'desc' }] })
    expect(levels).toEqual([{ field: 'due', dir: 'asc' }, { field: 'priority', dir: 'desc' }])
    expect(splitLevels(levels)).toEqual({ sort: { field: 'due', dir: 'asc' }, sort_then: [{ field: 'priority', dir: 'desc' }] })
    expect(splitLevels([])).toEqual({ sort: undefined, sort_then: undefined })
  })

  it('“Sort ascending” makes a column the only level; “Add to sort” appends up to three, replacing its own', () => {
    expect(setSortLevel([{ field: 'due', dir: 'asc' }, { field: 'title', dir: 'asc' }], 'priority', 'desc')).toEqual([{ field: 'priority', dir: 'desc' }])
    let levels = addSortLevel([], 'due', 'asc')
    levels = addSortLevel(levels, 'priority', 'desc')
    levels = addSortLevel(levels, 'title', 'asc')
    expect(levels).toHaveLength(MAX_SORT_LEVELS)
    expect(addSortLevel(levels, 'start', 'asc')).toEqual(levels)
    expect(addSortLevel(levels, 'priority', 'asc')).toEqual([{ field: 'due', dir: 'asc' }, { field: 'priority', dir: 'asc' }, { field: 'title', dir: 'asc' }])
  })

  it('sorts by level after level; empty values last in either direction; ties keep the manual order', () => {
    const tasks = [
      task('a', { due_on: '2026-12-04', priority: 'low' }),
      task('b', { due_on: '2026-12-04', priority: 'high' }),
      task('c', { due_on: null, priority: 'urgent' }),
      task('d', { due_on: '2026-12-01', priority: 'none' }),
    ]
    const ctx = { locale: 'en', sections, extras: null, people: {} }
    expect(sortRows(tasks, [{ field: 'due', dir: 'asc' }, { field: 'priority', dir: 'desc' }], ctx).map((x) => x.id)).toEqual(['d', 'b', 'a', 'c'])
    expect(sortRows(tasks, [{ field: 'due', dir: 'desc' }], ctx).map((x) => x.id)).toEqual(['a', 'b', 'd', 'c'])
    expect(sortRows(tasks, [], ctx).map((x) => x.id)).toEqual(['a', 'b', 'c', 'd'])
  })

  it('sorts by section order, estimate, logged time, completion, assignee name and a custom field', () => {
    const tasks = [
      task('a', { section_id: 'S2', estimate_minutes: 30, logged_minutes: 5, completed: true, assignee_sub: 'u2', assignees: ['u2'] }),
      task('b', { section_id: 'S1', estimate_minutes: null, logged_minutes: 50, completed: false, assignee_sub: 'u1', assignees: ['u1'] }),
    ]
    const extras = { fields, values: { a: { [F1]: 3 }, b: { [F1]: 10 } }, labels: {}, editable: true }
    const ctx = { locale: 'en', sections, extras, people: { u1: 'Anna', u2: 'Bence' } }
    expect(sortRows(tasks, [{ field: 'section', dir: 'asc' }], ctx).map((x) => x.id)).toEqual(['b', 'a'])
    expect(sortRows(tasks, [{ field: 'estimate', dir: 'asc' }], ctx).map((x) => x.id)).toEqual(['a', 'b'])
    expect(sortRows(tasks, [{ field: 'logged', dir: 'desc' }], ctx).map((x) => x.id)).toEqual(['b', 'a'])
    expect(sortRows(tasks, [{ field: 'completed', dir: 'asc' }], ctx).map((x) => x.id)).toEqual(['b', 'a'])
    expect(sortRows(tasks, [{ field: 'assignee', dir: 'desc' }], ctx).map((x) => x.id)).toEqual(['a', 'b'])
    expect(sortRows(tasks, [{ field: `field:${F1}`, dir: 'desc' }], ctx).map((x) => x.id)).toEqual(['b', 'a'])
  })
})

describe('cell text (read-only cells, the phone and screen readers)', () => {
  it('reads a custom field value and an empty one', () => {
    const extras = { fields, values: { a: { [F1]: 1200, [F2]: 'o2' } }, labels: {}, editable: true }
    expect(cellText(task('a'), `field:${F1}`, { locale: 'en', extras, people: {} })).toBe('1,200')
    expect(cellText(task('a'), `field:${F2}`, { locale: 'en', extras, people: {} })).toBe('Review')
    expect(cellText(task('b'), `field:${F2}`, { locale: 'en', extras, people: {} })).toBe('')
  })
})
