import { describe, expect, it } from 'vitest'
import { barOf, cellLevelOf, daysBetween, dueDay, hours, level, recompute, shiftChanges, spread, topTasks, weekLabel } from './workload'
import type { WorkloadCell, WorkloadData, WorkloadTask } from './api'

const cell = (over: Partial<WorkloadCell> = {}): WorkloadCell => ({ minutes: 0, count: 0, unestimated: 0, capacity_minutes: 2400, away: null, tasks: [], ...over })
const task = (over: Partial<WorkloadTask>): WorkloadTask => ({
  id: 'T', title: 'Task', assignee_sub: 'u', project_id: 'P', start_on: null, due_on: '2026-12-02', due_at: null, estimate_minutes: null, version: 1, can_edit: true, ...over,
})

describe('workload — N8', () => {
  it('colours ≤ 80 % accent, up to 100 % warning, above it danger (dev note 2)', () => {
    expect(level(32 * 60, 2400)).toBe('ok')
    expect(level(36 * 60, 2400)).toBe('warn')
    expect(level(40 * 60, 2400)).toBe('warn')
    expect(level(44 * 60, 2400)).toBe('over')
    // No capacity left (away): any load is too much.
    expect(level(60, 0)).toBe('over')
    expect(level(0, 0)).toBe('ok')
  })

  it('scales hours against the capacity and counts against the busiest cell', () => {
    expect(barOf(cell({ minutes: 3000 }), 'hours', 0)).toEqual({ value: 2400, max: 2400 })
    expect(barOf(cell({ count: 2 }), 'count', 8)).toEqual({ value: 2, max: 8 })
    // M6.13 (H54 (3)): with a weekly task limit, counts against the limit.
    expect(barOf(cell({ count: 7 }), 'count', 8, 5)).toEqual({ value: 5, max: 5 })
  })

  it('M6.13 (H54 (3)): task count signals only against a set limit, with the hours thresholds', () => {
    expect(cellLevelOf(cell({ count: 9 }), 'count', null)).toBe('ok')
    expect(cellLevelOf(cell({ count: 4 }), 'count', 5)).toBe('ok')
    expect(cellLevelOf(cell({ count: 5 }), 'count', 5)).toBe('warn')
    expect(cellLevelOf(cell({ count: 6 }), 'count', 5)).toBe('over')
    expect(cellLevelOf(cell({ minutes: 3000, count: 0 }), 'hours', 5)).toBe('over')
  })

  it('prints hours to one decimal in the reader\'s language', () => {
    expect(hours(90, 'en')).toBe('1.5')
    expect(hours(90, 'hu')).toBe('1,5')
    expect(hours(2400, 'de')).toBe('40')
  })

  it('names a week by its range, across a month too', () => {
    expect(weekLabel('2026-11-30', '2026-12-06', 'en')).toMatch(/Nov 30\s*–\s*Dec 6/)
    expect(weekLabel('2026-12-07', '2026-12-13', 'en')).toMatch(/Dec 7\s*–\s*13/)
  })

  it('moves start and due together by whole weeks; a timed due date keeps its time', () => {
    expect(shiftChanges(task({ start_on: '2026-12-01', due_on: '2026-12-02' }), 1)).toEqual({ start_on: '2026-12-08', due_on: '2026-12-09' })
    expect(shiftChanges(task({ due_on: null, due_at: '2026-12-02T15:00:00Z' }), -1)).toEqual({ due_at: '2026-11-25T15:00:00Z' })
    expect(daysBetween('2026-11-30', '2026-12-14')).toBe(14)
  })

  it('lists the heaviest tasks first and sums the rest', () => {
    const tasks = new Map([
      ['A', task({ id: 'A', title: 'Blog', estimate_minutes: 840 })],
      ['B', task({ id: 'B', title: 'Landing', estimate_minutes: 960 })],
      ['C', task({ id: 'C', title: 'Photos', estimate_minutes: 600 })],
      ['D', task({ id: 'D', title: 'Alt text', estimate_minutes: 180 })],
      ['E', task({ id: 'E', title: 'Captions', estimate_minutes: 180 })],
    ])
    const top = topTasks(cell({ tasks: ['A', 'B', 'C', 'D', 'E'] }), tasks)
    expect(top.shown.map((t) => t.title)).toEqual(['Landing', 'Blog', 'Photos'])
    expect(top.more).toBe(2)
    expect(top.moreMinutes).toBe(360)
  })

  it('spreads like the server: working days between start and due, or the due day alone', () => {
    expect([...spread('2026-11-30', '2026-12-11', '2026-11-30', 6)]).toEqual([[0, 0.5], [1, 0.5]])
    // A weekend-only range sits on its due day.
    expect([...spread('2026-12-05', '2026-12-06', '2026-11-30', 6)]).toEqual([[0, 1]])
    // Outside the range: nothing.
    expect([...spread('2026-11-20', '2026-11-20', '2026-11-30', 6)]).toEqual([])
    expect(dueDay(task({ due_on: null, due_at: '2026-12-02T23:30:00Z' }), 'Europe/Budapest')).toBe('2026-12-03')
    expect(dueDay(task({ due_on: null, due_at: '2026-12-02T23:30:00Z' }), 'America/Mexico_City')).toBe('2026-12-02')
  })

  it('redraws every cell from the tasks after a drag (optimistic)', () => {
    const data: WorkloadData = {
      from: '2026-11-30', weeks: [{ start: '2026-11-30', end: '2026-12-06' }, { start: '2026-12-07', end: '2026-12-13' }],
      default_mode: 'hours', default_hours: 40, capacity_edit: 'all', project_role: null,
      people: [
        { sub: 'a', name: 'Anna', guest: false, hours_per_week: 40, working_days: [1, 2, 3, 4, 5], task_limit: null, cells: [cell(), cell()] },
        { sub: 'b', name: 'Bence', guest: false, hours_per_week: 40, working_days: [1, 2, 3, 4, 5], task_limit: null, cells: [cell(), cell()] },
      ],
      tasks: [task({ id: 'X', assignee_sub: 'a', start_on: '2026-11-30', due_on: '2026-12-11', estimate_minutes: 600 })],
    }
    recompute(data, 'UTC')
    expect(data.people[0]!.cells.map((c) => c.minutes)).toEqual([300, 300])
    data.tasks[0] = { ...data.tasks[0]!, assignee_sub: 'b', start_on: '2026-12-07', due_on: '2026-12-08' }
    recompute(data, 'UTC')
    expect(data.people[0]!.cells.map((c) => c.minutes)).toEqual([0, 0])
    expect(data.people[1]!.cells.map((c) => c.minutes)).toEqual([0, 600])
    expect(data.people[1]!.cells[1]!.tasks).toEqual(['X'])
  })

  it('M7.2a: a task with several assignees weighs in full on each of them (ADR-0027)', () => {
    const row = (sub: string) => ({ sub, name: sub, guest: false, hours_per_week: 40, working_days: [1, 2, 3, 4, 5], task_limit: null, cells: [cell()] })
    const data: WorkloadData = {
      from: '2026-11-30', weeks: [{ start: '2026-11-30', end: '2026-12-06' }],
      default_mode: 'hours', default_hours: 40, capacity_edit: 'all', project_role: null,
      people: [row('a'), row('b'), row('c')],
      tasks: [task({ id: 'X', assignee_sub: 'a', assignees: ['a', 'b'], due_on: '2026-12-02', estimate_minutes: 120 })],
    }
    recompute(data, 'UTC')
    expect(data.people.map((p) => [p.cells[0]!.minutes, p.cells[0]!.count])).toEqual([[120, 1], [120, 1], [0, 0]])
  })
})
