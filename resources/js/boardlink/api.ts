import { requestJson } from '@/http'

/** M7.9 (ADR-0023): a project's read-only public board link and the workspace's switch. */
export interface BoardLinkOptions {
  show_assignees: boolean
  show_due: boolean
  show_labels: boolean
}
export interface BoardLink {
  url: string
  options: BoardLinkOptions
  version: number
  created_at: string
  /** Live but not opening now (private, archived, switched off): it would work again — its admin may turn it off. */
  dormant?: boolean
}
export interface BoardLinkState {
  available: boolean
  reason: 'private' | 'archived' | 'workspace_disabled' | null
  link: BoardLink | null
}
export interface WithUndo {
  data: BoardLinkState
  undo_token: string
  undo_expires_at: string
}

const key = () => ({ 'Idempotency-Key': crypto.randomUUID() })

export function boardLinkApi(slug: string, projectId: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}/projects/${encodeURIComponent(projectId)}/public-link`
  return {
    get: () => requestJson<{ data: BoardLinkState }>('GET', base),
    enable: () => requestJson<{ data: BoardLinkState }>('POST', base, {}, key()),
    regenerate: () => requestJson<WithUndo>('POST', `${base}/regenerate`, {}, key()),
    update: (version: number, changes: Partial<BoardLinkOptions>) => requestJson<{ data: BoardLinkState }>('PATCH', base, changes, { 'If-Match': `"${version}"` }),
    disable: () => requestJson<WithUndo>('DELETE', base),
  }
}

export interface PublicBoardSettings {
  enabled: boolean
  can_manage: boolean
}

export function publicBoardSettingsApi(slug: string) {
  const url = `/api/v1/w/${encodeURIComponent(slug)}/public-board-settings`
  return {
    get: () => requestJson<{ data: PublicBoardSettings }>('GET', url),
    set: (enabled: boolean) => requestJson<{ data: PublicBoardSettings }>('PATCH', url, { enabled }),
  }
}
