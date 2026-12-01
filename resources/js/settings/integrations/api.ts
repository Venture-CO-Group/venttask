import { idempotencyKey, requestJson } from '@/http'

/** M6.8 I1 / I2 (spec 23.8, Figma 136:17085): my own calendar feed and e-mail-to-task address. */
export type IntegrationKind = 'calendar' | 'email'

export interface CalendarFeed {
  id: string
  /** null when the stored link cannot be shown any more (regenerate to get a new one) */
  url: string | null
  project_ids: string[]
  include_description: boolean
  /** M6.10 (Figma 161:26408): how many tasks it carries now, and when a calendar last fetched it. */
  tasks?: number
  last_fetched_at?: string | null
}

export interface EmailAddress {
  id: string
  address: string | null
  workspace_id: string | null
  project_id: string | null
}

export interface ChoiceWorkspace {
  id: string
  name: string
  projects: { id: string; name: string; color: string | null; can_add: boolean }[]
}

export interface Integrations {
  calendar: CalendarFeed | null
  /** e-mail to task switched on (venttask.features.mail_in; off: backlog M7 — no card, no address) */
  email_enabled: boolean
  email: EmailAddress | null
  /** ventMail routes the inbound domain (false: the Null driver — "Waiting for ventMail inbound") */
  email_live: boolean
  workspaces: ChoiceWorkspace[]
}

interface WithUndo {
  data: Integrations
  undo_token: string | null
}

export function integrationsApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}/me/integrations`
  return {
    load: () => requestJson<{ data: Integrations }>('GET', base),
    /** The first secret, or a new one in place of the live one (then with an Undo). */
    issue: (kind: IntegrationKind) => requestJson<WithUndo>('POST', `${base}/${kind}`, {}, idempotencyKey()),
    turnOff: (kind: IntegrationKind) => requestJson<WithUndo>('DELETE', `${base}/${kind}`),
    saveCalendar: (changes: Partial<Pick<CalendarFeed, 'project_ids' | 'include_description'>>) => requestJson<{ data: Integrations }>('PATCH', `${base}/calendar`, changes),
    saveEmailTarget: (workspaceId: string, projectId: string | null) =>
      requestJson<{ data: Integrations }>('PATCH', `${base}/email`, { workspace_id: workspaceId, project_id: projectId }),
  }
}

/** The feed URL with its secret shortened, as the Figma field shows it: …/ics/u/9fK2…Qx7.ics */
export function maskFeedUrl(url: string): string {
  return url.replace(/\/ics\/u\/([A-Za-z0-9_-]{4})[A-Za-z0-9_-]+([A-Za-z0-9_-]{3})\.ics$/, '/ics/u/$1…$2.ics')
}
