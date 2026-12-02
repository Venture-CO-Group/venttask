import { idempotencyKey, requestJson } from '@/http'
import type { RichDoc } from '@/richtext/types'
import type { StartedUpload } from '@/files/api'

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

/** M7.2 (b): a doc template — a built-in one (scope 'starter', its body along) or a saved one. */
export interface DocTemplate {
  id: string
  kind: 'doc'
  scope: 'starter' | 'workspace' | 'project'
  name: string
  title?: string
  body?: RichDoc
  project_id?: string | null
  can_manage: boolean
}

/** M7.2 (c): what a file a page refers to is, for this reader (Figma 167:26654 image node states). */
export type DocFileStateName = 'uploading' | 'scanning' | 'clean' | 'infected' | 'removed' | 'unavailable'
export interface DocFileState {
  id: string
  state: DocFileStateName
  name?: string
  mime?: string
  bytes?: number
  preview?: boolean
}

export function docsApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    tree: (projectId: string) => requestJson<DocTree>('GET', `${base}/projects/${projectId}/docs`),
    /** M7.2 (b): `template` — "starter:<key>" or a saved doc template's id; the page starts with its body. */
    create: (projectId: string, title: string, parentId: string | null, template?: string) =>
      requestJson<{ data: DocPage }>('POST', `${base}/projects/${projectId}/docs`, { title, parent_id: parentId, ...(template ? { template } : {}) }, idempotencyKey()),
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
    /** M7.2 (b): the built-in, workspace and this project's doc templates. */
    templates: (projectId: string) => requestJson<{ data: DocTemplate[]; starters: DocTemplate[] }>('GET', `${base}/project-templates?kind=doc&project=${projectId}`),
    templateContent: (id: string) => requestJson<{ data: { title: string; body: RichDoc } }>('GET', `${base}/project-templates/${id}/content`),
    saveTemplate: (docId: string, name: string, scope: 'project' | 'workspace') =>
      requestJson<{ data: DocTemplate }>('POST', `${base}/docs/${docId}/templates`, { name, scope }, idempotencyKey()),
    renameTemplate: (id: string, name: string) => requestJson<{ data: DocTemplate }>('PATCH', `${base}/project-templates/${id}`, { name }),
    removeTemplate: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/project-templates/${id}`),
    /** M7.2 (c): the states of the files a page refers to (at most 50 ids). */
    files: (docId: string, ids: string[]) => requestJson<{ data: DocFileState[]; meta?: { uploads_available?: boolean } }>('GET', `${base}/docs/${docId}/files?ids=${ids.join(',')}`),
    startFile: (docId: string, file: { name: string; mime: string; bytes: number }) =>
      requestJson<StartedUpload>('POST', `${base}/docs/${docId}/files`, file, idempotencyKey()),
    restore: (id: string, versionId: string, version: number) =>
      requestJson<{ data: DocPage; undo_token: string }>('POST', `${base}/docs/${id}/versions/${versionId}/restore`, {}, { 'If-Match': `"${version}"` }),
  }
}
export type DocsApi = ReturnType<typeof docsApi>
