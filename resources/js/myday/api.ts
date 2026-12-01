import { idempotencyKey, requestJson, type QueueOptions } from '@/http'
import type { TaskPayload } from '@/project/api'

/** My Day (spec 6) and quick add (UI/UX 5.2) calls. */
export interface DayItem extends TaskPayload {
  workspace: { id: string; slug: string; name: string }
  project: { id: string; name: string; color: string | null } | null
  due_date: string | null
  my_day: { date: string; carried: boolean; position: string } | null
  day?: string
}

export interface MyDayAnswer {
  today: string
  blocks: { overdue: DayItem[]; today: DayItem[]; done: DayItem[]; next: DayItem[]; later: DayItem[] }
  summary: { done: number; total: number }
  workspaces: { id: string; slug: string; name: string }[]
  /** M6.10: names of who asked for and who decided the approvals listed (sub → name). */
  people?: Record<string, string>
}

export interface QuickToken {
  type: 'due' | 'project' | 'assignee' | 'priority'
  start: number
  end: number
  text: string
  value: string
  /** M6.2 T4: the first day of a typed range; `value` is its due day. */
  range_start?: string
}

export const myDayApi = {
  day: (workspace: string) => requestJson<MyDayAnswer>('GET', `/api/v1/me/day?workspace=${encodeURIComponent(workspace)}`),
  plan: (slug: string, taskId: string, body: { date?: string; after_id?: string | null; before_id?: string | null } = {}, queue?: QueueOptions) =>
    requestJson<{ data: { date: string } }>('PUT', `/api/v1/w/${encodeURIComponent(slug)}/tasks/${taskId}/my-day`, body, {}, queue),
  /** The whole open Today list in my order, across workspaces (planning any that were only due today). */
  order: (taskIds: string[]) => requestJson('PUT', '/api/v1/me/day/order', { task_ids: taskIds }),
  unplan: (slug: string, taskId: string, queue?: QueueOptions) => requestJson<{ undo_token: string | null }>('DELETE', `/api/v1/w/${encodeURIComponent(slug)}/tasks/${taskId}/my-day`, undefined, {}, queue),
  parse: (slug: string, text: string, literal: string[]) =>
    requestJson<{ data: { title: string; tokens: QuickToken[] } }>('POST', `/api/v1/w/${encodeURIComponent(slug)}/quick-add/parse`, { text, literal }),
  quickAdd: (slug: string, text: string, literal: string[]) =>
    requestJson<{ data: TaskPayload }>('POST', `/api/v1/w/${encodeURIComponent(slug)}/quick-add`, { text, literal }, idempotencyKey()),
}
