import { idempotencyKey, requestJson, type QueueOptions } from '@/http'
import type { RichDoc } from '@/richtext/types'
import type { BoardTask, Member, Priority, ProjectRole, Section, ViewPreferences } from './types'
import type { Decision, Reminder } from '@/tasklevel/kinds'

/** The /api/v1/w/{slug} calls of the list and board views. */
export interface TaskPayload {
  id: string
  title: string
  assignee_sub: string | null
  /** M7.2a (ADR-0027): every assignee in order; [0] === assignee_sub, [] when unassigned. */
  assignees?: string[]
  priority: Priority
  start_on: string | null
  due_on: string | null
  due_at: string | null
  completed: boolean
  completed_at: string | null
  version: number
  created_at: string | null
  position: string
  subtasks?: { total: number; done: number }
  projects?: TaskPlacement[]
  parent_id?: string | null
  role?: string | null
  /** Allowlisted Tiptap JSON (rendered by RichTextView, never as HTML). */
  description?: RichDoc | null
  /** M7.10 (ADR-0024): the description's own version — sent back in If-Match-Description. */
  description_version?: number
  comments?: number
  files?: number
  following?: boolean
  /** An RRULE subset (spec 8.4); null = does not repeat. */
  recurrence?: string | null
  /** Waits on an unfinished task (spec 8.1). */
  blocked?: boolean
  /** M6.2 (spec 23.2). */
  type?: 'task' | 'milestone' | 'approval'
  approval_status?: 'pending' | 'approved' | 'changes_requested' | 'rejected' | null
  /** M6.10: who decided the approval, when and why (null while waiting). */
  approval_decided_by?: string | null
  approval_decided_at?: string | null
  approval_comment?: string | null
  follow_up_of?: string | null
  /** The task this one follows up; both null when the viewer may not see it ("restricted task"). */
  follow_up?: { id: string | null; title: string | null } | null
  /** My own pending reminders on it. */
  reminders?: Reminder[]
  cover_file_id?: string | null
  /** M6.4 T5: the estimate in minutes (null = none). */
  estimate_minutes?: number | null
  cover?: { file_id: string; name: string; url: string } | null
  created_by?: string
  /** M6.6 E3: the public-form response this task came from (name / e-mail null after the retention period). */
  submission?: { form: string; form_id: string | null; project_id: string; deleted: boolean; reference: string; name: string | null; email: string | null; erased: boolean; created_at: string } | null
}

export interface TaskPlacement {
  project_id: string
  project_name?: string
  project_color?: string | null
  section_id: string | null
  section_name?: string | null
  position: string
}

export interface UndoAnswer {
  undo_token: string
}

function query(cursor: string | null, view?: 'table'): string {
  const params = new URLSearchParams()
  if (view) params.set('view', view)
  if (cursor) params.set('cursor', cursor)
  const text = params.toString()
  return text ? `?${text}` : ''
}

export function projectApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`

  return {
    /** M7.4: `view = 'table'` adds each row's logged minutes. */
    async board(projectId: string, view?: 'table'): Promise<{ role: ProjectRole; sections: Section[]; tasks: BoardTask[] }> {
      const tasks: BoardTask[] = []
      let cursor: string | null = null
      let role: ProjectRole = 'viewer'
      let sections: Section[] = []
      do {
        const page: { role: ProjectRole; sections: Section[]; data: BoardTask[]; next_cursor: string | null } = await requestJson(
          'GET',
          `${base}/projects/${projectId}/tasks${query(cursor, view)}`,
        )
        role = page.role
        sections = page.sections
        tasks.push(...page.data)
        cursor = page.next_cursor
      } while (cursor)
      return { role, sections, tasks }
    },
    // `queue`: offline, the write waits on this device and is sent later (offline/queue.ts).
    // A description change also names the description's own version (If-Match-Description, ADR-0024).
    updateTask: (id: string, version: number, changes: Record<string, unknown>, queue?: QueueOptions, descriptionVersion?: number) =>
      requestJson<{ data: TaskPayload }>(
        'PATCH',
        `${base}/tasks/${id}`,
        changes,
        // Without a known description version the header stays out (it is optional): never a false 409.
        { 'If-Match': `"${version}"`, ...('description' in changes && descriptionVersion !== undefined ? { 'If-Match-Description': `"${descriptionVersion}"` } : {}) },
        queue,
      ),
    /** M7.2a: the whole ordered list (0–20 subs); If-Match required, 409 carries the current task. */
    setAssignees: (id: string, version: number, assignees: string[], queue?: QueueOptions) =>
      requestJson<{ data: TaskPayload }>('PUT', `${base}/tasks/${id}/assignees`, { assignees }, { 'If-Match': `"${version}"` }, queue),
    moveTask: (id: string, body: { project_id: string; section_id: string | null; after_id?: string | null; before_id?: string | null }, queue?: QueueOptions) =>
      requestJson<{ data: TaskPayload }>('POST', `${base}/tasks/${id}/move`, body, idempotencyKey(), queue),
    createTask: (body: Record<string, unknown>, queue?: QueueOptions) => requestJson<{ data: TaskPayload }>('POST', `${base}/tasks`, body, idempotencyKey(), queue),
    deleteTask: (id: string) => requestJson<UndoAnswer>('DELETE', `${base}/tasks/${id}`),
    getTask: (id: string) => requestJson<{ data: TaskPayload }>('GET', `${base}/tasks/${id}`),
    /** M6.1 U2: I opened this task (⌘K and My Day "recently opened"). */
    opened: (id: string) => requestJson<null>('PUT', `${base}/recent/tasks/${id}`),
    subtasks: (id: string) => requestJson<{ data: TaskPayload[]; next_cursor: string | null }>('GET', `${base}/tasks/${id}/subtasks`),
    addToProject: (id: string, projectId: string, sectionId: string | null) =>
      requestJson<{ data: TaskPayload }>('POST', `${base}/tasks/${id}/projects`, { project_id: projectId, section_id: sectionId }, idempotencyKey()),
    removeFromProject: (id: string, projectId: string) => requestJson<{ data: TaskPayload } & UndoAnswer>('DELETE', `${base}/tasks/${id}/projects/${projectId}`),
    bulk: (action: string, taskIds: string[], value?: Record<string, unknown>) =>
      requestJson<{ data: { count: number } } & UndoAnswer>('POST', `${base}/tasks/bulk`, { action, task_ids: taskIds, ...(value ? { value } : {}) }, idempotencyKey()),
    createSection: (projectId: string, body: Record<string, unknown>) =>
      requestJson<{ data: Section }>('POST', `${base}/projects/${projectId}/sections`, body, idempotencyKey()),
    updateSection: (id: string, body: Record<string, unknown>) => requestJson<{ data: Section }>('PATCH', `${base}/sections/${id}`, body),
    deleteSection: (id: string) => requestJson<UndoAnswer>('DELETE', `${base}/sections/${id}`),
    preferences: (projectId: string) => requestJson<{ data: ViewPreferences }>('GET', `${base}/projects/${projectId}/view-preferences`),
    savePreferences: (projectId: string, prefs: ViewPreferences, keepalive = false) =>
      requestJson<{ data: ViewPreferences }>('PUT', `${base}/projects/${projectId}/view-preferences`, prefs, {}, undefined, keepalive ? { keepalive: true } : undefined),
    members: () => requestJson<{ data: Member[] }>('GET', `${base}/members`),
    /** M7.2a: the subs that may be assigned in this project (a private one: its members); editors and up. */
    assignable: (projectId: string) => requestJson<{ data: string[] }>('GET', `${base}/projects/${projectId}/assignable`),
    // M6.2 part A (spec 23.2): the actions part B's context menu also calls.
    convertTask: (id: string, version: number, to: 'task' | 'milestone' | 'approval' | 'subtask', parentId?: string) =>
      requestJson<{ data: TaskPayload } & UndoAnswer>('POST', `${base}/tasks/${id}/convert`, { to, ...(parentId ? { parent_id: parentId } : {}) }, { 'If-Match': `"${version}"` }),
    decideApproval: (id: string, version: number, decision: Decision, comment?: string) =>
      requestJson<{ data: TaskPayload } & UndoAnswer>('POST', `${base}/tasks/${id}/approval`, { decision, ...(comment ? { comment } : {}) }, { 'If-Match': `"${version}"` }),
    /** M6.10 (Figma 153:25790): the requester asks for the decision again after changes or a rejection. */
    askApprovalAgain: (id: string, version: number) => requestJson<{ data: TaskPayload }>('POST', `${base}/tasks/${id}/approval/ask-again`, {}, { 'If-Match': `"${version}"` }),
    duplicateTask: (id: string, title: string, include: Record<string, boolean>) =>
      requestJson<{ data: TaskPayload } & UndoAnswer>('POST', `${base}/tasks/${id}/duplicate`, { title, include }, idempotencyKey()),
    followUp: (id: string, body: Record<string, unknown>, originalVersion?: number) =>
      requestJson<{ data: TaskPayload }>('POST', `${base}/tasks/${id}/follow-up`, body, { ...idempotencyKey(), ...(originalVersion ? { 'If-Match': `"${originalVersion}"` } : {}) }),
    reminders: (id: string) => requestJson<{ data: Reminder[] }>('GET', `${base}/tasks/${id}/reminders`),
    addReminder: (id: string, remindAt: string) => requestJson<{ data: Reminder }>('POST', `${base}/tasks/${id}/reminders`, { remind_at: remindAt }, idempotencyKey()),
    updateReminder: (id: string, reminderId: string, body: { state?: Reminder['state']; remind_at?: string }) =>
      requestJson<{ data: Reminder }>('PATCH', `${base}/tasks/${id}/reminders/${reminderId}`, body),
    deleteReminder: (id: string, reminderId: string) => requestJson<UndoAnswer>('DELETE', `${base}/tasks/${id}/reminders/${reminderId}`),
  }
}

export type ProjectApi = ReturnType<typeof projectApi>
