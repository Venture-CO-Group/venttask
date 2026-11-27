import { requestJson } from '@/http'
import type { ProjectSummary } from './types'

/** M3.3: project settings (spec 5.2, Figma 115:5565–6271). */
export interface ProjectMember {
  sub: string
  name: string
  email: string | null
  workspace_role: 'owner' | 'admin' | 'member' | 'guest'
  role: 'admin' | 'editor' | 'commenter' | 'viewer'
  locked: boolean
  added_at: string | null
}
export interface ProjectInvitation {
  id: string
  email: string
  role: string
  project_role: string
  expires_at: string
}
export interface SettingsSection {
  id: string
  name: string
  is_done_column: boolean
  wip_limit: number | null
}

const key = () => ({ 'Idempotency-Key': crypto.randomUUID() })

export function projectSettingsApi(slug: string, projectId: string) {
  const base = `/api/v1/w/${slug}`
  return {
    project: () => requestJson<{ data: ProjectSummary }>('GET', `${base}/projects/${projectId}`),
    update: (version: number, changes: Record<string, unknown>) =>
      requestJson<{ data: ProjectSummary }>('PATCH', `${base}/projects/${projectId}`, changes, { 'If-Match': `"${version}"` }),
    remove: () => requestJson<{ undo_token: string }>('DELETE', `${base}/projects/${projectId}`),
    members: () => requestJson<{ data: ProjectMember[]; invitations: ProjectInvitation[] }>('GET', `${base}/projects/${projectId}/members`),
    setMember: (sub: string, role: string) => requestJson('PUT', `${base}/projects/${projectId}/members/${encodeURIComponent(sub)}`, { role }),
    removeMember: (sub: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/projects/${projectId}/members/${encodeURIComponent(sub)}`),
    workspaceMembers: () => requestJson<{ data: { sub: string; name: string; role: string }[] }>('GET', `${base}/members`),
    inviteGuest: (email: string, role: string) =>
      requestJson('POST', `${base}/invitations`, { emails: [email], role: 'guest', locale: null, note: null, projects: [{ id: projectId, role }] }, key()),
    sections: () => requestJson<{ sections: SettingsSection[] }>('GET', `${base}/projects/${projectId}/tasks`),
    createSection: (name: string) => requestJson<{ data: SettingsSection }>('POST', `${base}/projects/${projectId}/sections`, { name }, key()),
    updateSection: (id: string, changes: Partial<SettingsSection>) => requestJson<{ data: SettingsSection }>('PATCH', `${base}/sections/${id}`, changes),
    deleteSection: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/sections/${id}`),
  }
}
