import { describe, expect, it } from 'vitest'
import { assigneesOf, assignMe, handOverAssignee, isAssignee, MAX_ASSIGNEES, moveAssignee, moveAssigneeTo, removeAssignee, replacePrimary, toggleAssignee, withAssignees } from './assignees'
import { filterTasks } from './view'
import { changedFields } from '@/realtime/fields'
import type { BoardTask } from './types'

/* M7.2a (ADR-0027, Figma 182:28544): 1–N assignees in order; the first is the primary. */
describe('the assignee list', () => {
  it('reads the list, or the primary alone from an older shape', () => {
    expect(assigneesOf({ assignee_sub: 'anna', assignees: ['anna', 'bence'] })).toEqual(['anna', 'bence'])
    expect(assigneesOf({ assignee_sub: 'anna' })).toEqual(['anna'])
    expect(assigneesOf({ assignee_sub: null })).toEqual([])
  })

  it('ticking someone adds them at the end; unticking takes them out', () => {
    expect(toggleAssignee(['anna', 'bence'], 'kata')).toEqual(['anna', 'bence', 'kata'])
    expect(toggleAssignee(['anna', 'bence', 'kata'], 'bence')).toEqual(['anna', 'kata'])
  })

  it('removing the primary promotes the next one', () => {
    const next = removeAssignee(['anna', 'bence', 'tamas'], 'anna')
    expect(next).toEqual(['bence', 'tamas'])
    expect(withAssignees(next)).toEqual({ assignees: ['bence', 'tamas'], assignee_sub: 'bence' })
    expect(withAssignees([])).toEqual({ assignees: [], assignee_sub: null })
  })

  it('takes at most 20', () => {
    const full = Array.from({ length: MAX_ASSIGNEES }, (_, i) => `p${i}`)
    expect(MAX_ASSIGNEES).toBe(20)
    expect(toggleAssignee(full, 'one-more')).toBe(full)
    expect(assignMe(full, 'me')).toBe(full)
  })

  it('moves one place up or down, and the ends stay put', () => {
    expect(moveAssignee(['a', 'b', 'c'], 'c', -1)).toEqual(['a', 'c', 'b'])
    expect(moveAssignee(['a', 'b', 'c'], 'a', 1)).toEqual(['b', 'a', 'c'])
    const list = ['a', 'b']
    expect(moveAssignee(list, 'a', -1)).toBe(list)
    expect(moveAssigneeTo(['a', 'b', 'c'], 'c', 'a')).toEqual(['c', 'a', 'b'])
  })

  it('an old client’s primary change replaces the primary and keeps the others (ADR-0027)', () => {
    expect(replacePrimary(['anna', 'bence'], 'kata')).toEqual(['kata', 'bence'])
    expect(replacePrimary(['anna', 'bence', 'kata'], 'kata')).toEqual(['kata', 'bence'])
    expect(replacePrimary(['anna', 'bence'], null)).toEqual(['bence'])
  })

  it('a Workload hand-over: the taker takes the giver’s place; already on it — the giver just leaves', () => {
    expect(handOverAssignee(['anna', 'bence', 'kata'], 'bence', 'dora')).toEqual(['anna', 'dora', 'kata'])
    expect(handOverAssignee(['anna', 'bence', 'kata'], 'bence', 'anna')).toEqual(['anna', 'kata'])
    expect(handOverAssignee(['anna'], 'bence', 'dora')).toEqual(['anna', 'dora'])
    expect(handOverAssignee(['anna', 'bence'], 'bence', 'bence')).toEqual(['anna', 'bence'])
  })

  it('“assigned to me” is any of the assignees — not only the primary', () => {
    expect(isAssignee({ assignee_sub: 'anna', assignees: ['anna', 'me'] }, 'me')).toBe(true)
    expect(isAssignee({ assignee_sub: 'anna', assignees: ['anna'] }, 'me')).toBe(false)
    expect(isAssignee({ assignee_sub: 'me' }, 'me')).toBe(true)
    expect(isAssignee({ assignee_sub: null, assignees: [] }, '')).toBe(false)
  })
})

describe('filters match any assignee (Figma 182:28707)', () => {
  const row = (id: string, assignees: string[]): BoardTask => ({
    id, title: id, assignee_sub: assignees[0] ?? null, assignees, priority: 'none', start_on: null, due_on: null, due_at: null,
    completed: false, completed_at: null, version: 1, created_at: null, section_id: 'S1', position: id, subtasks: { total: 0, done: 0 },
  })
  const tasks = [row('mine-primary', ['me', 'anna']), row('mine-second', ['anna', 'me']), row('others', ['anna']), row('nobody', [])]

  it('“Only mine” keeps every task I am on', () => {
    expect(filterTasks(tasks, { mine: true }, 'me', '2026-12-02', 1).map((t) => t.id)).toEqual(['mine-primary', 'mine-second'])
  })

  it('the assignee checkboxes match a person anywhere in the list', () => {
    expect(filterTasks(tasks, { assignees: ['anna'] }, 'me', '2026-12-02', 1).map((t) => t.id)).toEqual(['mine-primary', 'mine-second', 'others'])
  })
})

describe('realtime: a change of the list is a change of the assignee', () => {
  it('compares lists by value', () => {
    expect(changedFields({ assignee_sub: 'a', assignees: ['a', 'b'] }, { assignee_sub: 'a', assignees: ['a', 'b'] })).toEqual([])
    expect(changedFields({ assignee_sub: 'a', assignees: ['a', 'b'] }, { assignee_sub: 'a', assignees: ['a', 'c'] })).toEqual(['assignee'])
    expect(changedFields({ assignee_sub: 'a', assignees: ['a', 'b'] }, { assignee_sub: 'a', assignees: ['b', 'a'] })).toEqual(['assignee'])
    // An older shape without the list says nothing about it.
    expect(changedFields({ assignee_sub: 'a' }, { assignee_sub: 'a', assignees: ['a'] })).toEqual([])
  })
})
