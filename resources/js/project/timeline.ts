import { addDaysIso, utcToZoned, zonedToUtc } from './dates'
import { dueDay, startOfWeek, type Dated } from './calendar'

/**
 * M7.5 (Figma 167:26618, dev notes 1–5): the Timeline's date math — pure, so it can be tested.
 * Every day is a plain YYYY-MM-DD string: an all-day date (DATE) never moves with a time zone; only a
 * timed due date (`due_at`) is read in the person's zone, as everywhere else.
 */
export type Zoom = 'day' | 'week' | 'month'
export const ZOOMS: Zoom[] = ['day', 'week', 'month']

export interface TimelineTask extends Dated {
  type?: 'task' | 'milestone' | 'approval'
  blocked_by?: string[]
}

/** A bar (start → due), a dot (due only) or a diamond (a milestone, on its due day). */
export interface Placed {
  kind: 'bar' | 'dot' | 'milestone'
  from: string
  to: string
}

/** Where a task sits on the timeline; null: it waits in Unscheduled (no due day — a start alone too). */
export function placement(task: TimelineTask, timeZone?: string): Placed | null {
  const due = dueDay(task, timeZone)
  if (!due) return null
  if (task.type === 'milestone') return { kind: 'milestone', from: due, to: due }
  if (task.start_on && task.start_on <= due) return { kind: 'bar', from: task.start_on, to: due }
  return { kind: 'dot', from: due, to: due }
}

const ms = (iso: string) => Date.parse(`${iso}T00:00:00Z`)

/** Whole days from `a` to `b` (b − a). */
export function daysBetween(a: string, b: string): number {
  return Math.round((ms(b) - ms(a)) / 86_400_000)
}

/** How many days a range covers, both ends included. */
export const lengthOf = (p: { from: string; to: string }) => daysBetween(p.from, p.to) + 1

const firstOfMonth = (iso: string) => `${iso.slice(0, 7)}-01`
function addMonths(iso: string, by: number): string {
  const d = new Date(`${firstOfMonth(iso)}T00:00:00Z`)
  d.setUTCMonth(d.getUTCMonth() + by)
  return d.toISOString().slice(0, 10)
}
const lastOfMonth = (iso: string) => addDaysIso(addMonths(iso, 1), -1)

/** The least each zoom shows, the margin around the dated tasks, and the furthest it reaches from today. */
const MIN_DAYS: Record<Zoom, number> = { day: 28, week: 56, month: 183 }
const PAD_DAYS: Record<Zoom, number> = { day: 7, week: 14, month: 31 }
const REACH_DAYS = 550

/**
 * The days the grid draws: today and every placed task with a margin, cut to whole weeks (day, week)
 * or whole months (month), at least a few weeks or months, at most ~1.5 years either side of today.
 */
export function windowOf(zoom: Zoom, placed: Placed[], today: string, weekStart: number): { from: string; to: string } {
  let min = today
  let max = today
  for (const p of placed) {
    if (p.from < min) min = p.from
    if (p.to > max) max = p.to
  }
  const floor = addDaysIso(today, -REACH_DAYS)
  const ceil = addDaysIso(today, REACH_DAYS)
  min = addDaysIso(min < floor ? floor : min, -PAD_DAYS[zoom])
  max = addDaysIso(max > ceil ? ceil : max, PAD_DAYS[zoom])
  if (daysBetween(min, max) + 1 < MIN_DAYS[zoom]) max = addDaysIso(min, MIN_DAYS[zoom] - 1)
  if (zoom === 'month') return { from: firstOfMonth(min), to: lastOfMonth(max) }
  const from = startOfWeek(min, weekStart)
  return { from, to: addDaysIso(startOfWeek(max, weekStart), 6) }
}

/** Every day of a window. */
export function daysOf(window: { from: string; to: string }): string[] {
  return Array.from({ length: lengthOf(window) }, (_, i) => addDaysIso(window.from, i))
}

/** ISO 8601 week number (Monday-based, the week with the year's first Thursday is 1). */
export function isoWeek(iso: string): number {
  const d = new Date(`${iso}T00:00:00Z`)
  const weekday = (d.getUTCDay() + 6) % 7 // Monday 0
  d.setUTCDate(d.getUTCDate() - weekday + 3) // that week's Thursday: its year is the week's year
  const yearStart = Date.UTC(d.getUTCFullYear(), 0, 1)
  return Math.ceil(((d.getTime() - yearStart) / 86_400_000 + 1) / 7)
}

/** The header's upper band: a week (day, week zoom) or a month (month zoom), as day offsets in the window. */
export interface Band {
  key: string
  from: string
  to: string
  start: number
  span: number
}
export function bandsOf(zoom: Zoom, window: { from: string; to: string }, weekStart: number): Band[] {
  const out: Band[] = []
  let from = window.from
  while (from <= window.to) {
    const end = zoom === 'month' ? lastOfMonth(from) : addDaysIso(startOfWeek(from, weekStart), 6)
    const to = end > window.to ? window.to : end
    out.push({ key: from, from, to, start: daysBetween(window.from, from), span: daysBetween(from, to) + 1 })
    from = addDaysIso(to, 1)
  }
  return out
}

/** Month zoom: a tick at each week's first day (inside the window). */
export function weekTicks(window: { from: string; to: string }, weekStart: number): { day: string; start: number }[] {
  const out: { day: string; start: number }[] = []
  for (let day = startOfWeek(window.from, weekStart); day <= window.to; day = addDaysIso(day, 7)) {
    if (day >= window.from) out.push({ day, start: daysBetween(window.from, day) })
  }
  return out
}

/** A drag or a key press: the whole range `by` days on. */
export const moved = (p: Placed, by: number): Placed => ({ ...p, from: addDaysIso(p.from, by), to: addDaysIso(p.to, by) })

/** The end (`to`) or the start (`from`) `by` days on — never past the other end. A milestone only moves. */
export function resized(p: Placed, edge: 'from' | 'to', by: number): Placed {
  if (p.kind === 'milestone') return p
  if (edge === 'to') {
    const to = addDaysIso(p.to, by)
    return { ...p, kind: 'bar', to: to < p.from ? p.from : to }
  }
  const from = addDaysIso(p.from, by)
  return { ...p, kind: 'bar', from: from > p.to ? p.to : from }
}

/**
 * The task write for a new range: the due day (an all-day date as it is; a timed one keeps its time of
 * day in the person's zone) and the start — only what changed. A dot that stays one day stays a dot.
 */
export function changesFor(task: TimelineTask, next: Placed, timeZone?: string): Record<string, string | null> {
  const out: Record<string, string | null> = {}
  if (next.to !== dueDay(task, timeZone)) {
    if (task.due_at) out.due_at = zonedToUtc(next.to, utcToZoned(task.due_at, timeZone).time, timeZone)
    else out.due_on = next.to
  }
  if (next.kind === 'bar' && next.from !== task.start_on) out.start_on = next.from
  return out
}

/**
 * Dropped from Unscheduled onto a day (dev note 4): it starts and is due that day; a task that already
 * has an earlier start keeps it; a milestone only gets its day.
 */
export function scheduleOn(task: TimelineTask, day: string): Record<string, string> {
  if (task.type === 'milestone') return { due_on: day }
  if (task.start_on && task.start_on <= day) return { due_on: day }
  return { start_on: day, due_on: day }
}

/** A dependency arrow: from the blocker's end to the successor's start; a conflict when it starts first. */
export interface Arrow {
  from: string
  to: string
  conflict: boolean
}

/**
 * The arrows between placed tasks (dev note 2). A conflict — the successor starts before its blocker
 * ends — is only shown, never rescheduled.
 */
export function arrowsOf(tasks: TimelineTask[], placed: Map<string, Placed>): Arrow[] {
  const out: Arrow[] = []
  for (const task of tasks) {
    const next = placed.get(task.id)
    if (!next) continue
    for (const blocker of task.blocked_by ?? []) {
      const before = placed.get(blocker)
      if (!before || blocker === task.id) continue
      out.push({ from: blocker, to: task.id, conflict: next.from < before.to })
    }
  }
  return out
}

/** The elbow path of an arrow in pixels: out of the blocker's end, down, into the successor's start. */
export function elbow(x1: number, y1: number, x2: number, y2: number, gap: number): string {
  if (x2 - gap >= x1 + gap) {
    const mid = Math.max(x1 + gap, x2 - gap)
    return `M ${x1} ${y1} H ${mid} V ${y2} H ${x2}`
  }
  // Back in time (a conflict): out, down to between the rows, back left, down, in.
  const between = y1 + (y2 - y1) / 2
  return `M ${x1} ${y1} H ${x1 + gap} V ${between} H ${x2 - gap} V ${y2} H ${x2}`
}
