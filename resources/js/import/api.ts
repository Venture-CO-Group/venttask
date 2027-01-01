import { requestJson } from '@/http'

/** M4.1: a draft import (spec 11.2) — several files, each recognised on the server. */
export type ImportFormat = 'asana_csv' | 'asana_json' | 'monday_xlsx' | 'monday_api' | 'generic_csv'

export interface ImportCounts {
  tasks: number
  subtasks: number
  sections: number
  people: number
  fields: number
  completed: number
  tags: number
}

export interface ImportFile {
  id: string
  status: 'uploading' | 'ready' | 'unreadable'
  name: string
  bytes: number
  format: ImportFormat | null
  detection: {
    format: ImportFormat
    encoding: 'utf-8' | 'utf-8-bom' | 'windows-1250'
    delimiter: string | null
    rows: number
    columns: string[]
    /** M8.1: a choice column's labels, to say which one means done. */
    labels?: Record<string, string[]>
    preview?: { columns: string[]; rows: Record<string, string>[] }
  } | null
  columns: Record<string, string> | null
  counts: ImportCounts | null
  error_code: string | null
}

export interface ImportFileReport {
  file_id: string
  file: string
  project_id: string | null
  project: string
  project_new: boolean
  source: number
  selected: number
  skipped: number
  created: number
  updated: number
  unchanged: number
  linked: number
  subtasks: number
  fields_skipped: number
  /** M6.13 (H55 (5)): the Asana CSV "Actual time" totals logged in the importer's name (absent: none). */
  actual_time?: number
  actual_minutes?: number
}

export interface ImportRun {
  id: string
  status: 'draft' | 'queued' | 'running' | 'done' | 'failed' | 'cancelled' | 'undone'
  files: ImportFile[]
  progress: { step: string; file: string; done: number; total: number } | null
  cancel_requested: boolean
  has_log: boolean
  undo_until: string | null
  error_code: string | null
  report: { files: ImportFileReport[]; warnings: { code: string; count: number }[]; invited: number; error?: string } | null
}

export type FieldType = 'text' | 'number' | 'select' | 'multi_select' | 'date' | 'person' | 'checkbox'
export const FIELD_TYPES: FieldType[] = ['text', 'number', 'select', 'multi_select', 'date', 'person', 'checkbox']

export interface PersonChoice {
  action: 'member' | 'invite' | 'none'
  sub?: string | null
}
export interface FieldChoice {
  action: 'create' | 'skip'
  type?: FieldType | null
}
export interface ImportOptions {
  completed: 'all' | 'recent' | 'open'
  visibility: 'workspace' | 'private'
  keep_dates: boolean
  milestones: boolean
  email_report: boolean
  targets: Record<string, { mode: 'new' | 'existing'; project_id?: string | null; name?: string | null }>
}

export interface ImportPlan {
  people: { key: string; name: string; email: string | null; tasks: number; suggested: string | null }[]
  members: { sub: string; name: string; role: string }[]
  files: {
    id: string
    name: string
    project: string
    counts: ImportCounts
    completed: { all: number; recent: number; open: number }
    fields: { key: string; name: string; type: FieldType; options: number; inferred: boolean }[]
    sections: string[]
    tags: string[]
    milestones: number
  }[]
  mapping: { people: Record<string, PersonChoice>; fields: Record<string, Record<string, FieldChoice>> } | null
  options: ImportOptions | null
  changed_since: number
}

export const COLUMN_ROLES = ['title', 'notes', 'section', 'assignee', 'assignee_email', 'start_on', 'due_on', 'completed_at', 'tags', 'parent'] as const
/** M8.1: a monday.com board's columns; `done` is a label of the status column, not a column. */
export const BOARD_ROLES = ['assignee', 'status', 'done', 'start_on', 'due_on', 'notes', 'tags'] as const
export const MAX_FILES = 50
export const MAX_BYTES = 50 * 1024 * 1024

const key = () => ({ 'Idempotency-Key': crypto.randomUUID() })

export function importApi(slug: string) {
  const base = `/api/v1/w/${slug}/imports`
  const data = async <T>(promise: Promise<{ data: T }>): Promise<T> => (await promise).data
  return {
    create: () => data(requestJson<{ data: ImportRun }>('POST', base, {}, key())),
    get: (run: string) => data(requestJson<{ data: ImportRun }>('GET', `${base}/${run}`)),
    discard: (run: string) => data(requestJson<{ data: { id: string } }>('DELETE', `${base}/${run}`)),
    addFile: (run: string, file: File) =>
      data(requestJson<{ data: { id: string; upload: { url: string; method: 'PUT'; headers: Record<string, string> } } }>('POST', `${base}/${run}/files`, { name: file.name, bytes: file.size }, key())),
    uploaded: (run: string, file: string) => data(requestJson<{ data: ImportRun }>('POST', `${base}/${run}/files/${file}/uploaded`, {})),
    columns: (run: string, file: string, columns: Record<string, string>, skip: string[]) =>
      data(requestJson<{ data: ImportRun }>('PUT', `${base}/${run}/files/${file}/columns`, { columns, skip })),
    removeFile: (run: string, file: string) => data(requestJson<{ data: ImportRun }>('DELETE', `${base}/${run}/files/${file}`)),
    plan: (run: string) => data(requestJson<{ data: ImportPlan }>('GET', `${base}/${run}/plan`)),
    map: (run: string, people: Record<string, PersonChoice>, fields: Record<string, Record<string, FieldChoice>>) =>
      data(requestJson<{ data: ImportRun }>('PUT', `${base}/${run}/mapping`, { people, fields })),
    configure: (run: string, options: ImportOptions) => data(requestJson<{ data: ImportRun }>('PUT', `${base}/${run}/options`, options)),
    start: (run: string) => data(requestJson<{ data: ImportRun }>('POST', `${base}/${run}/start`, {})),
    cancel: (run: string) => data(requestJson<{ data: ImportRun }>('POST', `${base}/${run}/cancel`, {})),
    undo: (run: string) => data(requestJson<{ data: ImportRun }>('POST', `${base}/${run}/undo`, {})),
    log: (run: string) => data(requestJson<{ data: { url: string } }>('GET', `${base}/${run}/log`)),
    asanaConnect: (run: string, token: string) =>
      data(requestJson<{ data: { name: string; workspaces: { gid: string; name: string }[] } }>('POST', `${base}/${run}/asana/connect`, { token })),
    asanaProjects: (run: string, workspace: string) =>
      data(requestJson<{ data: { gid: string; name: string; archived: boolean; team: string | null }[] }>('GET', `${base}/${run}/asana/projects?workspace=${encodeURIComponent(workspace)}`)),
    asanaChoose: (run: string, workspace: string, projects: { gid: string; name: string }[]) =>
      data(requestJson<{ data: ImportRun }>('POST', `${base}/${run}/asana/projects`, { workspace, projects })),
    mondayConnect: (run: string, token: string) =>
      data(requestJson<{ data: { name: string; account: string } }>('POST', `${base}/${run}/monday/connect`, { token })),
    mondayBoards: (run: string) =>
      data(requestJson<{ data: { id: string; name: string; workspace: string | null }[] }>('GET', `${base}/${run}/monday/boards`)),
    mondayChoose: (run: string, boards: { id: string; name: string }[]) =>
      data(requestJson<{ data: ImportRun }>('POST', `${base}/${run}/monday/boards`, { boards })),
  }
}

/** PUTs the bytes to the presigned URL; the storage takes them as announced or refuses. */
export async function putFile(upload: { url: string; method: 'PUT'; headers: Record<string, string> }, file: File): Promise<void> {
  const response = await fetch(upload.url, { method: upload.method, headers: upload.headers, body: file })
  if (!response.ok) throw new Error(`upload ${response.status}`)
}

/** Files the importer can read, by extension (the server decides for real). */
export function acceptable(name: string): boolean {
  return /\.(json|csv|tsv|txt|xlsx)$/i.test(name)
}
