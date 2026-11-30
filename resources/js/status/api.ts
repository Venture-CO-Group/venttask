import { idempotencyKey, requestJson } from '@/http'
import type { RichDoc } from '@/richtext/types'
import type { ProjectStatus } from '@/project/types'

/** M6.3 N6 (spec 23.3, Figma 140:21393): a project's status updates. */
export interface StatusUpdate {
  id: string
  project_id: string
  status: ProjectStatus
  body: RichDoc | null
  author: { sub: string; name: string }
  created_at: string
  edited_at: string | null
  can_edit: boolean
  can_delete: boolean
}

export interface StatusHistory {
  data: StatusUpdate[]
  meta: { followers: number; can_post: boolean }
}

export function statusApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    history: (projectId: string) => requestJson<StatusHistory>('GET', `${base}/projects/${projectId}/status-updates`),
    post: (projectId: string, status: ProjectStatus, body: RichDoc) =>
      requestJson<{ data: StatusUpdate }>('POST', `${base}/projects/${projectId}/status-updates`, { status, body }, idempotencyKey()),
    edit: (id: string, changes: { status?: ProjectStatus; body?: RichDoc }) => requestJson<{ data: StatusUpdate }>('PATCH', `${base}/status-updates/${id}`, changes),
    remove: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/status-updates/${id}`),
  }
}

/** The status's colour token (Figma: success / warning / danger / text-tertiary / accent). */
export const STATUS_TONE: Record<ProjectStatus, string> = {
  on_track: 'var(--vt-status-success)',
  at_risk: 'var(--vt-status-warning)',
  off_track: 'var(--vt-status-danger)',
  on_hold: 'var(--vt-text-tertiary)',
  complete: 'var(--vt-accent)',
}

/**
 * The optional template (spec 23.3: "Mi készült el / Mi következik / Kockázatok"): three bold lines,
 * each followed by an empty paragraph to write in — in the author's language.
 */
export function statusTemplate(labels: [string, string, string]): RichDoc {
  return {
    type: 'doc',
    content: labels.flatMap((label) => [
      { type: 'paragraph', content: [{ type: 'text', text: label, marks: [{ type: 'bold' }] }] },
      { type: 'paragraph' },
    ]),
  } as RichDoc
}
