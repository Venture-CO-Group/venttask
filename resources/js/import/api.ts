import { requestJson } from '@/http'

/** M4.1: a draft import (spec 11.2) — several files, each recognised on the server. */
export type ImportFormat = 'asana_csv' | 'asana_json' | 'generic_csv'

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
    preview?: { columns: string[]; rows: Record<string, string>[] }
  } | null
  columns: Record<string, string> | null
  counts: ImportCounts | null
  error_code: string | null
}

export interface ImportRun {
  id: string
  status: 'draft' | 'queued' | 'running' | 'done' | 'failed' | 'undone'
  files: ImportFile[]
}

export const COLUMN_ROLES = ['title', 'notes', 'section', 'assignee', 'assignee_email', 'start_on', 'due_on', 'completed_at', 'tags', 'parent'] as const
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
  }
}

/** PUTs the bytes to the presigned URL; the storage takes them as announced or refuses. */
export async function putFile(upload: { url: string; method: 'PUT'; headers: Record<string, string> }, file: File): Promise<void> {
  const response = await fetch(upload.url, { method: upload.method, headers: upload.headers, body: file })
  if (!response.ok) throw new Error(`upload ${response.status}`)
}

/** Files the importer can read, by extension (the server decides for real). */
export function acceptable(name: string): boolean {
  return /\.(json|csv|tsv|txt)$/i.test(name)
}
