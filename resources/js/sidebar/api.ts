import { idempotencyKey, requestJson } from '@/http'
import type { SidebarProject } from '@/shell'

/** M6.1 N3, N4, U6, U2: the sidebar's calls under /api/v1/w/{slug} (favourites, folders, order, recent). */
export interface SidebarFolder {
  id: string
  name: string
}

export interface SidebarPreferences {
  project_order: string[]
  folder_order: string[]
  collapsed: string[]
}

export interface RecentItem {
  /** M7.2 (a): 'doc' — a project doc (its project along). */
  type: 'task' | 'project' | 'doc'
  id: string
  title: string
  opened_at: string
  completed?: boolean
  project?: { id: string; name: string } | null
  icon?: string | null
  color?: string | null
}

interface ProjectBody {
  data: { id: string; version: number; name: string; icon: string | null; color: string | null; folder_id: string | null; archived: boolean }
}

export function sidebarApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`

  return {
    sidebar: () => requestJson<{ data: { projects: Omit<SidebarProject, 'open'>[]; favorites: string[]; folders: SidebarFolder[]; collapsed: string[]; can_manage_folders: boolean } }>('GET', `${base}/sidebar`),
    favorite: (projectId: string) => requestJson<null>('PUT', `${base}/favorites/${projectId}`),
    unfavorite: (projectId: string) => requestJson<null>('DELETE', `${base}/favorites/${projectId}`),
    orderFavorites: (order: string[]) => requestJson<null>('PUT', `${base}/favorites`, { order }),
    preferences: (changes: Partial<SidebarPreferences>) => requestJson<{ data: SidebarPreferences }>('PUT', `${base}/sidebar/preferences`, changes),
    createFolder: (name: string) => requestJson<{ data: SidebarFolder }>('POST', `${base}/folders`, { name }, idempotencyKey()),
    renameFolder: (id: string, name: string) => requestJson<{ data: SidebarFolder }>('PATCH', `${base}/folders/${id}`, { name }),
    deleteFolder: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/folders/${id}`),
    /** A project change from the sidebar (rename, icon, folder): If-Match with the version read just before. */
    async updateProject(id: string, changes: Record<string, unknown>): Promise<ProjectBody> {
      const current = await requestJson<ProjectBody>('GET', `${base}/projects/${id}`)
      return requestJson<ProjectBody>('PATCH', `${base}/projects/${id}`, changes, { 'If-Match': `"${current.data.version}"` })
    },
    archive: (projectId: string) => requestJson<ProjectBody & { undo_token: string }>('POST', `${base}/projects/${projectId}/archive`),
    createProject: (name: string, icon: string | null, color: string | null = null) =>
      requestJson<ProjectBody>('POST', `${base}/projects`, { name, ...(icon ? { icon } : {}), ...(color ? { color } : {}) }, idempotencyKey()),
    recent: (limit = 10) => requestJson<{ data: RecentItem[] }>('GET', `${base}/recent?limit=${limit}`),
    opened: (type: 'tasks' | 'projects' | 'docs', id: string) => requestJson<null>('PUT', `${base}/recent/${type}/${id}`),
  }
}

export type SidebarApi = ReturnType<typeof sidebarApi>

/** Something outside the sidebar changed it (the project header's star, the settings' icon): it re-reads. */
export const SIDEBAR_CHANGED = 'venttask:sidebar-changed'
export function sidebarChanged(): void {
  if (typeof window !== 'undefined') window.dispatchEvent(new CustomEvent(SIDEBAR_CHANGED))
}

/**
 * "I opened this" (U2): a background trace, not something the person did on purpose — a failure is
 * not worth a toast (the list is only a shortcut and heals with the next open).
 */
export function markOpened(slug: string, type: 'tasks' | 'projects' | 'docs', id: string): void {
  void sidebarApi(slug).opened(type, id).catch(() => undefined)
}

/** A project's colour (an app identity hue, spec 7.1) and icon helpers live with the picker (M6.10). */
export { hueVar, isEmojiIcon } from '@/projects/mark/marks'
