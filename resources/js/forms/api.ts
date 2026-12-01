import { idempotencyKey, requestJson } from '@/http'

/** M6.6 E3 (spec 23.6, Figma 145:23561): a project's public forms, for who may manage them. */
export type QuestionTarget = 'name' | 'email' | 'title' | 'description' | 'due' | 'field' | 'text'

/** M6.10 (Figma 159:26299): how a "text" question is asked; mapped questions take their field's shape (null). */
export type TextKind = 'short' | 'long' | 'single' | 'multi'

export interface FormQuestion {
  key: string
  label: string
  help: string
  required: boolean
  target: QuestionTarget
  field_id: string | null
  kind?: TextKind | null
  /** A choice question's own options (text questions only). */
  options?: { id: string; name: string }[]
}

export interface ProjectForm {
  id: string
  project_id: string
  name: string
  intro: string
  questions: FormQuestion[]
  section_id: string | null
  assignee_sub: string | null
  allow_files: boolean
  notify_followers: boolean
  send_receipt: boolean
  enabled: boolean
  /** null when the stored link cannot be shown (regenerate to get a new one) */
  url: string | null
  responses: number
  version: number
  receipts_available: boolean
}

export interface FormField {
  id: string
  name: string
  type: string
  options: { id: string; name: string }[]
}

export interface FormsMeta {
  sections: { id: string; name: string }[]
  fields: FormField[]
  limits: { max_files: number; file_max_mb: number; per_ip_hour: number }
}

export type FormChanges = Partial<Pick<ProjectForm, 'name' | 'intro' | 'questions' | 'section_id' | 'assignee_sub' | 'allow_files' | 'notify_followers' | 'send_receipt' | 'enabled'>>

export function formsApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    list: (projectId: string) => requestJson<{ data: ProjectForm[]; meta: FormsMeta }>('GET', `${base}/projects/${projectId}/forms`),
    create: (projectId: string, name: string) => requestJson<{ data: ProjectForm }>('POST', `${base}/projects/${projectId}/forms`, { name }, idempotencyKey()),
    update: (id: string, version: number, changes: FormChanges) => requestJson<{ data: ProjectForm }>('PATCH', `${base}/forms/${id}`, changes, { 'If-Match': `"${version}"` }),
    duplicate: (id: string, name: string) => requestJson<{ data: ProjectForm }>('POST', `${base}/forms/${id}/duplicate`, { name }, idempotencyKey()),
    regenerate: (id: string) => requestJson<{ data: ProjectForm }>('POST', `${base}/forms/${id}/link`),
    remove: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/forms/${id}`),
  }
}
