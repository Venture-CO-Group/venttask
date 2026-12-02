import { HttpError } from '@/http'
import type { Delivery, EndpointStatus, WebhookEndpoint } from './api'

type Translate = (key: string, params?: Record<string, string | number | Date>) => string

/** Figma 174:27363: the URL as the list shows it — host and path, no scheme, no query; a long path elided in the middle. */
export function urlLabel(url: string): string {
  try {
    const u = new URL(url)
    const port = u.port ? `:${u.port}` : ''
    const parts = u.pathname.split('/').filter(Boolean)
    const path = parts.length > 2 ? `/…/${parts[parts.length - 1]}` : u.pathname === '/' ? '' : u.pathname
    return `${u.hostname}${port}${path}`
  } catch {
    return url
  }
}

export function statusTone(status: EndpointStatus): 'success' | 'warning' | 'danger' {
  return status === 'active' ? 'success' : status === 'failing' ? 'warning' : 'danger'
}

/** "task.* (4)" when every task event is on and nothing else, otherwise "3 events". */
export function eventsLabel(endpoint: WebhookEndpoint, taskEvents: string[], t: Translate): string {
  const all = taskEvents.every((e) => endpoint.events.includes(e as never))
  if (all && endpoint.events.length === taskEvents.length) return `task.* (${taskEvents.length})`
  return t('webhooks.eventsCount', { count: endpoint.events.length })
}

/** Why the last attempt failed, in words (a status code is "The endpoint answered 500."). */
export function reason(code: string | null, t: Translate): string {
  if (!code) return ''
  const http = /^http_(\d{3})$/.exec(code)
  if (http) return t('webhooks.reasons.http', { code: http[1] })
  const known = ['timeout', 'connection_failed', 'tls_failed', 'dns_failed', 'address_blocked', 'url_rejected', 'network_failed', 'egress_off', 'creator_lost_access', 'owner_changed']
  return known.includes(code) ? t(`webhooks.reasons.${code}`) : t('webhooks.reasons.network_failed')
}

/** The log's status badge: the code, "Timeout", "Error" or "Queued". */
export function deliveryBadge(d: Delivery, t: Translate): { label: string; tone: 'success' | 'warning' | 'danger' | 'neutral' } {
  if (d.status === 'succeeded') return { label: String(d.response_code ?? 200), tone: 'success' }
  if (d.status === 'pending' && d.attempts === 0) return { label: t('webhooks.log.queued'), tone: 'neutral' }
  if (d.error_code === 'timeout') return { label: t('webhooks.log.timeout'), tone: 'warning' }
  if (d.response_code !== null) return { label: String(d.response_code), tone: 'danger' }
  return { label: t('webhooks.log.error'), tone: 'danger' }
}

export type FieldErrors = Partial<Record<'url' | 'events' | 'project_id', string>>

/** The server's 422 `{ errors: { url: ['webhooks.errors.url_https'] } }` → one translation key per field. */
export function fieldErrors(error: unknown): FieldErrors {
  if (!(error instanceof HttpError) || error.status !== 422) return {}
  const errors = (error.body?.errors ?? {}) as Record<string, string[] | undefined>
  const first = (field: string): string | undefined => Object.entries(errors).find(([k]) => k === field || k.startsWith(`${field}.`))?.[1]?.[0]
  const own = (key: string | undefined, fallback: string): string | undefined => (key === undefined ? undefined : key.startsWith('webhooks.errors.') ? key : fallback)
  const out: FieldErrors = {}
  const url = own(first('url'), 'webhooks.errors.url_invalid')
  const events = own(first('events'), 'webhooks.errors.events_required')
  const project = own(first('project_id'), 'webhooks.errors.project_unknown')
  if (url) out.url = url
  if (events) out.events = events
  if (project) out.project_id = project
  return out
}
