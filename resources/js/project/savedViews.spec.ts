import { describe, expect, it } from 'vitest'
import { applyConfig, configOf, filterCount, moveTarget, persistedPrefs, sameConfig, searchViews, splitViews, type SavedView } from './savedViews'

const view = (id: string, shared: boolean, name = id, position = 'a0'): SavedView => ({
  id, project_id: 'P', name, view_type: 'list', config: {}, shared, mine: !shared, can_edit: true, position, version: 1, created_at: null, updated_at: null,
})

describe('saved views (M7.3, Figma 167:26610)', () => {
  it('keeps only the view settings in a config, without the defaults', () => {
    expect(configOf({
      filter: { mine: true, week: false, assignees: [], labels: ['L1'], fields: {}, status: 'all' },
      sort: { field: 'due', dir: 'asc' },
      group: 'section',
      collapsed: ['S1'],
      board_scroll: 120,
      lanes: { by: 'assignee', collapsed: ['me'] },
      card: null,
    })).toEqual({ filter: { mine: true, labels: ['L1'] }, sort: { field: 'due', dir: 'asc' }, lanes: { by: 'assignee' } })
    expect(configOf({ sort: { field: 'position', dir: 'asc' }, group: 'section', lanes: { by: 'none' } })).toEqual({})
  })

  it('M7.5: a timeline view keeps its zoom and grouping; any other type leaves them out (the server refuses them)', () => {
    const prefs = { zoom: 'month' as const, timeline_group: 'assignee' as const, sort: { field: 'due' as const, dir: 'asc' as const } }
    expect(configOf(prefs, 'timeline')).toEqual({ zoom: 'month', timeline_group: 'assignee', sort: { field: 'due', dir: 'asc' } })
    expect(configOf(prefs, 'list')).toEqual({ sort: { field: 'due', dir: 'asc' } })
    expect(configOf({ zoom: 'week', timeline_group: 'section' }, 'timeline')).toEqual({})
    expect(applyConfig({ zoom: 'day' }, { zoom: 'month' })).toEqual({ zoom: 'month' })
    expect(applyConfig({ zoom: 'day' }, {})).toEqual({})
  })

  it('compares configs by meaning, not by key order or list order', () => {
    expect(sameConfig({ filter: { assignees: ['b', 'a'], mine: true } }, { filter: { mine: true, assignees: ['a', 'b'] }, group: 'section' })).toBe(true)
    expect(sameConfig({ sort: { field: 'due', dir: 'asc' } }, { sort: { field: 'due', dir: 'desc' } })).toBe(false)
    expect(sameConfig({}, { filter: { status: 'all' }, card: null })).toBe(true)
    expect(sameConfig({ card: { cover: false } }, {})).toBe(false)
  })

  it('applies a view over the person\'s preferences and gives the default back untouched', () => {
    const prefs = { filter: { overdue: true }, group: 'priority' as const, collapsed: ['S1'], board_scroll: 40, lanes: { by: 'priority' as const, collapsed: ['high'] } }
    const applied = applyConfig(prefs, { sort: { field: 'title', dir: 'desc' }, lanes: { by: 'assignee' } })
    expect(applied).toEqual({ collapsed: ['S1'], board_scroll: 40, sort: { field: 'title', dir: 'desc' }, lanes: { by: 'assignee', collapsed: [] } })
    // While a view is on, only the personal keys of the current state are saved; the view keys stay the default's.
    expect(persistedPrefs({ ...applied, collapsed: ['S2'] }, prefs)).toEqual({ collapsed: ['S2'], board_scroll: 40, filter: { overdue: true }, group: 'priority', lanes: { by: 'priority', collapsed: ['high'] } })
  })

  it('counts the filters a view narrows by', () => {
    expect(filterCount({ filter: { mine: true, assignees: ['a'], fields: { F: 'x', G: 'y' }, status: 'open' } })).toBe(4)
    expect(filterCount({})).toBe(0)
  })

  it('splits personal and shared, and finds a view by any part of its name', () => {
    const list = [view('A', false, 'My overdue'), view('B', true, 'Sprint board'), view('C', true, 'Blocked by légal')]
    expect(splitViews(list)).toEqual({ personal: [list[0]], shared: [list[1], list[2]] })
    expect(searchViews(list, '  BOARD ', 'en').map((v) => v.id)).toEqual(['B'])
    expect(searchViews(list, 'legal', 'en').map((v) => v.id)).toEqual(['C'])
    expect(searchViews(list, '', 'en')).toHaveLength(3)
  })

  it('moves a view one step within its own group', () => {
    const list = [view('A', false), view('B', false), view('S1', true), view('S2', true)]
    expect(moveTarget(list, 'B', -1)).toEqual({ before_id: 'A' })
    expect(moveTarget(list, 'A', 1)).toEqual({ after_id: 'B' })
    expect(moveTarget(list, 'A', -1)).toBeNull()
    expect(moveTarget(list, 'B', 1)).toBeNull() // never across into the shared group
    expect(moveTarget(list, 'S1', 1)).toEqual({ after_id: 'S2' })
  })
})

describe('a table view (M7.4)', () => {
  const prefs = {
    sort: { field: 'due' as const, dir: 'asc' as const },
    table_sort: [{ field: 'logged' as const, dir: 'desc' as const }, { field: 'priority' as const, dir: 'desc' as const }],
    columns: ['title', 'due', 'logged'],
    widths: { title: 320 },
    collapsed: ['S1'],
  }

  it('saves the columns, widths and then-by levels only in a table view', () => {
    expect(configOf(prefs, 'table')).toEqual({ table_sort: prefs.table_sort, columns: prefs.columns, widths: prefs.widths })
    expect(configOf(prefs, 'list')).toEqual({ sort: prefs.sort })
  })

  it('puts a table view’s layout over the person’s and keeps collapsed groups personal', () => {
    const applied = applyConfig(prefs, { columns: ['title', 'start'], table_sort: [{ field: 'title', dir: 'asc' }] })
    expect(applied).toEqual({ collapsed: ['S1'], columns: ['title', 'start'], table_sort: [{ field: 'title', dir: 'asc' }] })
    expect(sameConfig(configOf(applied, 'table'), { table_sort: [{ field: 'title', dir: 'asc' }], columns: ['title', 'start'] })).toBe(true)
  })
})
