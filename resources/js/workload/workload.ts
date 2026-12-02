import { addDaysIso } from '@/project/dates'
import type { WorkloadCell, WorkloadData, WorkloadTask } from './api'

/**
 * M6.3 N8 — the Workload's arithmetic (dev note 2, Figma 141:21436): a cell's level by its share
 * of the capacity (≤ 80 % accent, 80–100 % warning, > 100 % danger — the number is always printed
 * too), the bar's length, the week headers and what a drag to another week writes.
 */
export type Level = 'ok' | 'warn' | 'over'
export type Mode = 'hours' | 'count'

export function level(minutes: number, capacity: number): Level {
  if (capacity <= 0) return minutes > 0 ? 'over' : 'ok'
  const share = minutes / capacity
  return share > 1 ? 'over' : share > 0.8 ? 'warn' : 'ok'
}

/**
 * A cell's level in either mode. Task count (M6.13, H54 (3)): against the person's weekly task limit
 * with the same thresholds as hours; no limit — no signal (always 'ok', as before).
 */
export function cellLevelOf(cell: WorkloadCell, mode: Mode, taskLimit: number | null): Level {
  if (mode === 'hours') return level(cell.minutes, cell.capacity_minutes)
  return taskLimit === null ? 'ok' : level(cell.count, taskLimit)
}

/** The bar's value against its scale: hours against the capacity; tasks against the limit, else the busiest cell. */
export function barOf(cell: WorkloadCell, mode: Mode, maxCount: number, taskLimit: number | null = null): { value: number; max: number } {
  if (mode === 'count' && taskLimit !== null) return { value: Math.min(cell.count, taskLimit), max: taskLimit }
  if (mode === 'count') return { value: cell.count, max: Math.max(1, maxCount) }
  return { value: Math.min(cell.minutes, Math.max(cell.capacity_minutes, 1)), max: Math.max(cell.capacity_minutes, 1) }
}

/** Hours, to one decimal at most, in the reader's language. */
export function hours(minutes: number, locale: string): string {
  return new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(minutes / 60)
}

/** "Dec 1 – 7", "29 Dec – 4 Jan": the week's range in the reader's language. */
export function weekLabel(start: string, end: string, locale: string): string {
  const format = new Intl.DateTimeFormat(locale, { month: 'short', day: 'numeric', timeZone: 'UTC' })
  return format.formatRange(new Date(`${start}T00:00:00Z`), new Date(`${end}T00:00:00Z`))
}

/** Days between two plain dates (b − a). */
export function daysBetween(a: string, b: string): number {
  return Math.round((Date.parse(`${b}T00:00:00Z`) - Date.parse(`${a}T00:00:00Z`)) / 86_400_000)
}

/**
 * Moving a task by whole weeks keeps its length: start and due shift together; a timed due date
 * keeps its time of day. Returns the task PATCH's changes.
 */
export function shiftChanges(task: WorkloadTask, weeks: number): Record<string, string> {
  const days = weeks * 7
  const changes: Record<string, string> = {}
  if (task.start_on) changes.start_on = addDaysIso(task.start_on, days)
  if (task.due_on) changes.due_on = addDaysIso(task.due_on, days)
  if (task.due_at) changes.due_at = new Date(Date.parse(task.due_at) + days * 86_400_000).toISOString().replace('.000Z', 'Z')
  return changes
}

/** The tooltip's first lines: the heaviest tasks first; the rest summed up. */
export function topTasks(cell: WorkloadCell, tasks: Map<string, WorkloadTask>, take = 3): { shown: WorkloadTask[]; more: number; moreMinutes: number } {
  const list = cell.tasks.map((id) => tasks.get(id)).filter((t): t is WorkloadTask => !!t)
  list.sort((a, b) => (b.estimate_minutes ?? 0) - (a.estimate_minutes ?? 0) || a.title.localeCompare(b.title))
  const rest = list.slice(take)
  return { shown: list.slice(0, take), more: rest.length, moreMinutes: rest.reduce((n, t) => n + (t.estimate_minutes ?? 0), 0) }
}

/** The plain day a task is due on, in the viewer's zone (a timed due date falls on its local day). */
export function dueDay(task: WorkloadTask, timeZone: string): string | null {
  if (task.due_on) return task.due_on
  if (!task.due_at) return null
  return new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(task.due_at))
}

/**
 * The server's spread (Queries\Workload::spread), for the optimistic redraw after a drag: the
 * working days (Mon–Fri) from start to due share the task evenly; none — the due day alone.
 */
export function spread(start: string, due: string, rangeStart: string, weeks: number): Map<number, number> {
  const days: string[] = []
  for (let day = start, i = 0; day <= due && i < 366; day = addDaysIso(day, 1), i++) {
    const weekday = new Date(`${day}T00:00:00Z`).getUTCDay()
    if (weekday >= 1 && weekday <= 5) days.push(day)
  }
  const used = days.length > 0 ? days : [due]
  const out = new Map<number, number>()
  for (const day of used) {
    const offset = daysBetween(rangeStart, day)
    const index = Math.floor(offset / 7)
    if (offset < 0 || index >= weeks) continue
    out.set(index, (out.get(index) ?? 0) + 1 / used.length)
  }
  return out
}

/** Every cell's load again from the tasks (capacity and absence stay as the server said). */
export function recompute(data: WorkloadData, timeZone: string): void {
  for (const person of data.people) {
    for (const cell of person.cells) Object.assign(cell, { minutes: 0, count: 0, unestimated: 0, tasks: [] })
  }
  const rows = new Map(data.people.map((p) => [p.sub, p]))
  for (const task of data.tasks) {
    const due = dueDay(task, timeZone)
    if (!due) continue
    // M7.2a: the task weighs in full on every assignee's row (ADR-0027).
    for (const sub of new Set(task.assignees?.length ? task.assignees : [task.assignee_sub])) {
      const row = rows.get(sub)
      if (row) place(row, task, due, data)
    }
  }
}

function place(row: WorkloadData['people'][number], task: WorkloadTask, due: string, data: WorkloadData): void {
  const start = task.start_on && task.start_on <= due ? task.start_on : due
  for (const [week, share] of spread(start, due, data.from, data.weeks.length)) {
    const cell = row.cells[week]
    if (!cell) continue
    cell.minutes += Math.round((task.estimate_minutes ?? 0) * share)
    cell.count++
    if (task.estimate_minutes === null) cell.unestimated++
    cell.tasks.push(task.id)
  }
}
