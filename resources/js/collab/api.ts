import { idempotencyKey, requestJson } from '@/http'
import type { RichDoc } from '@/richtext/types'

/** M2.1: comments and the task timeline (spec 8.2). */
export interface Person {
  sub: string
  name: string
}

export interface CommentItem {
  type: 'comment'
  id: string
  author: Person
  /** spec 11.3: brought in by an import; `external` = its author is not a member here */
  imported?: { from: string; external: boolean } | null
  /** M7.12 (ADR-0025): inserted from Claude's summary, in the person's name. */
  ai_assisted?: boolean
  body: RichDoc | null
  deleted: boolean
  edited: boolean
  pinned: boolean
  version: number
  created_at: string
  reactions: { emoji: string; count: number; mine: boolean }[]
  can: { edit: boolean; delete: boolean; pin: boolean; react: boolean }
}

export interface ActivityItem {
  type: 'activity'
  id: string
  actor: Person
  kind: string
  before: Record<string, unknown> | null
  after: Record<string, unknown> | null
  description: boolean
  people: Record<string, string>
  created_at: string
  /** M6.2 T9 "Mentioned in …": the linking task — sent only to viewers who may see it. */
  /** M6.10: the kind of the source (Figma 153:25934 "(doc)"); a task today. */
  source?: { id: string; title: string; kind?: 'task' | 'doc' | 'message' }
  /** M6.9: an AI plan's line — it created the task (else it changed it). */
  created?: boolean
  /** M7.8 (ADR-0022): the automation rule that wrote this on behalf of its creator. */
  automation?: { name: string }
}

export type TimelineItem = CommentItem | ActivityItem

export interface Timeline {
  pinned: CommentItem[]
  items: TimelineItem[]
  next_cursor: string | null
  comment_count: number
}

export const EMOJI = ['👍', '❤️', '🎉', '😄', '👀', '✅', '🙏', '🚀'] as const

export function collabApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    timeline: (taskId: string, filter: 'all' | 'comments', cursor?: string | null) =>
      requestJson<Timeline>('GET', `${base}/tasks/${taskId}/timeline?filter=${filter}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`),
    post: (taskId: string, body: RichDoc) => requestJson<{ data: { id: string } }>('POST', `${base}/tasks/${taskId}/comments`, { body }, idempotencyKey()),
    edit: (id: string, version: number, body: RichDoc) => requestJson<{ data: { id: string; version: number } }>('PATCH', `${base}/comments/${id}`, { body }, { 'If-Match': `"${version}"` }),
    remove: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/comments/${id}`),
    pin: (id: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `${base}/comments/${id}/pin`),
    react: (id: string, emoji: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `${base}/comments/${id}/reactions`, { emoji }),
  }
}
export type CollabApi = ReturnType<typeof collabApi>
