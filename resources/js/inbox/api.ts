import { requestJson } from '@/http'
import type { ApprovalTask } from '@/tasklevel/inlineApproval'

/** M2.3: my Inbox across my workspaces, and my notification settings (spec 10). */
export type InboxFilter = 'all' | 'mentions' | 'assigned' | 'comments' | 'due' | 'archived'
export type InboxMark = 'read' | 'unread' | 'done' | 'undone' | 'later'

export interface InboxItem {
  id: string
  kind: string
  workspace: { id: string; slug: string; name: string } | null
  /** M6.10 (Figma 153:25744): an approval asked of me carries what deciding inline needs. */
  task: (ApprovalTask & { type?: 'task' | 'milestone' | 'approval'; note?: string | null }) | null
  actor: { sub: string; name: string } | null
  /** a line not about a task opens this page (an import's report, the export list) */
  link?: string | null
  /** M6.3 N6: a status line's project (only while I may see it) and status. */
  project?: { id: string; name: string } | null
  status?: string | null
  excerpt: string | null
  /** M6.6 E4: a comment on a proofing pin — the image's name and the pin's number. */
  pin?: { file: string; number: number } | null
  due_on: string | null
  due_at: string | null
  read: boolean
  archived: boolean
  created_at: string
}

export interface InboxPage {
  items: InboxItem[]
  unread: number
  next_cursor: string | null
  workspaces: { id: string; slug: string; name: string }[]
}

export interface Channels {
  app: boolean
  email: boolean
  digest: boolean
  /** M6.7 E5: browser push on the person's devices. */
  push: boolean
}
export type Channel = 'app' | 'email' | 'push'

export interface NotificationSettings {
  events: Record<string, Channels>
  /** M6.7 I4: the summary e-mail — off (enabled false), daily or weekly; `days` is legacy (work days decide). */
  digest: { enabled: boolean; time: string; days: number[]; frequency: 'daily' | 'weekly' }
  quiet: { enabled: boolean; from: string; to: string }
  /** M6.7 E5: ISO days (1 = Monday); outside them e-mail and push wait. */
  workdays: number[]
  /** M6.2 T8: automatic reminders on tasks assigned to me, at 09:00 my time. */
  reminders?: { day_before: boolean; on_due: boolean }
}

/** Figma 136:16693 dev note 2: the Inbox cannot be switched off for these. */
export const INBOX_ALWAYS: readonly string[] = ['mentioned', 'assigned']

export const EVENT_GROUPS = ['assigned', 'mentioned', 'commented', 'followed', 'due', 'invited', 'files', 'import', 'approvals', 'reminders', 'status', 'messages'] as const

export const inboxApi = {
  page: (workspace: string, filter: InboxFilter, cursor?: string | null) =>
    requestJson<InboxPage>('GET', `/api/v1/me/inbox?workspace=${encodeURIComponent(workspace)}&filter=${filter}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`),
  count: () => requestJson<{ unread: number }>('GET', '/api/v1/me/inbox/count'),
  mark: (id: string, mark: InboxMark) => requestJson('POST', `/api/v1/me/inbox/${id}/${mark}`),
  readAll: (workspace: string) => requestJson('POST', '/api/v1/me/inbox/read-all', { workspace }),
  settings: () => requestJson<{ data: NotificationSettings }>('GET', '/api/v1/me/notification-settings'),
  saveSettings: (settings: Partial<Omit<NotificationSettings, 'reminders' | 'events'>> & { events?: Record<string, Partial<Channels>>; reminders?: Partial<NonNullable<NotificationSettings['reminders']>> }) => requestJson<{ data: NotificationSettings }>('PUT', '/api/v1/me/notification-settings', settings),
  muted: (slug: string, projectId: string) => requestJson<{ data: { muted: boolean } }>('GET', `/api/v1/w/${encodeURIComponent(slug)}/projects/${projectId}/mute`),
  mute: (slug: string, projectId: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `/api/v1/w/${encodeURIComponent(slug)}/projects/${projectId}/mute`),
  follow: (slug: string, taskId: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `/api/v1/w/${encodeURIComponent(slug)}/tasks/${taskId}/follow`),
}
