import type { CustomField, FieldValue, Label, ProjectExtras } from '@/fields/api'
import { groupTasks, type TaskGroup } from './view'
import { CARD_SWITCHES, type BoardTask, type CardAppearance, type CardSwitch, type LaneBy, type Member, type Priority, type Section } from './types'

/**
 * M6.3 N1 (spec 23.3, Figma 140:20912 + dev notes): board swimlanes — the same columns (sections)
 * once per value of the chosen field: assignee, priority, label or a single-select custom field.
 * "No value" is always the last lane. A task with several labels sits in the lane of its first one
 * (in the workspace's label order); a drag across lanes swaps that label for the target lane's.
 */
export interface Lane {
  key: string
  columns: TaskGroup[]
  /** All its tasks (filtered, sorted) and the open ones among them. */
  count: number
  open: number
  /** Assignee lanes: an open count in some column that reaches the column's WIP limit (dev note 2). */
  atLimit: boolean
}

export const NO_LANE = 'none'
const PRIORITY_LANES: Priority[] = ['urgent', 'high', 'medium', 'low']

type Extras = Pick<ProjectExtras, 'labels' | 'values'> | null

/** The single-select fields a board can be laned by. */
export const laneFields = (fields: CustomField[] | undefined): CustomField[] => (fields ?? []).filter((f) => f.type === 'select')

export function laneKeyOf(task: BoardTask, by: LaneBy, extras: Extras, labelOrder: string[], fieldId?: string | null): string {
  if (by === 'assignee') return task.assignee_sub ?? NO_LANE
  if (by === 'priority') return task.priority === 'none' ? NO_LANE : task.priority
  if (by === 'label') {
    const mine = extras?.labels[task.id] ?? []
    return labelOrder.find((id) => mine.includes(id)) ?? NO_LANE
  }
  if (by === 'field' && fieldId) {
    const value = extras?.values[task.id]?.[fieldId]
    return typeof value === 'string' && value !== '' ? value : NO_LANE
  }
  return NO_LANE
}

/** The lanes in their order: people by name, priorities high to low, labels and options as listed. */
export function buildLanes(
  tasks: BoardTask[],
  sections: Section[],
  by: LaneBy,
  context: { extras: Extras; labels: Label[]; field?: CustomField; members: Member[]; locale: string },
): Lane[] {
  if (by === 'none') return []
  const labelOrder = context.labels.map((l) => l.id)
  const buckets = new Map<string, BoardTask[]>()
  for (const task of tasks) {
    const key = laneKeyOf(task, by, context.extras, labelOrder, context.field?.id)
    buckets.set(key, [...(buckets.get(key) ?? []), task])
  }
  let order: string[]
  if (by === 'priority') order = [...PRIORITY_LANES]
  else if (by === 'field') order = (context.field?.options ?? []).map((o) => o.id)
  else if (by === 'label') order = labelOrder.filter((id) => buckets.has(id))
  else {
    const name = (sub: string) => context.members.find((m) => m.sub === sub)?.name ?? sub
    const collator = new Intl.Collator(context.locale, { sensitivity: 'base' })
    order = [...buckets.keys()].filter((k) => k !== NO_LANE).sort((a, b) => collator.compare(name(a), name(b)))
  }
  // A value that is no longer listed (a deleted option) still shows its tasks, before "no value".
  for (const key of buckets.keys()) if (key !== NO_LANE && !order.includes(key)) order.push(key)
  order.push(NO_LANE)

  return order.map((key) => {
    const laneTasks = buckets.get(key) ?? []
    const columns = groupTasks(laneTasks, sections, 'section', '')
    const atLimit = by === 'assignee' && key !== NO_LANE && columns.some((c) => {
      const limit = c.section?.wip_limit
      return limit !== null && limit !== undefined && c.tasks.filter((x) => !x.completed).length >= limit
    })
    return { key, columns, count: laneTasks.length, open: laneTasks.filter((x) => !x.completed).length, atLimit }
  })
}

/** What a move from one lane to another writes (rule 7: each with the task's version). */
export type LaneWrite =
  | { kind: 'task'; changes: { assignee_sub: string | null } | { priority: Priority } }
  | { kind: 'labels'; ids: string[] }
  | { kind: 'field'; fieldId: string; value: FieldValue }

export function laneWrite(by: LaneBy, task: BoardTask, from: string, to: string, extras: Extras, fieldId?: string | null): LaneWrite | null {
  if (from === to || by === 'none') return null
  const value = to === NO_LANE ? null : to
  if (by === 'assignee') return { kind: 'task', changes: { assignee_sub: value } }
  if (by === 'priority') return { kind: 'task', changes: { priority: (value ?? 'none') as Priority } }
  if (by === 'label') {
    const current = (extras?.labels[task.id] ?? []).filter((id) => id !== from)
    return { kind: 'labels', ids: value && !current.includes(value) ? [...current, value] : current }
  }
  if (by === 'field' && fieldId) return { kind: 'field', fieldId, value }
  return null
}

// ---- N2 card appearance (Figma 139:19947) --------------------------------------------------------

export type ResolvedCard = Record<CardSwitch, boolean> & { fields: string[] }

/**
 * Mine over the project admin's default over the built-in one (everything on; the fields marked
 * "show on cards", at most four). Only fields that still exist count.
 */
export function resolveCard(mine: CardAppearance | null | undefined, project: CardAppearance | null | undefined, fields: CustomField[]): ResolvedCard {
  const out = Object.fromEntries(CARD_SWITCHES.map((k) => [k, mine?.[k] ?? project?.[k] ?? true])) as Record<CardSwitch, boolean>
  const known = new Set(fields.map((f) => f.id))
  const chosen = mine?.fields ?? project?.fields ?? fields.filter((f) => f.show_on_cards).map((f) => f.id)
  return { ...out, fields: chosen.filter((id) => known.has(id)).slice(0, 4) }
}

/** The card switches as they are stored (a full set: what I see is what is kept). */
export const cardOf = (card: ResolvedCard): CardAppearance => ({ ...card, fields: [...card.fields] })

/** Is my card appearance the same as the project's default? */
export function sameCard(a: ResolvedCard, b: ResolvedCard): boolean {
  return CARD_SWITCHES.every((k) => a[k] === b[k]) && a.fields.join() === b.fields.join()
}
