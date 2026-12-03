import { idempotencyKey, requestJson } from '@/http'

/** M7.7 (ADR-0021): Settings · Webhooks — owners and admins only (anyone else gets 404). */
export type WebhookEventType = 'task.created' | 'task.updated' | 'task.completed' | 'task.deleted' | 'comment.created' | 'project.created' | 'project.updated' | 'member.joined'
export type EndpointStatus = 'active' | 'failing' | 'disabled'
export type DisabledReason = 'failing' | 'creator_lost_access' | 'creator_erased'
export type DeliveryStatus = 'pending' | 'retrying' | 'succeeded' | 'failed'

export interface LastDelivery {
  status: DeliveryStatus
  response_code: number | null
  attempts: number
  error_code: string | null
  at: string
}

export interface WebhookEndpoint {
  id: string
  url: string
  events: WebhookEventType[]
  project: { id: string; name: string } | null
  status: EndpointStatus
  active: boolean
  disabled_reason: DisabledReason | null
  disabled_at: string | null
  failing_since: string | null
  secret_prefix: string
  previous_secret_until: string | null
  created_by: { sub: string; name: string } | null
  last_delivery: LastDelivery | null
  version: number
  created_at: string
}

export interface WebhooksState {
  endpoints: WebhookEndpoint[]
  events: Record<'tasks' | 'comments' | 'projects', WebhookEventType[]>
  entitled: boolean
  available: boolean
  max_endpoints: number
}

export interface Delivery {
  id: string
  delivery_id: string
  event_type: string
  status: DeliveryStatus
  attempts: number
  max_attempts: number
  response_code: number | null
  duration_ms: number | null
  error_code: string | null
  next_attempt_at: string | null
  last_attempt_at: string | null
  created_at: string
  payload_kept: boolean
}

export interface DeliveryPage {
  items: Delivery[]
  failed: number
  next_cursor: string | null
}

/** M7.7: a test ping is queued like any delivery (the firewalled worker sends it); its result shows in the log. */
export interface QueuedPing {
  id: string
  delivery_id: string
  status: 'pending'
}

export interface EndpointInput {
  url: string
  events: WebhookEventType[]
  project_id: string | null
}

export function webhooksApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}/webhooks`
  const ifMatch = (version: number) => ({ 'If-Match': `"${version}"` })

  return {
    list: async () => (await requestJson<{ data: WebhooksState }>('GET', base)).data,
    create: async (input: EndpointInput) => (await requestJson<{ data: WebhookEndpoint & { secret: string } }>('POST', base, input, idempotencyKey())).data,
    update: async (id: string, version: number, input: Partial<EndpointInput>) =>
      (await requestJson<{ data: WebhookEndpoint }>('PATCH', `${base}/${id}`, input, ifMatch(version))).data,
    setActive: async (id: string, version: number, active: boolean) =>
      (await requestJson<{ data: WebhookEndpoint }>('PUT', `${base}/${id}/active`, { active }, ifMatch(version))).data,
    rotate: async (id: string) => (await requestJson<{ data: WebhookEndpoint & { secret: string } }>('POST', `${base}/${id}/rotate`, {}, idempotencyKey())).data,
    remove: async (id: string) => (await requestJson<{ data: { undo_token: string } }>('DELETE', `${base}/${id}`)).data,
    ping: async (id: string) => (await requestJson<{ data: QueuedPing }>('POST', `${base}/${id}/ping`)).data,
    deliveries: async (id: string, filter: 'all' | 'failed', cursor: string | null = null) => {
      const query = new URLSearchParams({ filter, ...(cursor ? { cursor } : {}) })
      return (await requestJson<{ data: DeliveryPage }>('GET', `${base}/${id}/deliveries?${query.toString()}`)).data
    },
    retry: async (id: string, delivery: string) =>
      (await requestJson<{ data: { id: string; status: DeliveryStatus; attempts: number } }>('POST', `${base}/${id}/deliveries/${delivery}/retry`)).data,
  }
}

export interface ProjectOption {
  id: string
  name: string
}

/** The projects the admin can pick for the filter (every page of the workspace's live projects). */
export async function projectOptions(slug: string): Promise<ProjectOption[]> {
  const out: ProjectOption[] = []
  let cursor: string | null = null
  for (let page = 0; page < 20; page++) {
    const query: string = cursor ? `?cursor=${encodeURIComponent(cursor)}` : ''
    const res: { data: ProjectOption[]; next_cursor: string | null } = await requestJson('GET', `/api/v1/w/${encodeURIComponent(slug)}/projects${query}`)
    out.push(...res.data.map((p) => ({ id: p.id, name: p.name })))
    cursor = res.next_cursor
    if (!cursor) break
  }
  return out
}
