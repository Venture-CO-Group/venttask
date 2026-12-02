import { requestJson } from '@/http'

/**
 * M6.12 (spec 5.1, 18): deleting a workspace (its owner, after typing its name) and the owner's
 * deleted workspaces — export and restore for 30 days, from outside them.
 */
export interface DeletedWorkspace {
  id: string
  slug: string
  name: string
  deleted_at: string
  purge_after: string
}

export interface DeletedExport {
  id: string
  status: 'queued' | 'running' | 'done' | 'failed' | 'expired'
  bytes: number | null
  created_at: string
  expires_at: string | null
}

const key = () => ({ 'Idempotency-Key': crypto.randomUUID() })
const base = (id: string) => `/api/v1/me/deleted-workspaces/${id}`

export const deletionApi = {
  remove: (slug: string, name: string) => requestJson<{ data: { purge_after: string; redirect: string } }>('POST', `/api/v1/w/${slug}/deletion`, { name }, key()),
  list: () => requestJson<{ data: DeletedWorkspace[] }>('GET', '/api/v1/me/deleted-workspaces'),
  restore: (id: string) => requestJson<{ data: { slug: string } }>('POST', `${base(id)}/restore`, {}, key()),
  exports: (id: string) => requestJson<{ data: DeletedExport[] }>('GET', `${base(id)}/exports`),
  requestExport: (id: string) => requestJson<{ data: { id: string } }>('POST', `${base(id)}/exports`, {}, key()),
  download: (id: string, exportId: string) => requestJson<{ data: { url: string } }>('GET', `${base(id)}/exports/${exportId}/download`),
}

/** The name must be typed exactly as it is (surrounding spaces aside), like the server checks it. */
export const nameMatches = (typed: string, name: string) => typed.trim() !== '' && typed.trim() === name.trim()
