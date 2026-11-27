import { requestJson } from '@/http'

/** M3.1: Settings · Members, invitations and the invite link (spec 5.3–5.4). */
export type WorkspaceRole = 'owner' | 'admin' | 'member' | 'guest'

export interface MemberRow {
  sub: string
  name: string
  email: string | null
  locale: string
  role: WorkspaceRole
  projects: number
  last_seen_at: string | null
}
export interface Seats {
  used: number
  max: number
  guests: number
  guests_max: number
  pending: number
  pending_guests: number
}
export interface PendingInvitation {
  id: string
  email: string
  role: Exclude<WorkspaceRole, 'owner'>
  invited_by: { sub: string; name: string }
  sent_at: string | null
  expires_at: string
  expired: boolean
}
export interface InviteLinkState {
  active: boolean
  url: string | null
  allowed_domain: string | null
  uses: number
  last_used_at: string | null
}
export interface MembersOverview {
  members: MemberRow[]
  seats: Seats
  can: { invite: boolean; manage: boolean; transfer: boolean }
  invitations: PendingInvitation[]
  invite_link: InviteLinkState | null
}
export interface InviteResult {
  invited: { id: string; email: string }[]
  skipped: { email: string; reason: 'already_member' | 'already_invited' }[]
  seats: Seats
}
export type Handover = { tasks: 'reassign'; to: string } | { tasks: 'unassign' }

const key = () => ({ 'Idempotency-Key': crypto.randomUUID() })

export function membersApi(slug: string) {
  const base = `/api/v1/w/${slug}`
  return {
    overview: () => requestJson<{ data: MembersOverview }>('GET', `${base}/members/overview`),
    invite: (body: { emails: string[]; role: string; locale: string | null; note: string | null; projects: { id: string; role: string }[] }) =>
      requestJson<{ data: InviteResult }>('POST', `${base}/invitations`, body, key()),
    resend: (id: string) => requestJson('POST', `${base}/invitations/${id}/resend`),
    revoke: (id: string) => requestJson('DELETE', `${base}/invitations/${id}`),
    role: (sub: string, role: string) => requestJson('PATCH', `${base}/members/${encodeURIComponent(sub)}`, { role }),
    workload: (sub: string) => requestJson<{ data: { open_tasks: number; project_admin: number } }>('GET', `${base}/members/${encodeURIComponent(sub)}/workload`),
    remove: (sub: string, handover: Handover) => requestJson('DELETE', `${base}/members/${encodeURIComponent(sub)}`, handover),
    leave: (handover: Handover) => requestJson('POST', `${base}/members/me/leave`, handover),
    transfer: (to: string) => requestJson('POST', `${base}/ownership`, { to }),
    renewLink: (allowedDomain: string | null) => requestJson<{ data: { url: string; allowed_domain: string | null } }>('POST', `${base}/invite-link`, { allowed_domain: allowedDomain }, key()),
    revokeLink: () => requestJson('DELETE', `${base}/invite-link`),
  }
}

export const invitationApi = {
  accept: (id: string) => requestJson<{ data: { slug: string } }>('POST', `/api/v1/me/invitations/${id}/accept`),
  decline: (id: string) => requestJson('POST', `/api/v1/me/invitations/${id}/decline`),
  join: (token: string) => requestJson<{ data: { slug: string } }>('POST', `/api/v1/join/${token}`),
}

/** A pasted list: commas, semicolons, spaces or new lines between addresses. */
export function splitAddresses(text: string): string[] {
  return text.split(/[\s,;]+/).map((x) => x.trim()).filter((x) => x !== '')
}
export const looksLikeEmail = (x: string) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(x)
