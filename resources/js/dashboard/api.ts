import { requestJson } from '@/http'

/** M6.3 N9 (spec 23.3, Figma 141:21924): one project's or the workspace's Dashboard. */
export interface DashboardPersonCount {
  sub: string | null
  name: string | null
  count: number
}

export interface DashboardData {
  scope: 'project' | 'workspace'
  project_id: string | null
  today: string
  kpi: {
    open: number
    open_change: number
    done_this_week: number
    done_change: number
    overdue: number
    overdue_high: number
    total: number
    done: number
    estimate_minutes: number | null
    /** null until time can be logged (M6.4, T5). */
    logged_minutes: number | null
  }
  /** Sections of the project (id null = no section), or the workspace's projects. */
  groups: { id: string | null; name: string | null; open: number; done: number }[]
  open_by_assignee: { rows: DashboardPersonCount[]; others: number }
  overdue_by_assignee: { rows: DashboardPersonCount[]; others: number }
  /** null until time can be logged (M6.4, T5). */
  time_by_assignee: { sub: string | null; name: string | null; estimate_minutes: number; logged_minutes: number }[] | null
  /** M6.10 (Figma 154:26144): per task, over-runs first, at most eight; null until time can be logged. */
  time_by_task?: { id: string; title: string; estimate_minutes: number | null; logged_minutes: number }[] | null
  burnup: { day: string; scope: number; done: number }[]
  milestones: { id: string; title: string; due_on: string | null; due_at: string | null; state: 'done' | 'overdue' | 'at_risk' | 'upcoming' }[]
}

export function dashboardApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    load: (project: string | null) => requestJson<{ data: DashboardData }>('GET', `${base}/dashboard${project ? `?project=${encodeURIComponent(project)}` : ''}`),
  }
}
