import { idempotencyKey, requestJson } from '@/http'
import type { RichDoc } from '@/richtext/types'

/** M6.6 E2 (spec 23.6, Figma 144:23628): a project's wiki — the page tree, pages, versions. */
export interface DocNode {
  id: string
  parent_id: string | null
  title: string
  position: number
  updated_at: string
  /** M6.10: Rename and Move to… send it as If-Match. */
  version?: number
}

export interface DocPage extends DocNode {
  project_id: string
  body: RichDoc | null
  version: number
  updated_by: { sub: string; name: string }
  can_edit: boolean
}

export interface DocVersion {
  id: string
  version: number
  title: string
  author: { sub: string; name: string }
  created_at: string
  body?: RichDoc | null
}

export interface DocTree {
  data: DocNode[]
  meta: { can_edit: boolean }
}

/** M6.13 (H57 7): a page in the project's doc trash (with the subpages deleted together with it). */
export interface TrashedDoc {
  id: string
  parent_id: string | null
  title: string
  subpages: number
  deleted_at: string
  deleted_by: { sub: string; name: string }
  expires_at: string
}

export interface DocTrash {
  data: TrashedDoc[]
  meta: { retention_days: number; can_restore: boolean }
}

export function docsApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    tree: (projectId: string) => requestJson<DocTree>('GET', `${base}/projects/${projectId}/docs`),
    create: (projectId: string, title: string, parentId: string | null) =>
      requestJson<{ data: DocPage }>('POST', `${base}/projects/${projectId}/docs`, { title, parent_id: parentId }, idempotencyKey()),
    page: (id: string) => requestJson<{ data: DocPage }>('GET', `${base}/docs/${id}`),
    save: (id: string, version: number, changes: { title?: string; body?: RichDoc }) =>
      requestJson<{ data: DocPage }>('PATCH', `${base}/docs/${id}`, changes, { 'If-Match': `"${version}"` }),
    move: (id: string, parentId: string | null, position: number, version?: number) =>
      requestJson('POST', `${base}/docs/${id}/move`, { parent_id: parentId, position }, version === undefined ? undefined : { 'If-Match': `"${version}"` }),
    /** M6.10 (extra 8): a copy right after the page (with its subpages); the title in my language. */
    duplicate: (id: string, title: string) => requestJson<{ data: DocPage }>('POST', `${base}/docs/${id}/duplicate`, { title }, idempotencyKey()),
    remove: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/docs/${id}`),
    versions: (id: string) => requestJson<{ data: DocVersion[] }>('GET', `${base}/docs/${id}/versions`),
    version: (id: string, versionId: string) => requestJson<{ data: DocVersion }>('GET', `${base}/docs/${id}/versions/${versionId}`),
    trash: (projectId: string) => requestJson<DocTrash>('GET', `${base}/projects/${projectId}/docs/trash`),
    untrash: (id: string) => requestJson<{ data: DocPage }>('POST', `${base}/docs/${id}/restore`),
    restore: (id: string, versionId: string, version: number) =>
      requestJson<{ data: DocPage; undo_token: string }>('POST', `${base}/docs/${id}/versions/${versionId}/restore`, {}, { 'If-Match': `"${version}"` }),
  }
}
export type DocsApi = ReturnType<typeof docsApi>
