import type { ContextMenuItem } from '@/composables/useContextMenu'
import { addDaysIso } from './dates'
import { reminderPresets } from '@/tasklevel/kinds'
import type { Member, Priority, Section } from './types'

/**
 * The task context menu (M6.2 B9 end, Figma 129:12777 + dev notes): one item list for a task row or
 * card in the list, board, calendar, My Day and a search hit. What does not apply is hidden, never
 * disabled (dev note 2): the items come from what the place can do (`TaskMenuPlace`) and what the
 * viewer may do. With several rows selected, the menu acts on all of them (the bulk bar's actions).
 */
export interface MenuTask {
  id: string
  title: string
  completed: boolean
  type?: 'task' | 'milestone' | 'approval'
  parent_id?: string | null
  section_id?: string | null
  assignee_sub?: string | null
  priority?: Priority
}

/** What the place offers — a missing one hides its items. */
export interface TaskMenuPlace {
  /** May edit tasks here (the role's "edit"). */
  canEdit: boolean
  /** May tick this one (editors, or a commenter on a task assigned to them). */
  canComplete?: (task: MenuTask) => boolean
  members?: Member[]
  /** This project's sections ("Move to section"). */
  sections?: Section[]
  /** Projects the task may be added to ("Add to project"). */
  projects?: { id: string; name: string }[]
  today: string
  timeZone?: string
  /** M6.3 N1 (dev note 2): the board's swimlanes — "Move to lane" beside "Move to section". */
  lanes?: { items: { key: string; label: string }[]; of: (task: MenuTask) => string }
  /** M6.4 T5: the task my timer runs on (its item says "Stop timer" there). */
  timerTask?: string | null
  /** The selected rows: a menu on one of several acts on all (bulk). */
  selection?: string[]
  /** Which actions the place wires up; a missing one hides its item. */
  can: Partial<Record<TaskMenuAction, boolean>>
}

export type TaskMenuAction = 'open' | 'newTab' | 'copyLink' | 'complete' | 'timer' | 'subtask' | 'duplicate' | 'template' | 'followUp' | 'convert' | 'section' | 'lane' | 'project' | 'assign' | 'due' | 'priority' | 'remind' | 'delete'

type T = (key: string, params?: Record<string, unknown>) => string

const PRIORITIES: Priority[] = ['urgent', 'high', 'medium', 'low', 'none']

/** Is this menu acting on the whole selection? */
export const isBulk = (task: MenuTask, place: Pick<TaskMenuPlace, 'selection'>): boolean => (place.selection?.length ?? 0) > 1 && (place.selection ?? []).includes(task.id)

export function taskMenuItems(task: MenuTask, place: TaskMenuPlace, t: T): ContextMenuItem[] {
  const can = (action: TaskMenuAction) => place.can[action] === true
  const edit = place.canEdit
  if (isBulk(task, place)) return bulkItems(place, t)

  const items: ContextMenuItem[] = []
  if (can('open')) items.push({ key: 'open', label: t('project.contextMenu.open'), icon: 'eye', shortcut: '↵' })
  if (can('newTab')) items.push({ key: 'newTab', label: t('taskMenu.openNewTab'), icon: 'external', shortcut: '⌘↵' })
  if (can('copyLink')) items.push({ key: 'copyLink', label: t('project.panel.copyLink'), icon: 'link' })

  const tick = place.canComplete ? place.canComplete(task) : edit
  // An approval is decided, never ticked (Figma 138:18615 dev note 1): no "Mark complete" for it.
  const work: ContextMenuItem[] = []
  if (can('complete') && tick && task.type !== 'approval') work.push({ key: 'complete', label: t(task.completed ? 'project.contextMenu.markIncomplete' : 'project.contextMenu.markComplete'), icon: 'check' })
  // M6.4 T5 (dev note 2): start my timer on it — or stop it where it runs (the place allows it: commenter and up).
  if (can('timer')) work.push({ key: 'timer', label: t(place.timerTask === task.id ? 'time.timer.stopMenu' : 'time.timer.startMenu'), icon: 'timer', shortcut: 'T' })
  if (can('subtask') && edit) work.push({ key: 'subtask', label: t('taskMenu.addSubtask'), icon: 'branch' })
  if (work.length) items.push({ ...work[0]!, divider: items.length > 0 }, ...work.slice(1))

  const copy: ContextMenuItem[] = []
  if (can('duplicate') && edit) copy.push({ key: 'duplicate', label: t('tasklevel.duplicate.menu'), icon: 'copy', shortcut: '⌘D' })
  if (can('followUp') && edit) copy.push({ key: 'followUp', label: t('taskMenu.followUp'), icon: 'repeat' })
  // M6.5 T6: anyone who sees it saves it as their own task template (the place hides it from guests).
  if (can('template')) copy.push({ key: 'template', label: t('templates.taskMenu.saveAsTemplate'), icon: 'clipboard' })
  if (can('convert') && edit) {
    const kind = task.type ?? 'task'
    copy.push({
      key: 'convert',
      label: t('taskMenu.convert'),
      icon: 'layers',
      heading: t('taskMenu.convertHeading'),
      children: [
        ...(['task', 'milestone', 'approval'] as const).map((to) => ({ key: `convert:${to}`, label: t(`taskMenu.type.${to}`), checked: to === kind && !task.parent_id })),
        { key: 'convert:subtask', label: t('taskMenu.subtaskOf'), checked: !!task.parent_id },
      ],
    })
  }
  if (copy.length) items.push({ ...copy[0]!, divider: items.length > 0 }, ...copy.slice(1))

  const place_: ContextMenuItem[] = []
  const sections = (place.sections ?? [])
  if (can('section') && edit && sections.length > 0 && !task.parent_id) {
    place_.push({ key: 'section', label: t('taskMenu.moveToSection'), icon: 'columns', heading: t('taskMenu.moveToSection'), children: sections.map((s) => ({ key: `section:${s.id}`, label: s.name, checked: s.id === task.section_id })) })
  }
  if (can('lane') && edit && place.lanes && place.lanes.items.length > 0 && !task.parent_id) {
    const lanes = place.lanes
    place_.push({ key: 'lane', label: t('taskMenu.moveToLane'), icon: 'layers', heading: t('taskMenu.moveToLane'), children: lanes.items.map((l) => ({ key: `lane:${l.key}`, label: l.label, checked: l.key === lanes.of(task) })) })
  }
  if (can('project') && edit && (place.projects ?? []).length > 0 && !task.parent_id) {
    place_.push({ key: 'project', label: t('taskMenu.addToProject'), icon: 'layout', heading: t('taskMenu.addToProject'), children: (place.projects ?? []).map((p) => ({ key: `project:${p.id}`, label: p.name })) })
  }
  if (can('assign') && edit && place.members) place_.push(assignItem(place.members, task.assignee_sub ?? null, t))
  if (can('due') && edit) place_.push(dueItem(t))
  if (can('priority') && edit) place_.push(priorityItem(task.priority ?? 'none', t))
  // Reminders are mine: anyone who sees the task keeps their own (no edit right needed).
  if (can('remind')) {
    place_.push({
      key: 'remind',
      label: t('taskMenu.remind'),
      icon: 'bell',
      heading: t('tasklevel.reminder.title'),
      children: reminderPresets(new Date(), place.today, place.timeZone).map((p) => ({ key: `remind:${p.at}`, label: t(`tasklevel.reminder.preset.${p.key}`) })),
    })
  }
  if (place_.length) items.push({ ...place_[0]!, divider: items.length > 0 }, ...place_.slice(1))

  if (can('delete') && edit) items.push({ key: 'delete', label: t('project.bulk.delete'), icon: 'trash', danger: true, divider: items.length > 0, shortcut: '⌫' })
  return items
}

function bulkItems(place: TaskMenuPlace, t: T): ContextMenuItem[] {
  if (!place.canEdit) return []
  const can = (action: TaskMenuAction) => place.can[action] === true
  const count = place.selection?.length ?? 0
  const items: ContextMenuItem[] = []
  if (can('complete')) items.push({ key: 'complete:all', label: t('taskMenu.bulk.complete', { count }), icon: 'check' })
  if (can('section') && (place.sections ?? []).length > 0) {
    items.push({ key: 'section', label: t('taskMenu.moveToSection'), icon: 'columns', heading: t('taskMenu.moveToSection'), children: (place.sections ?? []).map((s) => ({ key: `section:${s.id}`, label: s.name })) })
  }
  if (can('assign') && place.members) items.push(assignItem(place.members, undefined, t))
  if (can('due')) items.push(dueItem(t))
  if (can('priority')) items.push(priorityItem(undefined, t))
  if (can('delete')) items.push({ key: 'delete', label: t('taskMenu.bulk.delete', { count }), icon: 'trash', danger: true, divider: items.length > 0 })
  return items
}

function assignItem(members: Member[], current: string | null | undefined, t: T): ContextMenuItem {
  return {
    key: 'assign',
    label: t('taskMenu.assign'),
    icon: 'user',
    heading: t('taskMenu.assign'),
    children: [
      { key: 'assign:', label: t('project.assignee.none'), checked: current === undefined ? undefined : current === null },
      ...members.map((m) => ({ key: `assign:${m.sub}`, label: m.name, checked: current === undefined ? undefined : current === m.sub })),
    ],
  }
}

function dueItem(t: T): ContextMenuItem {
  return {
    key: 'due',
    label: t('taskMenu.due'),
    icon: 'calendar',
    heading: t('taskMenu.due'),
    children: (['today', 'tomorrow', 'nextWeek', 'none'] as const).map((k) => ({ key: `due:${k}`, label: t(`taskMenu.dueOption.${k}`) })),
  }
}

function priorityItem(current: Priority | undefined, t: T): ContextMenuItem {
  return {
    key: 'priority',
    label: t('taskMenu.priority'),
    icon: 'flag',
    heading: t('taskMenu.priority'),
    children: PRIORITIES.map((p) => ({ key: `priority:${p}`, label: t(`project.priority.${p}`), checked: current === undefined ? undefined : current === p })),
  }
}

/** "Today", "Tomorrow", "Next week" (the coming Monday) or none — a plain all-day date. */
export function dueFor(choice: string, today: string): string | null {
  if (choice === 'today') return today
  if (choice === 'tomorrow') return addDaysIso(today, 1)
  if (choice === 'nextWeek') {
    const weekday = new Date(`${today}T00:00:00Z`).getUTCDay()
    return addDaysIso(today, ((8 - weekday) % 7) || 7)
  }
  return null
}

/** What a chosen item means — the place carries it out. */
export type TaskMenuChoice =
  | { kind: 'open' | 'newTab' | 'copyLink' | 'subtask' | 'duplicate' | 'followUp' | 'delete' | 'timer' | 'template' }
  | { kind: 'complete'; completed: boolean }
  | { kind: 'convert'; to: 'task' | 'milestone' | 'approval' | 'subtask' }
  | { kind: 'section'; sectionId: string }
  | { kind: 'lane'; lane: string }
  | { kind: 'project'; projectId: string }
  | { kind: 'update'; changes: Record<string, unknown>; bulk: 'assign' | 'due' | 'priority' }
  | { kind: 'remind'; at: string }
  | { kind: 'bulk'; action: 'complete' | 'delete' }

export function readChoice(key: string, task: MenuTask, today: string): TaskMenuChoice | null {
  const [head, ...rest] = key.split(':')
  const value = rest.join(':')
  switch (head) {
    case 'open':
    case 'newTab':
    case 'copyLink':
    case 'subtask':
    case 'duplicate':
    case 'followUp':
    case 'delete':
    case 'timer':
    case 'template':
      return { kind: head }
    case 'complete':
      return value === 'all' ? { kind: 'bulk', action: 'complete' } : { kind: 'complete', completed: !task.completed }
    case 'convert':
      return ['task', 'milestone', 'approval', 'subtask'].includes(value) ? { kind: 'convert', to: value as 'task' } : null
    case 'section':
      return value ? { kind: 'section', sectionId: value } : null
    case 'lane':
      return value ? { kind: 'lane', lane: value } : null
    case 'project':
      return value ? { kind: 'project', projectId: value } : null
    case 'assign':
      return { kind: 'update', changes: { assignee_sub: value || null }, bulk: 'assign' }
    case 'due':
      return { kind: 'update', changes: { due_on: dueFor(value, today) }, bulk: 'due' }
    case 'priority':
      return PRIORITIES.includes(value as Priority) ? { kind: 'update', changes: { priority: value }, bulk: 'priority' } : null
    case 'remind':
      return value ? { kind: 'remind', at: value } : null
    default:
      return null
  }
}

/**
 * The section menu (dev note 4): the ··· items of a column / group, on the same ContextMenu, by
 * right-click or the ··· button. What cannot apply (left of the first column, nothing to complete)
 * is hidden.
 */
export function sectionMenuItems(section: Section, order: string[], openTasks: number, t: T): ContextMenuItem[] {
  const at = order.indexOf(section.id)
  return [
    { key: 'rename', label: t('project.columnMenu.rename'), icon: 'edit' },
    { key: 'done', label: section.is_done_column ? t('project.columnMenu.unmarkDone') : t('project.columnMenu.markDone'), icon: 'check' },
    { key: 'wip', label: t('project.columnMenu.wip'), icon: 'gauge' },
    ...(at > 0 ? [{ key: 'left', label: t('project.columnMenu.moveLeft'), icon: 'arrow-down-left' as const, divider: true }] : []),
    ...(at >= 0 && at < order.length - 1 ? [{ key: 'right', label: t('project.columnMenu.moveRight'), icon: 'arrow-up-right' as const, divider: at === 0 }] : []),
    ...(openTasks > 0 ? [{ key: 'completeAll', label: t('project.columnMenu.completeAll'), icon: 'check' as const }] : []),
    { key: 'delete', label: t('project.columnMenu.delete'), icon: 'trash', danger: true, divider: true },
  ]
}
