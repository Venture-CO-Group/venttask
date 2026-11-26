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
  user: { sub: string; name: string }
  workspaces: WorkspaceItem[]
  /** The open workspace's visible projects (sidebar), with their open-task counter. */
  projects?: { id: string; name: string; color: string | null; open: number }[]
  invitations?: InvitationItem[]
  /** Unread count per workspace id (Inbox); absent until notifications exist. */
  unread?: Record<string, number>
}

/** The sidebar's place for a feature; `href: null` until the feature ships (shown, not clickable). */
export interface NavItem {
  key: string
  icon: VtIconName
  href: string | null
  count?: number
}
