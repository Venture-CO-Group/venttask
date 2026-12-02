import { displayValue, type CustomField, type ProjectExtras } from '@/fields/api'
import { assigneesOf } from '../assignees'
import { dueDate } from '../view'
import type { BoardTask, Section, SortField, SortLevel, ViewPreferences } from '../types'

/**
 * M7.4 Table view (Figma 167:26614, dev notes 1 and 4) — the pure part: which columns exist, which
 * are shown and in what order, their widths, and the multi-level sort. The layout is saved in
 * view_preferences (`columns`, `widths`, `sort` + `sort_then`) or in a table saved view.
 */

export const BUILTIN_COLUMNS = ['title', 'assignees', 'due', 'start', 'section', 'priority', 'labels', 'completed', 'estimate', 'logged'] as const
export type BuiltinColumn = (typeof BUILTIN_COLUMNS)[number]
export type ColumnKey = BuiltinColumn | `field:${string}`

/** Shown when nothing is saved (Figma: Start date hidden), with every custom field after them. */
const DEFAULT_VISIBLE: BuiltinColumn[] = ['title', 'assignees', 'due', 'section', 'priority', 'labels']

/** Width limits in px (the server's: 48–640; the UI keeps a header readable at 64). */
export const MIN_WIDTH = 64
export const MAX_WIDTH = 640
const DEFAULT_WIDTH: Record<BuiltinColumn, number> = {
  title: 300, assignees: 150, due: 120, start: 120, section: 140, priority: 110, labels: 170, completed: 104, estimate: 104, logged: 104,
}
const FIELD_WIDTH = 120

export const MAX_SORT_LEVELS = 3

export const isField = (key: string): key is `field:${string}` => key.startsWith('field:')
export const fieldIdOf = (key: string): string => key.slice(6)
const isBuiltin = (key: string): key is BuiltinColumn => (BUILTIN_COLUMNS as readonly string[]).includes(key)

/** The visible columns, in order: Title first, unknown keys and removed custom fields dropped. */
export function resolveColumns(saved: string[] | undefined, fields: CustomField[]): ColumnKey[] {
  const known = new Set(fields.map((f) => `field:${f.id}`))
  const source: string[] = saved ?? [...DEFAULT_VISIBLE, ...fields.map((f) => `field:${f.id}`)]
  const out = source.filter((key, i): key is ColumnKey => key !== 'title' && source.indexOf(key) === i && (isBuiltin(key) || known.has(key)))
  return ['title', ...out]
}

export function hideColumn(columns: ColumnKey[], key: ColumnKey): ColumnKey[] {
  return key === 'title' ? columns : columns.filter((c) => c !== key)
}

export function showColumn(columns: ColumnKey[], key: ColumnKey): ColumnKey[] {
  return columns.includes(key) ? columns : [...columns, key]
}

/** One step left (-1) or right (1) among the visible columns; Title stays pinned first. */
export function moveColumn(columns: ColumnKey[], key: ColumnKey, step: -1 | 1): ColumnKey[] {
  const from = columns.indexOf(key)
  const to = from + step
  if (key === 'title' || from < 0 || to < 1 || to >= columns.length) return columns
  const next = [...columns]
  next.splice(from, 1)
  next.splice(to, 0, key)
  return next
}

/** Places `key` just before `target` (drag and drop in the picker); Title stays first. */
export function placeColumn(columns: ColumnKey[], key: ColumnKey, target: ColumnKey): ColumnKey[] {
  if (key === 'title' || key === target || !columns.includes(key) || !columns.includes(target)) return columns
  const rest = columns.filter((c) => c !== key)
  rest.splice(Math.max(1, rest.indexOf(target)), 0, key)
  return rest
}

export function columnWidth(widths: Record<string, number> | undefined, key: string): number {
  const saved = widths?.[key]
  const base = isBuiltin(key) ? DEFAULT_WIDTH[key] : FIELD_WIDTH
  if (typeof saved !== 'number' || !Number.isFinite(saved)) return base
  return Math.min(MAX_WIDTH, Math.max(MIN_WIDTH, Math.round(saved)))
}

export interface PickerColumn {
  key: ColumnKey
  visible: boolean
}

/** The column picker's two groups: visible ones first in their order, then the hidden ones; searched by name. */
export function pickerGroups(columns: ColumnKey[], fields: CustomField[], query: string, nameOf: (key: ColumnKey) => string, locale: string): { builtin: PickerColumn[]; custom: PickerColumn[] } {
  const all: ColumnKey[] = [...BUILTIN_COLUMNS, ...fields.map((f): ColumnKey => `field:${f.id}`)]
  const ordered = [...columns.filter((c) => all.includes(c)), ...all.filter((c) => !columns.includes(c))]
  const q = query.trim().toLocaleLowerCase(locale)
  const rows = ordered
    .filter((key) => q === '' || nameOf(key).toLocaleLowerCase(locale).includes(q))
    .map((key) => ({ key, visible: columns.includes(key) }))
  return { builtin: rows.filter((r) => !isField(r.key)), custom: rows.filter((r) => isField(r.key)) }
}

const SORT_OF: Partial<Record<BuiltinColumn, SortField>> = {
  title: 'title', assignees: 'assignee', due: 'due', start: 'start', section: 'section', priority: 'priority', completed: 'completed', estimate: 'estimate', logged: 'logged',
}

/** What a column sorts by (labels and multi-select fields do not sort). */
export function sortKeyOf(key: ColumnKey, fields: CustomField[]): SortField | null {
  if (isField(key)) {
    const field = fields.find((f) => f.id === fieldIdOf(key))
    return field && field.type !== 'multi_select' ? key : null
  }
  return SORT_OF[key] ?? null
}

/** The view's grouping a column offers ("Group by …"). */
export function groupOf(key: ColumnKey): NonNullable<ViewPreferences['group']> | null {
  return key === 'section' ? 'section' : key === 'assignees' ? 'assignee' : key === 'priority' ? 'priority' : key === 'due' ? 'due' : null
}

/** Which part of the Filter panel a column's "Filter by …" opens (null: the column has no filter). */
export function filterKindOf(key: ColumnKey, fields: CustomField[]): 'assignees' | 'labels' | 'due' | 'status' | 'field' | null {
  if (key === 'assignees') return 'assignees'
  if (key === 'labels') return 'labels'
  if (key === 'due') return 'due'
  if (key === 'completed') return 'status'
  if (isField(key)) {
    const field = fields.find((f) => f.id === fieldIdOf(key))
    return field && ['select', 'multi_select', 'person', 'checkbox'].includes(field.type) ? 'field' : null
  }
  return null
}

/** `sort` + `sort_then` as one list (the manual order — `position` — is no level). */
export function levelsOf(prefs: Pick<ViewPreferences, 'sort' | 'sort_then'>): SortLevel[] {
  if (!prefs.sort || prefs.sort.field === 'position') return []
  return [prefs.sort, ...(prefs.sort_then ?? [])].slice(0, MAX_SORT_LEVELS)
}

export function splitLevels(levels: SortLevel[]): { sort: SortLevel | undefined; sort_then: SortLevel[] | undefined } {
  const [first, ...rest] = levels
  return { sort: first, sort_then: rest.length > 0 ? rest : undefined }
}

/** "Sort ascending / descending": the column becomes the only level. */
export function setSortLevel(_levels: SortLevel[], field: SortField, dir: SortLevel['dir']): SortLevel[] {
  return [{ field, dir }]
}

/** "Add to sort (then by…)": a new last level (three at most); a column already sorted keeps its place. */
export function addSortLevel(levels: SortLevel[], field: SortField, dir: SortLevel['dir']): SortLevel[] {
  const at = levels.findIndex((l) => l.field === field)
  if (at >= 0) return levels.map((l, i) => (i === at ? { field, dir } : l))
  return levels.length >= MAX_SORT_LEVELS ? levels : [...levels, { field, dir }]
}

export function removeSortLevel(levels: SortLevel[], field: SortField): SortLevel[] {
  return levels.filter((l) => l.field !== field)
}

export interface SortContext {
  locale: string
  sections: Section[]
  extras: ProjectExtras | null
  people: Record<string, string>
  timeZone?: string
}

const PRIORITY_RANK = { none: 0, low: 1, medium: 2, high: 3, urgent: 4 } as const

type Key = string | number | null

function keyOf(task: BoardTask, field: SortField, ctx: SortContext): Key {
  switch (field) {
    case 'title':
      return task.title
    case 'due': {
      const day = dueDate(task, ctx.timeZone)
      return day === null ? null : `${day}${task.due_at ?? 'z'}`
    }
    case 'start':
      return task.start_on
    case 'priority':
      return PRIORITY_RANK[task.priority]
    case 'section': {
      const at = ctx.sections.findIndex((s) => s.id === task.section_id)
      return at < 0 ? null : at
    }
    case 'assignee': {
      const first = assigneesOf(task)[0]
      return first ? (ctx.people[first] ?? first) : null
    }
    case 'completed':
      return task.completed ? 1 : 0
    case 'estimate':
      return task.estimate_minutes ?? null
    case 'logged':
      return task.logged_minutes ?? 0
    case 'created':
      return task.created_at
    case 'position':
      return null
    default: {
      const id = fieldIdOf(field)
      const custom = ctx.extras?.fields.find((f) => f.id === id)
      const raw = ctx.extras?.values[task.id]?.[id]
      if (!custom || raw === null || raw === undefined || raw === '' || (Array.isArray(raw) && raw.length === 0)) return null
      if (custom.type === 'number') return Number(raw)
      if (custom.type === 'checkbox') return raw ? 1 : 0
      if (custom.type === 'select') return custom.options.findIndex((o) => o.id === raw)
      if (custom.type === 'person') return ctx.people[String(raw)] ?? ''
      return String(raw)
    }
  }
}

/** Level after level; a task without a value comes last in either direction; ties keep the manual order. */
export function sortRows(tasks: BoardTask[], levels: SortLevel[], ctx: SortContext): BoardTask[] {
  const byPosition = (a: BoardTask, b: BoardTask) => (a.position < b.position ? -1 : a.position > b.position ? 1 : a.id < b.id ? -1 : 1)
  const active = levels.filter((l) => l.field !== 'position').slice(0, MAX_SORT_LEVELS)
  if (active.length === 0) return [...tasks].sort(byPosition)
  const collator = new Intl.Collator(ctx.locale, { sensitivity: 'base', numeric: true })
  const keys = new Map(tasks.map((t) => [t.id, active.map((l) => keyOf(t, l.field, ctx))]))
  return [...tasks].sort((a, b) => {
    const ka = keys.get(a.id)!
    const kb = keys.get(b.id)!
    for (let i = 0; i < active.length; i++) {
      const [x, y] = [ka[i] ?? null, kb[i] ?? null]
      if (x === y) continue
      if (x === null) return 1
      if (y === null) return -1
      const result = typeof x === 'number' && typeof y === 'number' ? x - y : collator.compare(String(x), String(y))
      if (result !== 0) return active[i]!.dir === 'desc' ? -result : result
    }
    return byPosition(a, b)
  })
}

/** A custom field cell's text (numbers and dates in the reader's language); '' when empty. */
export function cellText(task: BoardTask, key: ColumnKey, ctx: Pick<SortContext, 'locale' | 'extras' | 'people'>): string {
  if (!isField(key)) return ''
  const field = ctx.extras?.fields.find((f) => f.id === fieldIdOf(key))
  if (!field) return ''
  return displayValue(field, ctx.extras?.values[task.id]?.[field.id], ctx.locale, ctx.people)
}
