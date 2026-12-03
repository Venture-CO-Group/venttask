import { idempotencyKey, requestJson } from '@/http'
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
  /** M7.2a (Figma 182:28746): an assignment's other assignees — one by name, how many more. */
  with?: { name: string; others: number } | null
  /** a line not about a task opens this page (an import's report, the export list) */
  link?: string | null
  /** M6.3 N6: a status line's project (only while I may see it) and status. */
  project?: { id: string; name: string } | null
  status?: string | null
  excerpt: string | null
  /** H65 (3): an infected file's name (a task's or a project post's). */
  file?: string | null
  /** M6.6 E4: a comment on a proofing pin — the image's name and the pin's number. */
  pin?: { file: string; number: number } | null
  /** M6.13 (H57 4): the doc page a mention was written in. */
  doc?: string | null
  /** M7.7: the webhook endpoint (host and path) a switched-off line is about. */
  endpoint?: string | null
  /** M7.8: the automation rule a line is about (its name when written). */
  rule?: string | null
  /** M7.8: why a rule paused (rate | access | erased). */
  reason?: string | null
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
/** M6.10 (Figma 160:26332): the matrix's channels — the Inbox (always on), the browser, the summary e-mail. */
export type Channel = 'app' | 'email' | 'push' | 'digest'

export interface NotificationSettings {
  events: Record<string, Channels>
  /** M6.7 I4: the summary e-mail — off (enabled false), daily or weekly; `days` is legacy (work days decide). */
  digest: { enabled: boolean; time: string; days: number[]; frequency: 'daily' | 'weekly'; weekday?: number | null }
  quiet: { enabled: boolean; from: string; to: string }
  /** M6.7 E5: ISO days (1 = Monday); outside them e-mail and push wait. */
  workdays: number[]
  /** M6.2 T8: automatic reminders on tasks assigned to me, at 09:00 my time. */
  reminders?: { day_before: boolean; on_due: boolean }
  /** M6.10 extra 6 (Figma 160:26609). */
  more?: { follow_own_projects: boolean; own_actions: boolean }
}

export const EVENT_GROUPS = ['assigned', 'mentioned', 'commented', 'followed', 'due', 'invited', 'files', 'import', 'approvals', 'reminders', 'status', 'messages'] as const

/** M6.10 (Figma 160:26332): the matrix's two groups, in order (the code's twelve events). */
export const EVENT_SECTIONS = {
  tasks: ['assigned', 'mentioned', 'commented', 'followed', 'due', 'reminders'],
  projects: ['approvals', 'status', 'messages', 'invited', 'files', 'import'],
} as const

export const inboxApi = {
  page: (workspace: string, filter: InboxFilter, cursor?: string | null) =>
    requestJson<InboxPage>('GET', `/api/v1/me/inbox?workspace=${encodeURIComponent(workspace)}&filter=${filter}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`),
  count: () => requestJson<{ unread: number }>('GET', '/api/v1/me/inbox/count'),
  mark: (id: string, mark: InboxMark) => requestJson('POST', `/api/v1/me/inbox/${id}/${mark}`),
  readAll: (workspace: string) => requestJson('POST', '/api/v1/me/inbox/read-all', { workspace }),
  settings: () => requestJson<{ data: NotificationSettings }>('GET', '/api/v1/me/notification-settings'),
  saveSettings: (settings: Partial<Omit<NotificationSettings, 'reminders' | 'events' | 'more'>> & { events?: Record<string, Partial<Channels>>; reminders?: Partial<NonNullable<NotificationSettings['reminders']>>; more?: Partial<NonNullable<NotificationSettings['more']>> }) => requestJson<{ data: NotificationSettings }>('PUT', '/api/v1/me/notification-settings', settings),
  /** M6.10 extra 6: "Send test notification" — a preview of my summary e-mail to my own address. */
  testDigest: () => requestJson<{ data: { sent: boolean } }>('POST', '/api/v1/me/notification-settings/test-digest', {}, idempotencyKey()),
  /** M6.10 extra 6: the projects of this workspace I muted. */
  mutes: (slug: string) => requestJson<{ data: string[] }>('GET', `/api/v1/w/${encodeURIComponent(slug)}/me/notification-mutes`),
  muted: (slug: string, projectId: string) => requestJson<{ data: { muted: boolean } }>('GET', `/api/v1/w/${encodeURIComponent(slug)}/projects/${projectId}/mute`),
  mute: (slug: string, projectId: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `/api/v1/w/${encodeURIComponent(slug)}/projects/${projectId}/mute`),
  follow: (slug: string, taskId: string, on: boolean) => requestJson(on ? 'PUT' : 'DELETE', `/api/v1/w/${encodeURIComponent(slug)}/tasks/${taskId}/follow`),
}
