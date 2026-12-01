import { addDaysIso, utcToZoned, zonedToUtc } from './dates'

/** M3.6 (spec 7.4, Figma 113:4120 / 113:4567): the calendar's dates — pure, so they can be tested. */
export interface Dated {
  id: string
  start_on: string | null
  due_on: string | null
  due_at: string | null
}

const weekdayOf = (iso: string) => new Date(`${iso}T00:00:00Z`).getUTCDay() // 0 = Sunday

/** The first day of the week that holds `iso` (weekStart: 0 Sunday, 1 Monday). */
export function startOfWeek(iso: string, weekStart: number): string {
  return addDaysIso(iso, -((weekdayOf(iso) - weekStart + 7) % 7))
}

/** The days of a week, or of the six weeks that show a month. */
export function daysOf(mode: 'month' | 'week', cursor: string, weekStart: number): string[] {
  const first = mode === 'week' ? startOfWeek(cursor, weekStart) : startOfWeek(`${cursor.slice(0, 7)}-01`, weekStart)
  return Array.from({ length: mode === 'week' ? 7 : 42 }, (_, i) => addDaysIso(first, i))
}

/** The cursor one month / week on or back. */
export function shift(mode: 'month' | 'week', cursor: string, by: 1 | -1): string {
  if (mode === 'week') return addDaysIso(cursor, 7 * by)
  const d = new Date(`${cursor.slice(0, 7)}-01T00:00:00Z`)
  d.setUTCMonth(d.getUTCMonth() + by)
  return d.toISOString().slice(0, 10)
}

/** The day a task is due where the person is (a timed due date follows their time zone). */
export function dueDay(task: Dated, timeZone?: string): string | null {
  return task.due_on ?? (task.due_at ? utcToZoned(task.due_at, timeZone).date : null)
}

/** Every day a task shows on: from its start to its due day (a bar), or just its due day. */
export function span(task: Dated, timeZone?: string): { from: string; to: string } | null {
  const to = dueDay(task, timeZone)
  if (!to) return null
  return { from: task.start_on && task.start_on < to ? task.start_on : to, to }
}

/** day → the tasks shown on it, for the given days only. */
export function byDay<T extends Dated>(tasks: T[], days: string[], timeZone?: string): Record<string, T[]> {
  const out: Record<string, T[]> = Object.fromEntries(days.map((d) => [d, [] as T[]]))
  const [first, last] = [days[0]!, days[days.length - 1]!]
  for (const task of tasks) {
    const s = span(task, timeZone)
    if (!s || s.to < first || s.from > last) continue
    for (let day = s.from < first ? first : s.from; day <= s.to && day <= last; day = addDaysIso(day, 1)) out[day]!.push(task)
  }
  return out
}

/**
 * Moving a task to another day: an all-day due date becomes that day; a timed one keeps its time
 * of day there; the start date keeps its distance from the due date.
 */
export function moveTo(task: Dated, day: string, timeZone?: string): { due_on?: string; due_at?: string; start_on?: string } {
  const from = dueDay(task, timeZone)
  const changes: { due_on?: string; due_at?: string; start_on?: string } = task.due_at
    ? { due_at: zonedToUtc(day, utcToZoned(task.due_at, timeZone).time, timeZone) }
    : { due_on: day }
  if (task.start_on && from) {
    const gap = Math.round((Date.parse(`${from}T00:00:00Z`) - Date.parse(`${task.start_on}T00:00:00Z`)) / 86_400_000)
    changes.start_on = addDaysIso(day, -gap)
  }
  return changes
}

/**
 * M6.2 T4: which part of a range bar a day is — 'start' (its first day, or the first day of a week
 * row it continues into), 'middle', 'end' (its last day); null for a single-day task.
 */
export function barPart(task: Dated, day: string, weekStart: number, timeZone?: string): 'start' | 'middle' | 'end' | null {
  const s = span(task, timeZone)
  if (!s || s.from === s.to || day < s.from || day > s.to) return null
  if (day === s.from || day === startOfWeek(day, weekStart)) return 'start'
  return day === s.to ? 'end' : 'middle'
}

/** M6.10 (Figma 153:25888): one task's piece of a month row — its first column, how many days, its lane. */
export interface Segment<T> {
  task: T
  /** 0–6: the column it starts in. */
  start: number
  span: number
  lane: number
  /** It began in an earlier week (drawn with a ▸ continuation). */
  continues: boolean
  /** It goes on into the next week. */
  carries: boolean
}

/**
 * The bars of one week row: a range is one bar from its start to its due day (cut at the row's
 * edges), a single-day task a one-day pill. Lanes: earliest first, the longer first, each in the
 * first lane free over its days.
 */
export function weekSegments<T extends Dated>(tasks: T[], week: string[], timeZone?: string): Segment<T>[] {
  const [first, last] = [week[0]!, week[week.length - 1]!]
  const pieces: Omit<Segment<T>, 'lane'>[] = []
  for (const task of tasks) {
    const s = span(task, timeZone)
    if (!s || s.to < first || s.from > last) continue
    const start = s.from < first ? 0 : week.indexOf(s.from)
    const end = s.to > last ? week.length - 1 : week.indexOf(s.to)
    pieces.push({ task, start, span: end - start + 1, continues: s.from < first, carries: s.to > last })
  }
  pieces.sort((a, b) => a.start - b.start || b.span - a.span || a.task.id.localeCompare(b.task.id))
  const ends: number[] = [] // per lane: the last column taken
  return pieces.map((p) => {
    let lane = ends.findIndex((end) => end < p.start)
    if (lane < 0) lane = ends.length
    ends[lane] = p.start + p.span - 1
    return { ...p, lane }
  })
}
