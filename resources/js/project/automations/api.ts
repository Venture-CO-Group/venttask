import { idempotencyKey, requestJson } from '@/http'

/** M7.8 (ADR-0022): a project's automation rules and their run log (/api/v1/w/{slug}/…). */
export type TriggerType = 'task.created' | 'task.moved_to_section' | 'task.completed' | 'field.changed' | 'due.approaching' | 'comment.added'
export type WatchedField = 'priority' | 'assignee' | 'due_date' | 'labels'
export type ConditionField = 'priority' | 'assignee' | 'label' | 'section' | 'due_date' | 'title'
export type ConditionOp = 'is' | 'is_not' | 'is_empty' | 'is_not_empty' | 'contains' | 'not_contains' | 'overdue'
export type ActionType = 'assign' | 'move_to_section' | 'set_field' | 'add_label' | 'set_due_relative' | 'complete' | 'add_comment' | 'notify' | 'create_subtask'
export type Priority = 'none' | 'low' | 'medium' | 'high' | 'urgent'
export type RuleStatus = 'active' | 'off' | 'paused'
export type PausedReason = 'rate' | 'access' | 'erased'
export type RunStatus = 'success' | 'skipped' | 'conflict' | 'failed' | 'stopped'

export interface Trigger {
  type: TriggerType
  section_id?: string
  field?: WatchedField
  days?: number
}

export interface Condition {
  field: ConditionField
  op: ConditionOp
  value?: string
}

export interface Action {
  type: ActionType
  sub?: string
  section_id?: string
  label_id?: string
  field?: string
  value?: string | number | boolean | null
  days?: number
  text?: string
  title?: string
  to?: string
}

export interface Rule {
  id: string
  project_id: string
  name: string
  enabled: boolean
  trigger: Trigger
  conditions: Condition[]
  actions: Action[]
  schema_version: number
  status: RuleStatus
  paused_reason: PausedReason | null
  paused_at: string | null
  created_by: { sub: string; name: string } | null
  runs_24h: number
  version: number
  updated_at: string
}

export interface Catalogue {
  sections: { id: string; name: string; is_done_column: boolean }[]
  labels: { id: string; name: string; color: string }[]
  people: { sub: string; name: string; assignable: boolean }[]
  fields: { id: string; name: string; type: string; options: unknown[] }[]
}

export interface AutomationsState {
  rules: Rule[]
  can_manage: boolean
  catalogue: Catalogue
  limits: { conditions: number; actions: number }
}

export interface Run {
  id: string
  rule: { id: string; name: string }
  task: { id: string; title: string } | null
  status: RunStatus
  error_code: string | null
  depth: number
  actions: ActionType[]
  created_at: string
}

export interface RunPage {
  items: Run[]
  counts: { failed: number; conflict: number }
  next_cursor: string | null
}

export type RunFilter = 'all' | 'failed' | 'conflict'

export interface RuleInput {
  name: string
  trigger: Trigger
  conditions: Condition[]
  actions: Action[]
  enabled?: boolean
}

export function automationsApi(slug: string, projectId: string) {
  const ws = `/api/v1/w/${encodeURIComponent(slug)}`
  const base = `${ws}/projects/${projectId}/automations`
  const ifMatch = (version: number) => ({ 'If-Match': `"${version}"` })

  return {
    list: async () => (await requestJson<{ data: AutomationsState }>('GET', base)).data,
    create: async (input: RuleInput) => (await requestJson<{ data: Rule }>('POST', base, input, idempotencyKey())).data,
    update: async (id: string, version: number, input: Partial<RuleInput>) => (await requestJson<{ data: Rule }>('PATCH', `${ws}/automations/${id}`, input, ifMatch(version))).data,
    setEnabled: async (id: string, version: number, enabled: boolean) => (await requestJson<{ data: Rule }>('PUT', `${ws}/automations/${id}/enabled`, { enabled }, ifMatch(version))).data,
    resume: async (id: string) => (await requestJson<{ data: Rule }>('POST', `${ws}/automations/${id}/resume`)).data,
    duplicate: async (id: string, name: string) => (await requestJson<{ data: Rule }>('POST', `${ws}/automations/${id}/duplicate`, { name }, idempotencyKey())).data,
    remove: async (id: string) => (await requestJson<{ data: { undo_token: string } }>('DELETE', `${ws}/automations/${id}`)).data,
    runs: async (filter: RunFilter, rule: string | null = null, cursor: string | null = null) => {
      const query = new URLSearchParams({ filter, ...(rule ? { rule } : {}), ...(cursor ? { cursor } : {}) })
      return (await requestJson<{ data: RunPage }>('GET', `${base}/runs?${query.toString()}`)).data
    },
  }
}
