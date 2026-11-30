import { describe, expect, it } from 'vitest'
import { buildLanes, laneKeyOf, laneWrite, NO_LANE, resolveCard, sameCard } from './lanes'
import type { BoardTask, Section } from './types'
import type { CustomField, Label } from '@/fields/api'

const task = (over: Partial<BoardTask>): BoardTask => ({
  id: over.id ?? 'T', title: 'Task', assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null,
  completed: false, completed_at: null, version: 1, created_at: '2026-11-01T00:00:00Z', section_id: 'S1', position: 'V',
  subtasks: { total: 0, done: 0 }, ...over,
})
const sections: Section[] = [
  { id: 'S1', name: 'To do', position: 'a', is_done_column: false, wip_limit: 2 },
  { id: 'S2', name: 'Done', position: 'b', is_done_column: true, wip_limit: null },
]
const members = [{ sub: 'u-b', name: 'Béla', role: 'member' }, { sub: 'u-a', name: 'Anna', role: 'member' }]
const labels = [{ id: 'L1', name: 'Copy' }, { id: 'L2', name: 'Design' }] as Label[]
const field: CustomField = { id: 'F', project_id: 'P', name: 'Type', type: 'select', show_on_cards: true, options: [{ id: 'O1', name: 'Bug', color: 'task' }, { id: 'O2', name: 'Feature', color: 'mail' }] }
const extras = { labels: { T1: ['L2', 'L1'], T2: ['L2'] }, values: { T1: { F: 'O2' } } }

describe('lanes — N1', () => {
  const tasks = [
    task({ id: 'T1', assignee_sub: 'u-b', priority: 'high' }),
    task({ id: 'T2', assignee_sub: 'u-a', section_id: 'S2', completed: true }),
    task({ id: 'T3', assignee_sub: 'u-b' }),
  ]

  it('lanes people by name with "no value" last, every lane holding every column', () => {
    const lanes = buildLanes(tasks, sections, 'assignee', { extras, labels, members, locale: 'hu' })
    expect(lanes.map((l) => l.key)).toEqual(['u-a', 'u-b', NO_LANE])
    expect(lanes[1]!.columns.map((c) => c.key)).toEqual(['S1', 'S2'])
    expect(lanes[1]!.columns[0]!.tasks.map((x) => x.id)).toEqual(['T1', 'T3'])
    expect(lanes[1]).toMatchObject({ count: 2, open: 2, atLimit: true }) // two open in "To do", its limit is 2
    expect(lanes[0]).toMatchObject({ count: 1, open: 0, atLimit: false })
  })

  it('lanes by priority high to low, by the options of a select field, by the first label in label order', () => {
    expect(buildLanes(tasks, sections, 'priority', { extras, labels, members, locale: 'en' }).map((l) => l.key)).toEqual(['urgent', 'high', 'medium', 'low', NO_LANE])
    expect(buildLanes(tasks, sections, 'field', { extras, labels, members, locale: 'en', field }).map((l) => [l.key, l.count])).toEqual([['O1', 0], ['O2', 1], [NO_LANE, 2]])
    expect(laneKeyOf(tasks[0]!, 'label', extras, ['L1', 'L2'])).toBe('L1')
    expect(buildLanes(tasks, sections, 'label', { extras, labels, members, locale: 'en' }).map((l) => l.key)).toEqual(['L1', 'L2', NO_LANE])
    expect(buildLanes(tasks, sections, 'none', { extras, labels, members, locale: 'en' })).toEqual([])
  })

  it('turns a move across lanes into that field\'s write', () => {
    const t1 = tasks[0]!
    expect(laneWrite('assignee', t1, 'u-b', NO_LANE, extras)).toEqual({ kind: 'task', changes: { assignee_sub: null } })
    expect(laneWrite('priority', t1, 'high', 'low', extras)).toEqual({ kind: 'task', changes: { priority: 'low' } })
    expect(laneWrite('priority', t1, 'high', NO_LANE, extras)).toEqual({ kind: 'task', changes: { priority: 'none' } })
    // The lane's label is swapped; the task's other labels stay.
    expect(laneWrite('label', t1, 'L1', 'L3', extras)).toEqual({ kind: 'labels', ids: ['L2', 'L3'] })
    expect(laneWrite('label', t1, 'L1', NO_LANE, extras)).toEqual({ kind: 'labels', ids: ['L2'] })
    expect(laneWrite('field', t1, 'O2', 'O1', extras, 'F')).toEqual({ kind: 'field', fieldId: 'F', value: 'O1' })
    expect(laneWrite('assignee', t1, 'u-b', 'u-b', extras)).toBeNull()
  })
})

describe('card appearance — N2', () => {
  const fields = [field, { ...field, id: 'G', show_on_cards: false }]

  it('starts from everything on and the fields marked for cards', () => {
    expect(resolveCard(null, null, fields)).toEqual({ cover: true, assignee: true, due: true, priority: true, labels: true, subtasks: true, files: true, fields: ['F'] })
  })

  it('takes the project default, then my override; unknown fields drop out', () => {
    const project = { files: false, fields: ['G', 'gone'] }
    expect(resolveCard(null, project, fields)).toMatchObject({ files: false, fields: ['G'] })
    expect(resolveCard({ files: true, cover: false }, project, fields)).toMatchObject({ files: true, cover: false, fields: ['G'] })
    expect(sameCard(resolveCard(null, project, fields), resolveCard({ files: false }, project, fields))).toBe(true)
  })
})
