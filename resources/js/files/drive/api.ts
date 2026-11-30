import { idempotencyKey, requestJson } from '@/http'

/** M6.8 G1 (spec 23.8, Figma 146:24601): Google Drive links on a task and my Google account. */
export interface DriveLink {
  id: string
  provider: 'google'
  kind: 'file' | 'folder'
  name: string
  mime: string
  /** Only ever https://drive.google.com/… or https://docs.google.com/… (checked on the server and here). */
  web_view_link: string
  linked_by: { sub: string; name: string }
  created_at: string
  can: { remove: boolean }
}

/** Whether "Link from Google Drive" is offered here (enabled) and works on this server (available). */
export interface DriveMeta {
  enabled: boolean
  available: boolean
  connected: boolean
}

export interface DriveAccount extends DriveMeta {
  email: string | null
  domain: string | null
  connected_at: string | null
}

export interface PickerGrant {
  access_token: string
  expires_at: string
  client_id: string
  api_key: string
  app_id: string
  max_items: number
}

export function driveApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    account: () => requestJson<{ data: DriveAccount }>('GET', `${base}/me/drive`),
    picker: () => requestJson<{ data: PickerGrant }>('POST', `${base}/me/drive/picker`),
    disconnect: () => requestJson<{ data: DriveAccount; undo_token: string }>('DELETE', `${base}/me/drive`),
    link: (taskId: string, ids: string[]) => requestJson<{ data: DriveLink[] }>('POST', `${base}/tasks/${taskId}/drive-links`, { ids }, idempotencyKey()),
    remove: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/drive-links/${id}`),
    /** Off to Google (a full navigation); back to `returnTo` — a path inside this workspace. */
    connectUrl: (returnTo: string) => `/w/${encodeURIComponent(slug)}/integrations/google/connect?return=${encodeURIComponent(returnTo)}`,
  }
}

const LINK_HOSTS = ['drive.google.com', 'docs.google.com']

/** Defence in depth: only an https link on Drive's own hosts is ever rendered as a link. */
export function safeDriveHref(url: string): string | null {
  try {
    const u = new URL(url)
    return u.protocol === 'https:' && LINK_HOSTS.includes(u.hostname) && !u.username && !u.password && !u.port ? u.href : null
  } catch {
    return null
  }
}

/** The Google file type a mimeType names (local glyphs and labels — no remote icon is ever loaded). */
export function driveType(mime: string): 'document' | 'spreadsheet' | 'presentation' | 'form' | 'drawing' | 'pdf' | 'image' | 'other' {
  if (mime === 'application/vnd.google-apps.document') return 'document'
  if (mime === 'application/vnd.google-apps.spreadsheet') return 'spreadsheet'
  if (mime === 'application/vnd.google-apps.presentation') return 'presentation'
  if (mime === 'application/vnd.google-apps.form') return 'form'
  if (mime === 'application/vnd.google-apps.drawing') return 'drawing'
  if (mime === 'application/pdf') return 'pdf'
  if (mime.startsWith('image/')) return 'image'
  return 'other'
}
