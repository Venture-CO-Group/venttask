import { idempotencyKey, requestJson } from '@/http'

/** M6.4 T5: time on a task (spec 23.4) and the stopwatch; U7: the Pomodoro's state. */
export interface TimeEntry {
  id: string
  task_id: string
  sub: string
  name: string
  mine: boolean
  source: 'timer' | 'manual' | 'import' | 'pomodoro'
  spent_on: string
  started_at: string | null
  ended_at: string | null
  minutes: number | null
  running: boolean
  note: string | null
  /** M6.10: mine, or anyone's for a workspace owner / admin (dev note 1 of 155:26242). */
  can_edit?: boolean
  /** Deleting stays the author's. */
  can_delete?: boolean
}

/** M6.10 (Figma 155:26137): where my own timer runs — told only to me, only where I am still a member. */
export interface MyTimer {
  workspace: { name: string; slug: string } | null
  task_id: string | null
  started_at: string
}

export type ExportScope = 'task' | 'project' | 'workspace'

export interface TaskTimeSummary {
  task_id: string
  estimate_minutes: number | null
  /** The task and its subtasks, everyone's finished entries. */
  total_minutes: number
  task_minutes: number
  subtasks_minutes: number
  my_minutes: number
  can_log: boolean
  /** I am the project admin: the list has everyone's entries (else only mine). */
  sees_all: boolean
  /** M6.10: a workspace owner / admin — the CSV's "Workspace" scope. */
  workspace_admin?: boolean
  running: TimeEntry | null
  entries: TimeEntry[]
}

/** The topbar's view of my timer: the task only when it runs in this workspace. */
export interface RunningTimer {
  id: string | null
  task_id: string | null
  title: string | null
  started_at: string
  elsewhere: boolean
}

export interface EntryInput {
  minutes?: number | null
  started_at?: string | null
  ended_at?: string | null
  spent_on?: string | null
  note?: string | null
  source?: 'manual' | 'pomodoro'
}

export type FocusPhase = 'focus' | 'short' | 'long'
export interface FocusState {
  phase: FocusPhase
  round: number
  running: boolean
  left_seconds: number
  at: string
  task_id: string | null
  /** M6.10: up to 3 tasks picked for this session. */
  pinned?: string[]
}

const ws = (slug: string) => `/api/v1/w/${encodeURIComponent(slug)}`

export const timeApi = {
  summary: (slug: string, taskId: string) => requestJson<{ data: TaskTimeSummary }>('GET', `${ws(slug)}/tasks/${taskId}/time`),
  start: (slug: string, taskId: string) => requestJson<{ data: TimeEntry }>('POST', `${ws(slug)}/tasks/${taskId}/timer`, {}, idempotencyKey()),
  /** Stops my timer wherever it runs (says nothing of where). */
  stop: () => requestJson<{ data: { stopped: boolean } }>('POST', '/api/v1/me/timer/stop'),
  running: (slug: string) => requestJson<{ data: RunningTimer | null }>('GET', `${ws(slug)}/timer`),
  log: (slug: string, taskId: string, body: EntryInput) => requestJson<{ data: TimeEntry }>('POST', `${ws(slug)}/tasks/${taskId}/time-entries`, body, idempotencyKey()),
  update: (slug: string, taskId: string, entryId: string, body: EntryInput) => requestJson<{ data: TimeEntry }>('PATCH', `${ws(slug)}/tasks/${taskId}/time-entries/${entryId}`, body),
  remove: (slug: string, taskId: string, entryId: string) => requestJson<{ undo_token: string }>('DELETE', `${ws(slug)}/tasks/${taskId}/time-entries/${entryId}`),
  /** M6.10: "Stop it & start here" — stops my timer in my other workspace and starts it here (an Undo when one stopped). */
  takeOver: (slug: string, taskId: string) =>
    requestJson<{ data: TimeEntry; stopped: { minutes: number; workspace: string } | null; undo_token: string | null }>('POST', `${ws(slug)}/tasks/${taskId}/timer/take-over`, {}, idempotencyKey()),
  mine: () => requestJson<{ data: MyTimer | null }>('GET', '/api/v1/me/timer'),
  /** The CSV (Figma 155:26037): a scope and a day range — a plain download link (Content-Disposition: attachment). */
  exportUrl: (slug: string, q: { scope: ExportScope; task?: string | null; project?: string | null; from?: string | null; to?: string | null }) => {
    const params = new URLSearchParams({ scope: q.scope })
    if (q.scope === 'task' && q.task) params.set('task', q.task)
    if (q.scope === 'project' && q.project) params.set('project', q.project)
    if (q.from) params.set('from', q.from)
    if (q.to) params.set('to', q.to)
    return `${ws(slug)}/time-entries/export?${params.toString()}`
  },
}

export const focusApi = {
  get: () => requestJson<{ data: FocusState | null; now: string }>('GET', '/api/v1/me/focus'),
  save: (state: { phase: FocusPhase | null; round?: number; running?: boolean; left_seconds?: number; task_id?: string | null; pinned?: string[] }) =>
    requestJson<{ data: FocusState | null; now: string }>('PUT', '/api/v1/me/focus', state),
}
