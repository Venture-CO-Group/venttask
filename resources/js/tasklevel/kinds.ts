import { appearance } from '@/settings/appearance'
import { addDaysIso, shortDate, utcToZoned, zonedToUtc } from '@/project/dates'

/** M6.2 (spec 23.2, Figma 138:18615): task types, approval decisions, ranges, reminders — pure helpers. */
export type TaskType = 'task' | 'milestone' | 'approval'
export type ApprovalStatus = 'pending' | 'approved' | 'changes_requested' | 'rejected'
export type Decision = Exclude<ApprovalStatus, 'pending'>

export interface Typed {
  type?: TaskType
  approval_status?: ApprovalStatus | null
  assignee_sub?: string | null
}

export interface Reminder {
  id: string
  task_id: string
  remind_at: string
  state: 'pending' | 'done' | 'dismissed'
  auto: boolean
}

export const typeOf = (task: Typed): TaskType => task.type ?? 'task'

/** The badge tone of an approval status (Figma: info / warning / success / danger). */
export function approvalTone(status: ApprovalStatus): 'info' | 'warning' | 'success' | 'danger' {
  return ({ pending: 'info', changes_requested: 'warning', approved: 'success', rejected: 'danger' } as const)[status]
}

/** "Waiting for you" is the assignee's wording of a pending approval; others see "Waiting for approval". */
export function approvalKey(task: Typed, me: string): string | null {
  if (typeOf(task) !== 'approval' || !task.approval_status) return null
  if (task.approval_status === 'pending') return task.assignee_sub === me ? 'tasklevel.approval.status.waitingForYou' : 'tasklevel.approval.status.pending'
  return `tasklevel.approval.status.${task.approval_status}`
}

/**
 * A date range: "Dec 1 → Dec 5" (list, panel), or compact "Dec 1 → 5" within one month (board card).
 * A plain date never moves with a time zone; the ISO date format is shown as it is.
 */
export function rangeLabel(start: string, due: string, locale: string, compact = false): string {
  if (compact && appearance.dateFormat !== 'iso' && start.slice(0, 7) === due.slice(0, 7)) {
    const day = new Intl.DateTimeFormat(locale, { day: 'numeric', timeZone: 'UTC' }).format(new Date(`${due}T00:00:00Z`))
    return `${shortDate(start, locale)} → ${day}`
  }
  return `${shortDate(start, locale)} → ${shortDate(due, locale)}`
}

/** The day a task is due where the person is. */
export function dueDayOf(task: { due_on: string | null; due_at: string | null }, timeZone?: string): string | null {
  return task.due_on ?? (task.due_at ? utcToZoned(task.due_at, timeZone).date : null)
}

/** The reminder presets of Figma 138:19620 ("In 1 hour", "Tomorrow 09:00", "Next Monday 09:00") as UTC instants. */
export function reminderPresets(now: Date, today: string, timeZone?: string): { key: 'hour' | 'tomorrow' | 'monday'; at: string }[] {
  const weekday = new Date(`${today}T00:00:00Z`).getUTCDay() // 0 = Sunday
  const toMonday = ((8 - weekday) % 7) || 7
  return [
    { key: 'hour', at: new Date(now.getTime() + 3_600_000).toISOString().replace(/\.\d{3}Z$/, 'Z') },
    { key: 'tomorrow', at: zonedToUtc(addDaysIso(today, 1), '09:00', timeZone) },
    { key: 'monday', at: zonedToUtc(addDaysIso(today, toMonday), '09:00', timeZone) },
  ]
}

/** "Tomorrow 09:00" / "Today 17:42" / "Dec 3 09:00" in the person's zone. */
export function reminderLabel(at: string, today: string, locale: string, t: (key: string, params?: Record<string, string>) => string, timeZone?: string): string {
  const { date } = utcToZoned(at, timeZone)
  const time = new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit', timeZone }).format(new Date(at))
  if (date === today) return t('tasklevel.reminder.todayAt', { time })
  if (date === addDaysIso(today, 1)) return t('tasklevel.reminder.tomorrowAt', { time })
  return t('tasklevel.reminder.dateAt', { date: shortDate(date, locale), time })
}
