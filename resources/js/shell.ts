import type { VtIconName } from '@venture-co-group/ui'

/** The shape of the shared `shell` prop (HandleInertiaRequests) and what the shell components take. */
export type Role = 'owner' | 'admin' | 'member' | 'guest'

export interface WorkspaceItem {
  id: string
  slug: string
  name: string
  role: Role
}

/** A pending invitation to another workspace (shown in the switcher; accepted on its own page). */
export interface InvitationItem {
  id: string
  name: string
  href: string
}

export interface ShellProps {
  /** M6.1: e-mail and photo (ventSSO's) for the avatar menu; `away` while I am out of office. */
  user: { sub: string; name: string; email?: string | null; photo?: string | null; away?: { until: string; message: string | null; delegate: { sub: string; name: string } | null } | null }
  workspaces: WorkspaceItem[]
  /** The open workspace's visible projects (sidebar) in my order, with their open-task counter. */
  projects?: SidebarProject[]
  /** M6.1 N3, N4: my favourites and folders, my collapsed folders; null outside a workspace page. */
  sidebar?: SidebarState | null
  invitations?: InvitationItem[]
  /** M6.4 T5: my running timer (the task only when it runs in this workspace). */
  timer?: import('@/time/api').RunningTimer | null
  /** M6.9: the open workspace has the AI assistant on (and I am not a guest). */
  ai?: boolean
  /** M7.11 (ADR-0024): the task description is edited together (venttask.features.crdt). */
  crdt?: boolean
  /** Unread count per workspace id (Inbox); absent until notifications exist. */
  unread?: Record<string, number>
  /** M6.12: how many deleted workspaces I own that I can still export or restore (switcher link). */
  deleted?: number
}

/** M6.1: a project in the sidebar — icon (emoji or glyph, U6), folder (N4), whether I manage it. */
export interface SidebarProject {
  id: string
  name: string
  color: string | null
  icon?: string | null
  folder_id?: string | null
  /** I am its project admin (rename, icon, settings, archive). */
  manage?: boolean
  open: number
  /** M6.3 N6: its status (a dot beside the name). */
  status?: import('@/project/types').ProjectStatus | null
}

export interface SidebarState {
  favorites: string[]
  folders: { id: string; name: string }[]
  collapsed: string[]
  can_manage_folders: boolean
}

/** The sidebar's place for a feature; `href: null` until the feature ships (shown, not clickable). */
export interface NavItem {
  key: string
  icon: VtIconName
  href: string | null
  count?: number
}
