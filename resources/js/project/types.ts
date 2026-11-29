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
  /** M6.2 T2, T3: task | milestone | approval, and an approval's decision. */
  type?: 'task' | 'milestone' | 'approval'
  approval_status?: 'pending' | 'approved' | 'changes_requested' | 'rejected' | null
  /** M6.2 T7: a clean image's thumbnail (short-lived URL), or null. */
  cover?: { file_id: string; name: string; url: string } | null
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
  default_view: string
  archived: boolean
  role: ProjectRole | null
  version: number
}

export interface ViewPreferences {
  /** `fields`: custom field id → the option, person or '1' (checked) a task must have. */
  filter?: { mine?: boolean; week?: boolean; overdue?: boolean; assignees?: string[]; labels?: string[]; fields?: Record<string, string>; status?: 'open' | 'done' | 'all' }
  /** `field:{id}` sorts by a custom field's value. */
  sort?: { field: 'position' | 'due' | 'priority' | 'title' | 'created' | `field:${string}`; dir: 'asc' | 'desc' }
  group?: 'section' | 'assignee' | 'priority' | 'due'
  collapsed?: string[]
  board_scroll?: number
  /** M6.2 T7: covers on board cards (default on). M6.3's card-appearance panel owns this key. */
  card?: { cover?: boolean }
}

export const canEdit = (role: ProjectRole | null | undefined): boolean => role === 'admin' || role === 'editor'
