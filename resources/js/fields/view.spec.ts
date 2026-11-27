import { describe, expect, it } from 'vitest'
import type { CustomField } from './api'
import { filterByExtras, sortByField } from './view'

const tasks = [{ id: 'a' }, { id: 'b' }, { id: 'c' }]
const select: CustomField = { id: 'F1', project_id: 'P', name: 'Type', type: 'select', show_on_cards: false, options: [{ id: 'O1', name: 'Zeta', color: 'task' }, { id: 'O2', name: 'Alpha', color: 'task' }] }
const number: CustomField = { ...select, id: 'F2', name: 'Estimate', type: 'number', options: [] }
const extras = {
  labels: { a: ['L1'], b: ['L2'] },
  values: { a: { F1: 'O2', F2: 10, F3: ['X', 'Y'], F4: true }, b: { F1: 'O1', F2: 2.5, F4: false }, c: {} },
}

describe('filtering by labels and custom fields (spec 7.5)', () => {
  it('keeps tasks with any wanted label', () => {
    expect(filterByExtras(tasks, extras, ['L1', 'L9'], {}).map((t) => t.id)).toEqual(['a'])
    expect(filterByExtras(tasks, extras, [], {})).toBe(tasks)
  })
  it('matches a select option, a multi-select option, a checked box — all of them at once', () => {
    expect(filterByExtras(tasks, extras, [], { F1: 'O1' }).map((t) => t.id)).toEqual(['b'])
    expect(filterByExtras(tasks, extras, [], { F3: 'Y' }).map((t) => t.id)).toEqual(['a'])
    expect(filterByExtras(tasks, extras, [], { F4: '1' }).map((t) => t.id)).toEqual(['a'])
    expect(filterByExtras(tasks, extras, ['L1'], { F1: 'O1' })).toEqual([])
  })
  it('works before the extras arrived: a filter then shows nothing rather than everything', () => {
    expect(filterByExtras(tasks, null, ['L1'], {})).toEqual([])
  })
})

describe('sorting by a custom field (spec 7.5)', () => {
  it('orders numbers as numbers, empty last in both directions', () => {
    expect(sortByField(tasks, number, extras.values, 'asc', 'en', {}).map((t) => t.id)).toEqual(['b', 'a', 'c'])
    expect(sortByField(tasks, number, extras.values, 'desc', 'en', {}).map((t) => t.id)).toEqual(['a', 'b', 'c'])
  })
  it('orders a select by the order of its options, not by their names', () => {
    expect(sortByField(tasks, select, extras.values, 'asc', 'en', {}).map((t) => t.id)).toEqual(['b', 'a', 'c'])
  })
  it('leaves the list alone when the field is gone', () => {
    expect(sortByField(tasks, undefined, extras.values, 'asc', 'en', {})).toBe(tasks)
  })
})
