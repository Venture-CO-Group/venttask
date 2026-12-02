import type { BoardTask, Section, ViewPreferences } from './types'
import { assigneesOf, isAssignee } from './assignees'

/** Pure view logic for the list and board: filter, sort, group (M1.2, UI/UX plan 5.3–5.4). */

const PRIORITY_RANK = { none: 0, low: 1, medium: 2, high: 3, urgent: 4 } as const

/**
 * The day a task is due, as YYYY-MM-DD: an all-day date as it is (it never moves); a timed one by
 * its day in the user's time zone (CLAUDE.md: stored UTC, shown in the user's zone).
 */
export function dueDate(task: BoardTask, timeZone?: string): string | null {
  if (task.due_on) return task.due_on
  if (!task.due_at) return null
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date(task.due_at))
  const get = (type: string) => parts.find((p) => p.type === type)?.value ?? ''
  return `${get('year')}-${get('month')}-${get('day')}`
}

export function dueState(task: BoardTask, today: string, timeZone?: string): 'overdue' | 'today' | 'later' | 'none' {
  const due = dueDate(task, timeZone)
  if (due === null) return 'none'
  if (task.completed) return 'later'
  if (due < today) return 'overdue'
  return due === today ? 'today' : 'later'
}

function addDays(iso: string, days: number): string {
  const d = new Date(`${iso}T00:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}

/** Monday- (1) or Sunday-based (0) week containing `today`. */
export function weekOf(today: string, weekStart: number): [string, string] {
  const day = new Date(`${today}T00:00:00Z`).getUTCDay()
  const back = (day - weekStart + 7) % 7
  const start = addDays(today, -back)
  return [start, addDays(start, 6)]
}

export function filterTasks(tasks: BoardTask[], filter: ViewPreferences['filter'] = {}, me: string, today: string, weekStart: number, timeZone?: string): BoardTask[] {
  const [from, to] = weekOf(today, weekStart)
  return tasks.filter((task) => {
    // M7.2a (Figma 182:28707): any assignee matches, not only the primary.
    if (filter.mine && !isAssignee(task, me)) return false
    if (filter.assignees?.length && !assigneesOf(task).some((sub) => filter.assignees!.includes(sub))) return false
    if (filter.status === 'open' && task.completed) return false
    if (filter.status === 'done' && !task.completed) return false
    if (filter.overdue && dueState(task, today, timeZone) !== 'overdue') return false
    if (filter.week) {
      const due = dueDate(task, timeZone)
      if (due === null || due < from || due > to) return false
    }
    return true
  })
}

export function sortTasks(tasks: BoardTask[], sort: ViewPreferences['sort'], locale: string, timeZone?: string): BoardTask[] {
  const byPosition = (a: BoardTask, b: BoardTask) => (a.position < b.position ? -1 : a.position > b.position ? 1 : a.id < b.id ? -1 : 1)
  if (!sort || sort.field === 'position') return [...tasks].sort(byPosition)

  const dir = sort.dir === 'desc' ? -1 : 1
  const collator = new Intl.Collator(locale, { sensitivity: 'base' })
  return [...tasks].sort((a, b) => {
    let result = 0
    if (sort.field === 'due') {
      // Same day: the timed one first, then by time; all-day dates have no time.
      const da = dueDate(a, timeZone) === null ? null : `${dueDate(a, timeZone)}${a.due_at ?? 'z'}`
      const db = dueDate(b, timeZone) === null ? null : `${dueDate(b, timeZone)}${b.due_at ?? 'z'}`
      // Tasks without a due date go last in both directions.
      if (da === null || db === null) return da === db ? byPosition(a, b) : da === null ? 1 : -1
      result = da < db ? -1 : da > db ? 1 : 0
    } else if (sort.field === 'priority') {
      result = PRIORITY_RANK[a.priority] - PRIORITY_RANK[b.priority]
    } else if (sort.field === 'title') {
      result = collator.compare(a.title, b.title)
    } else {
      result = (a.created_at ?? '') < (b.created_at ?? '') ? -1 : (a.created_at ?? '') > (b.created_at ?? '') ? 1 : 0
    }
    return result === 0 ? byPosition(a, b) : result * dir
  })
}

export interface TaskGroup {
  key: string
  section?: Section
  tasks: BoardTask[]
}

export function groupTasks(tasks: BoardTask[], sections: Section[], group: ViewPreferences['group'] = 'section', today: string, timeZone?: string): TaskGroup[] {
  if (group === 'section') {
    const groups: TaskGroup[] = sections.map((section) => ({ key: section.id, section, tasks: tasks.filter((t) => t.section_id === section.id) }))
    const known = new Set(sections.map((s) => s.id))
    const orphans = tasks.filter((t) => t.section_id === null || !known.has(t.section_id))
    if (orphans.length > 0) groups.push({ key: 'none', tasks: orphans })
    return groups
  }

  const keyOf = (task: BoardTask): string =>
    group === 'assignee' ? (task.assignee_sub ?? 'none')
    : group === 'priority' ? (task.priority === 'none' ? 'none' : task.priority)
    : dueState(task, today, timeZone)
  const order =
    group === 'priority' ? ['urgent', 'high', 'medium', 'low', 'none']
    : group === 'due' ? ['overdue', 'today', 'later', 'none']
    : null

  const map = new Map<string, BoardTask[]>()
  for (const task of tasks) {
    const key = keyOf(task)
    map.set(key, [...(map.get(key) ?? []), task])
  }
  const keys = [...map.keys()].sort((a, b) =>
    order ? order.indexOf(a) - order.indexOf(b) : a === 'none' ? 1 : b === 'none' ? -1 : a.localeCompare(b),
  )
  return keys.map((key) => ({ key, tasks: map.get(key) ?? [] }))
}

/** Where “New task” puts a task (M6.0 B5, Figma 131:13615): the section and the values of its group. */
export interface NewTaskTarget {
  section_id: string | null
  /** Above this task: the top of the group. */
  before_id?: string
  due_on?: string
  assignee_sub?: string
  priority?: string
}

/**
 * The first visible group, at its top — also in a project without sections (“No section”). Grouped by
 * assignee / priority / due, the task takes that group's value (so it lands in that group) and the
 * section of the group's first task; the calendar puts it on today.
 */
export function newTaskTarget(view: 'list' | 'board' | 'calendar', groups: TaskGroup[], group: ViewPreferences['group'], today: string): NewTaskTarget {
  const first = groups[0]
  const top = first?.tasks[0]
  const target: NewTaskTarget = { section_id: first?.section?.id ?? top?.section_id ?? null }
  if (top) target.before_id = top.id
  const by = view === 'board' ? 'section' : (group ?? 'section')
  if (first && first.key !== 'none' && by === 'assignee') target.assignee_sub = first.key
  if (first && first.key !== 'none' && by === 'priority') target.priority = first.key
  if (by === 'due' && first?.key === 'today') target.due_on = today
  if (view === 'calendar') target.due_on = today
  return target
}
