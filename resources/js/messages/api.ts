import { idempotencyKey, requestJson } from '@/http'
import type { RichDoc } from '@/richtext/types'
import type { ProjectStatus } from '@/project/types'

/** M6.6 E1 (spec 23.6, Figma 144:23287): a project's Messages — posts, replies, reactions, pins. */
export interface Person {
  sub: string
  name: string
}

export interface Reaction {
  emoji: string
  count: number
  mine: boolean
}

export interface Reply {
  id: string
  author: Person
  body: RichDoc | null
  created_at: string
  edited: boolean
  version: number
  can: { edit: boolean; delete: boolean }
}

export interface PostItem {
  type: 'post'
  id: string
  author: Person
  body: RichDoc | null
  created_at: string
  edited: boolean
  pinned: boolean
  version: number
  reactions: Reaction[]
  replies: Reply[]
  can: { edit: boolean; delete: boolean; pin: boolean; react: boolean; reply: boolean }
}

/** A status update (M6.3 N6) in the feed: read-only here, the newest one pinned. */
export interface StatusItem {
  type: 'status'
  id: string
  status: ProjectStatus
  body: RichDoc | null
  author: Person
  created_at: string
  edited: boolean
  pinned: boolean
  reactions: Reaction[]
  replies: Reply[]
}

export type FeedItem = PostItem | StatusItem

export interface Feed {
  data: FeedItem[]
  meta: { can_post: boolean; can_pin: boolean; followers: number; next_cursor: string | null }
}

export function messagesApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    feed: (projectId: string, cursor?: string | null) =>
      requestJson<Feed>('GET', `${base}/projects/${projectId}/posts${cursor ? `?cursor=${encodeURIComponent(cursor)}` : ''}`),
    post: (projectId: string, body: RichDoc) => requestJson<{ data: PostItem }>('POST', `${base}/projects/${projectId}/posts`, { body }, idempotencyKey()),
    edit: (id: string, version: number, body: RichDoc) => requestJson<{ data: { id: string; version: number } }>('PATCH', `${base}/posts/${id}`, { body }, { 'If-Match': `"${version}"` }),
    remove: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/posts/${id}`),
    pin: (id: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `${base}/posts/${id}/pin`),
    react: (id: string, emoji: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `${base}/posts/${id}/reactions`, { emoji }),
    reply: (postId: string, body: RichDoc) => requestJson<{ data: { id: string } }>('POST', `${base}/posts/${postId}/replies`, { body }, idempotencyKey()),
    editReply: (id: string, version: number, body: RichDoc) => requestJson<{ data: { id: string; version: number } }>('PATCH', `${base}/replies/${id}`, { body }, { 'If-Match': `"${version}"` }),
    removeReply: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/replies/${id}`),
  }
}
export type MessagesApi = ReturnType<typeof messagesApi>
