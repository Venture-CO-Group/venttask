import { requestJson } from '@/http'

/** M6.3 N8 (spec 23.3, Figma 141:21436): the Workload — people × weeks. */
export interface WorkloadCell {
  minutes: number
  count: number
  /** Tasks in the cell without an estimate (they count as 0 h in hours mode). */
  unestimated: number
  capacity_minutes: number
  away: 'partial' | 'full' | null
  tasks: string[]
}

export interface WorkloadPerson {
  sub: string
  name: string
  guest: boolean
  hours_per_week: number
  /** ISO weekdays 1–7 (Monday = 1); Monday–Friday unless the person set others (M6.10). */
  working_days: number[]
  /** M6.13 (H54 (3)): tasks per week before the count-mode overload signal; null — no signal. */
  task_limit: number | null
  cells: WorkloadCell[]
}

export interface WorkloadTask {
  id: string
  title: string
  assignee_sub: string
  /** M7.2a: every assignee — the task counts in full for each of them (ADR-0027, H74 (2)). */
  assignees?: string[]
  project_id: string | null
  start_on: string | null
  due_on: string | null
  due_at: string | null
  estimate_minutes: number | null
  version: number
  can_edit: boolean
}

export interface WorkloadData {
  from: string
  weeks: { start: string; end: string }[]
  default_mode: 'hours' | 'count'
  default_hours: number
  capacity_edit: 'all' | 'self' | 'none'
  people: WorkloadPerson[]
  tasks: WorkloadTask[]
  project_role: string | null
}

export function workloadApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    load: (query: { project?: string | null; from?: string | null; weeks?: number }) => {
      const params = new URLSearchParams()
      if (query.project) params.set('project', query.project)
      if (query.from) params.set('from', query.from)
      if (query.weeks) params.set('weeks', String(query.weeks))
      return requestJson<{ data: WorkloadData }>('GET', `${base}/workload?${params.toString()}`)
    },
    /** taskLimit: a number sets it, null clears it, undefined leaves it as it is (M6.13). */
    setCapacity: (sub: string, hours: number, days?: number[], taskLimit?: number | null) =>
      requestJson<{ data: { sub: string; hours_per_week: number; working_days: number[]; task_limit: number | null } }>('PUT', `${base}/capacity/${encodeURIComponent(sub)}`, {
        hours_per_week: hours,
        ...(days ? { working_days: days } : {}),
        ...(taskLimit !== undefined ? { task_limit: taskLimit } : {}),
      }),
    /** Reschedule / hand over: the task PATCH, with the version the Workload read (If-Match, rule 7). */
    updateTask: (id: string, version: number, changes: Record<string, unknown>) =>
      requestJson<{ data: { id: string; version: number } & Record<string, unknown> }>('PATCH', `${base}/tasks/${id}`, changes, { 'If-Match': `"${version}"` }),
  }
}
