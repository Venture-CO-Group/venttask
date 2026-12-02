/** The /api/v1 shapes the list and board views use (docs/api/openapi.yaml). */
export type Priority = 'none' | 'low' | 'medium' | 'high' | 'urgent'
export type ProjectRole = 'admin' | 'editor' | 'commenter' | 'viewer'

export interface Section {
  id: string
  name: string
  position: string
  is_done_column: boolean
  wip_limit: number | null
}

export interface BoardTask {
  id: string
  title: string
  assignee_sub: string | null
  /** M7.2a (ADR-0027): every assignee in order; [0] === assignee_sub (an older answer may omit it). */
  assignees?: string[]
  priority: Priority
  start_on: string | null
  due_on: string | null
  due_at: string | null
  completed: boolean
  completed_at: string | null
  version: number
  created_at: string | null
  section_id: string | null
  position: string
  subtasks: { total: number; done: number }
  comments?: number
  files?: number
  recurrence?: string | null
  blocked?: boolean
  /** M7.5: its blockers placed in this project (the Timeline's arrows); never a task the board does not show. */
  blocked_by?: string[]
  /** M6.2 T2, T3: task | milestone | approval, and an approval's decision. */
  type?: 'task' | 'milestone' | 'approval'
  approval_status?: 'pending' | 'approved' | 'changes_requested' | 'rejected' | null
  /** M6.2 T7: a clean image's thumbnail (short-lived URL), or null. */
  cover?: { file_id: string; name: string; url: string } | null
  /** M6.4 T5: the estimate in minutes (null = none). */
  estimate_minutes?: number | null
  /** M7.4: the minutes logged on the task and its subtasks (only the table's read carries it). */
  logged_minutes?: number
}

export interface Member {
  sub: string
  name: string
  role: string
  /** M6.1: out of office today — until when, who covers (the pickers warn, never block). */
  away?: { until: string; message: string | null; delegate: { sub: string; name: string } | null } | null
}

export interface ProjectSummary {
  id: string
  name: string
  description?: string | null
  member_default_role?: 'editor' | 'commenter' | 'viewer'
  color: string | null
  icon: string | null
  visibility: 'workspace' | 'private'
  /** Closing review (security #3): a copy of a private project stays private. */
  stays_private?: boolean
  default_view: string
  archived: boolean
  role: ProjectRole | null
  version: number
  /** M6.3 N6: the latest status update's status (null: none yet), and the weekly reminder. */
  status?: ProjectStatus | null
  status_reminders?: boolean
  /** M6.3 N2: the project admin's card appearance (null: the built-in default). */
  card_defaults?: CardAppearance | null
}

/** M6.3 N6 (Figma 140:21393). */
export type ProjectStatus = 'on_track' | 'at_risk' | 'off_track' | 'on_hold' | 'complete'
export const PROJECT_STATUSES: ProjectStatus[] = ['on_track', 'at_risk', 'off_track', 'on_hold', 'complete']

/** M6.3 N2 (Figma 139:19947): what board cards show; `fields`: at most four custom field ids. */
export interface CardAppearance {
  cover?: boolean
  assignee?: boolean
  due?: boolean
  priority?: boolean
  labels?: boolean
  subtasks?: boolean
  files?: boolean
  fields?: string[]
}
export const CARD_SWITCHES = ['cover', 'assignee', 'due', 'priority', 'labels', 'subtasks', 'files'] as const
export type CardSwitch = (typeof CARD_SWITCHES)[number]

/** M6.3 N1 (Figma 140:20912): board swimlanes; `field`: a single-select custom field's id. */
export type LaneBy = 'none' | 'assignee' | 'priority' | 'label' | 'field'
export interface LanePreference {
  by: LaneBy
  field?: string | null
  collapsed?: string[]
}

export type SortField = 'position' | 'due' | 'start' | 'priority' | 'title' | 'created' | 'section' | 'assignee' | 'completed' | 'estimate' | 'logged' | `field:${string}`
export interface SortLevel {
  field: SortField
  dir: 'asc' | 'desc'
}

export interface ViewPreferences {
  /** `fields`: custom field id → the option, person or '1' (checked) a task must have. */
  filter?: { mine?: boolean; week?: boolean; overdue?: boolean; assignees?: string[]; labels?: string[]; fields?: Record<string, string>; status?: 'open' | 'done' | 'all' }
  /** `field:{id}` sorts by a custom field's value. */
  sort?: { field: 'position' | 'due' | 'priority' | 'title' | 'created' | `field:${string}`; dir: 'asc' | 'desc' }
  /** M7.4 (dev note 4): the Table's own sort levels (three at most) — the list's `sort` stays the list's. */
  table_sort?: SortLevel[]
  /** M7.4 (dev note 1): the table's visible columns in order (Title first) and their widths in px. */
  columns?: string[]
  widths?: Record<string, number>
  group?: 'section' | 'assignee' | 'priority' | 'due'
  collapsed?: string[]
  board_scroll?: number
  /** M6.3 N2: my card appearance over the project's default (M6.2 T7 stored `cover` here first); null: back to the default. */
  card?: CardAppearance | null
  /** M6.3 N1: board swimlanes. */
  lanes?: LanePreference
  /** M7.5 (Figma 167:26618 dev note 4): the Timeline's zoom. */
  zoom?: 'day' | 'week' | 'month'
  /** M7.5: the Timeline's own grouping (the list's `group` stays the list's). */
  timeline_group?: 'section' | 'assignee'
}

export const canEdit = (role: ProjectRole | null | undefined): boolean => role === 'admin' || role === 'editor'
