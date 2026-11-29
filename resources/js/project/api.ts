import { idempotencyKey, requestJson, type QueueOptions } from '@/http'
import type { RichDoc } from '@/richtext/types'
import type { BoardTask, Member, Priority, ProjectRole, Section, ViewPreferences } from './types'

/** The /api/v1/w/{slug} calls of the list and board views. */
export interface TaskPayload {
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
  position: string
  subtasks?: { total: number; done: number }
  projects?: TaskPlacement[]
  parent_id?: string | null
  role?: string | null
  /** Allowlisted Tiptap JSON (rendered by RichTextView, never as HTML). */
  description?: RichDoc | null
  comments?: number
  files?: number
  following?: boolean
  /** An RRULE subset (spec 8.4); null = does not repeat. */
  recurrence?: string | null
  /** Waits on an unfinished task (spec 8.1). */
  blocked?: boolean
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

export function projectApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`

  return {
    async board(projectId: string): Promise<{ role: ProjectRole; sections: Section[]; tasks: BoardTask[] }> {
      const tasks: BoardTask[] = []
      let cursor: string | null = null
      let role: ProjectRole = 'viewer'
      let sections: Section[] = []
      do {
        const page: { role: ProjectRole; sections: Section[]; data: BoardTask[]; next_cursor: string | null } = await requestJson(
          'GET',
          `${base}/projects/${projectId}/tasks${cursor ? `?cursor=${encodeURIComponent(cursor)}` : ''}`,
        )
        role = page.role
        sections = page.sections
        tasks.push(...page.data)
        cursor = page.next_cursor
      } while (cursor)
      return { role, sections, tasks }
    },
    // `queue`: offline, the write waits on this device and is sent later (offline/queue.ts).
    updateTask: (id: string, version: number, changes: Record<string, unknown>, queue?: QueueOptions) =>
      requestJson<{ data: TaskPayload }>('PATCH', `${base}/tasks/${id}`, changes, { 'If-Match': `"${version}"` }, queue),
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
    savePreferences: (projectId: string, prefs: ViewPreferences) => requestJson<{ data: ViewPreferences }>('PUT', `${base}/projects/${projectId}/view-preferences`, prefs),
    members: () => requestJson<{ data: Member[] }>('GET', `${base}/members`),
  }
}

export type ProjectApi = ReturnType<typeof projectApi>
