import { idempotencyKey, requestJson } from '@/http'
import type { CardAppearance, LaneBy, SortLevel, ViewPreferences } from './types'

/**
 * M7.3 (Figma 167:26610): saved views — the /v1 calls and the pure logic. A view holds the view
 * settings of a person's preferences (filter, sort, group, swimlanes, card fields); collapsed groups,
 * collapsed lanes and the board's scroll stay personal. The default view stays in view_preferences.
 */

export type SavedViewType = 'list' | 'board' | 'calendar' | 'table' | 'timeline'

export interface SavedViewConfig {
  filter?: ViewPreferences['filter']
  sort?: ViewPreferences['sort']
  group?: ViewPreferences['group']
  lanes?: { by: LaneBy; field?: string | null }
  card?: CardAppearance | null
  /** M7.4: the table's visible columns in order, their widths and its own sort levels (a table view only). */
  columns?: string[]
  widths?: Record<string, number>
  table_sort?: SortLevel[]
  /** M7.5: the Timeline's zoom and its own grouping. */
  zoom?: 'day' | 'week' | 'month'
  timeline_group?: 'section' | 'assignee'
}

export interface SavedView {
  id: string
  project_id: string
  name: string
  view_type: SavedViewType
  config: SavedViewConfig
  shared: boolean
  /** I wrote it. */
  mine: boolean
  can_edit: boolean
  position: string
  version: number
  created_at: string | null
  updated_at: string | null
}

export interface SavedViewMeta {
  can_save_personal: boolean
  can_save_shared: boolean
}

/** The preference keys a view carries; everything else stays the person's. */
export const VIEW_KEYS = ['filter', 'sort', 'table_sort', 'group', 'lanes', 'card', 'columns', 'widths', 'zoom', 'timeline_group'] as const

/** M7.4: what only a table view carries (another type would hold it unseen — the server refuses it). */
export const TABLE_KEYS = ['columns', 'widths', 'table_sort'] as const

/** M7.5: what only a timeline view carries (the server refuses it on any other type). */
export const TIMELINE_KEYS = ['zoom', 'timeline_group'] as const
type ViewKey = (typeof VIEW_KEYS)[number]

export const NAME_MAX = 60

export function savedViewsApi(slug: string) {
  const base = `/api/v1/w/${slug}`
  return {
    list: (projectId: string) => requestJson<{ data: SavedView[]; meta: SavedViewMeta }>('GET', `${base}/projects/${projectId}/saved-views`),
    get: (id: string) => requestJson<{ data: SavedView }>('GET', `${base}/saved-views/${id}`),
    create: (projectId: string, body: { name: string; view_type: SavedViewType; config: SavedViewConfig; shared: boolean }) =>
      requestJson<{ data: SavedView }>('POST', `${base}/projects/${projectId}/saved-views`, body, idempotencyKey()),
    update: (id: string, version: number, body: { name?: string; config?: SavedViewConfig; after_id?: string; before_id?: string }) =>
      requestJson<{ data: SavedView }>('PATCH', `${base}/saved-views/${id}`, body, { 'If-Match': `"${version}"` }),
    remove: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/saved-views/${id}`),
  }
}

/** A view's settings without the defaults (nothing set = the default), so equal meanings compare equal. */
export function normalizeConfig(source: SavedViewConfig): SavedViewConfig {
  const out: SavedViewConfig = {}
  const f = source.filter ?? {}
  const filter: NonNullable<SavedViewConfig['filter']> = {}
  if (f.mine) filter.mine = true
  if (f.week) filter.week = true
  if (f.overdue) filter.overdue = true
  if (f.assignees?.length) filter.assignees = [...f.assignees]
  if (f.labels?.length) filter.labels = [...f.labels]
  if (f.fields && Object.keys(f.fields).length > 0) filter.fields = { ...f.fields }
  if (f.status && f.status !== 'all') filter.status = f.status
  if (Object.keys(filter).length > 0) out.filter = filter
  if (source.sort && source.sort.field !== 'position') out.sort = { field: source.sort.field, dir: source.sort.dir }
  if (source.table_sort?.length) out.table_sort = source.table_sort.map((l) => ({ field: l.field, dir: l.dir }))
  if (source.group && source.group !== 'section') out.group = source.group
  if (source.lanes && source.lanes.by !== 'none') out.lanes = { by: source.lanes.by, ...(source.lanes.field ? { field: source.lanes.field } : {}) }
  if (source.card) out.card = { ...source.card }
  if (source.columns) out.columns = [...source.columns]
  if (source.widths && Object.keys(source.widths).length > 0) out.widths = { ...source.widths }
  if (source.zoom && source.zoom !== 'week') out.zoom = source.zoom
  if (source.timeline_group && source.timeline_group !== 'section') out.timeline_group = source.timeline_group
  return out
}

/**
 * The view settings of the current preferences, as a view of `type` saves them: the table's own
 * settings (columns, widths, then-by levels) only in a table view (M7.4), the timeline's (zoom,
 * grouping) only in a timeline view (M7.5).
 */
export function configOf(prefs: ViewPreferences, type?: SavedViewType | null): SavedViewConfig {
  const config = normalizeConfig(prefs)
  if (type !== 'timeline') for (const key of TIMELINE_KEYS) delete config[key]
  if (type !== 'table') for (const key of TABLE_KEYS) delete config[key]
  // A table view sorts by its own levels: the list's sort would ride along unseen.
  else delete config.sort
  return config
}

/** One text per meaning: keys sorted, the filter's lists sorted (their order means nothing). */
function canonical(config: SavedViewConfig): string {
  const c = normalizeConfig(config)
  if (c.filter?.assignees) c.filter.assignees = [...c.filter.assignees].sort()
  if (c.filter?.labels) c.filter.labels = [...c.filter.labels].sort()
  return stableJson(c)
}

/** Dev note 3: any difference from the saved config is "Modified". */
export function sameConfig(a: SavedViewConfig, b: SavedViewConfig): boolean {
  return canonical(a) === canonical(b)
}

function withoutViewKeys(prefs: ViewPreferences): ViewPreferences {
  const out: ViewPreferences = { ...prefs }
  for (const key of VIEW_KEYS) delete out[key as ViewKey]
  return out
}

/** The preferences with a view's settings in place of the person's (collapsed lanes start open). */
export function applyConfig(prefs: ViewPreferences, config: SavedViewConfig): ViewPreferences {
  const c = normalizeConfig(config)
  const out: ViewPreferences = withoutViewKeys(prefs)
  if (c.filter) out.filter = c.filter
  if (c.sort) out.sort = c.sort
  if (c.group) out.group = c.group
  if (c.lanes) out.lanes = { ...c.lanes, collapsed: [] }
  if (c.card) out.card = c.card
  if (c.table_sort) out.table_sort = c.table_sort
  if (c.columns) out.columns = c.columns
  if (c.widths) out.widths = c.widths
  if (c.zoom) out.zoom = c.zoom
  if (c.timeline_group) out.timeline_group = c.timeline_group
  return out
}

/** The person's own view settings, kept aside while a saved view is on. */
export function viewKeysOf(prefs: ViewPreferences): ViewPreferences {
  const out: ViewPreferences = {}
  for (const key of VIEW_KEYS) if (prefs[key] !== undefined) (out as Record<string, unknown>)[key] = prefs[key]
  return out
}

/**
 * What goes to view_preferences while a saved view is on: the personal keys as they are now, the view
 * keys as the default had them (a saved view never overwrites the default view).
 */
export function persistedPrefs(current: ViewPreferences, defaults: ViewPreferences): ViewPreferences {
  return { ...withoutViewKeys(current), ...viewKeysOf(defaults) }
}

export function filterCount(config: SavedViewConfig): number {
  const f = normalizeConfig(config).filter ?? {}
  // As the Filter button counts them: the custom-field filters together are one.
  return [f.mine, f.week, f.overdue, f.assignees, f.labels, f.fields, f.status].filter(Boolean).length
}

export function splitViews(views: SavedView[]): { personal: SavedView[]; shared: SavedView[] } {
  return { personal: views.filter((v) => !v.shared), shared: views.filter((v) => v.shared) }
}

const fold = (text: string, locale: string) => text.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase(locale)

/** The menu's search: any part of the name, case and accents ignored. */
export function searchViews(views: SavedView[], query: string, locale: string): SavedView[] {
  const q = fold(query.trim(), locale)
  return q === '' ? views : views.filter((v) => fold(v.name, locale).includes(q))
}

/** One step up (-1) or down (1) inside the view's own group (personal / shared); null at its edge. */
export function moveTarget(views: SavedView[], id: string, step: -1 | 1): { after_id: string } | { before_id: string } | null {
  const view = views.find((v) => v.id === id)
  if (!view) return null
  const group = views.filter((v) => v.shared === view.shared)
  const index = group.findIndex((v) => v.id === id)
  const neighbour = group[index + step]
  if (!neighbour) return null
  return step < 0 ? { before_id: neighbour.id } : { after_id: neighbour.id }
}

/** The list after a move (optimistic): the view next to its new neighbour. */
export function reorder(views: SavedView[], id: string, target: { after_id: string } | { before_id: string }): SavedView[] {
  const view = views.find((v) => v.id === id)
  if (!view) return views
  const rest = views.filter((v) => v.id !== id)
  const anchor = 'after_id' in target ? target.after_id : target.before_id
  const at = rest.findIndex((v) => v.id === anchor)
  if (at < 0) return views
  rest.splice('after_id' in target ? at + 1 : at, 0, view)
  return rest
}

/** Where a view type opens (?view= keeps it on reload and in a shared link). */
export function viewHref(slug: string, projectId: string, view: Pick<SavedView, 'id' | 'view_type'>): string {
  const path = view.view_type === 'list' ? '' : `/${view.view_type}`
  return `/w/${slug}/p/${projectId}${path}?view=${view.id}`
}

/** JSON with every object's keys sorted: the same settings give the same text whatever their key order. */
export function stableJson(value: unknown): string {
  const sortKeys = (v: unknown): unknown => {
    if (Array.isArray(v)) return v.map(sortKeys)
    if (v && typeof v === 'object') return Object.fromEntries(Object.keys(v).sort().map((k) => [k, sortKeys((v as Record<string, unknown>)[k])]))
    return v
  }
  return JSON.stringify(sortKeys(value))
}
