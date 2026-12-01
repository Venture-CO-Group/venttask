import { enqueue, online, QueuedOffline, setOnline, type OfflineLabel } from '@/offline/queue'

/** Opt-in for the offline queue: a write that is safe to replay later, and how to name it. */
export interface QueueOptions {
  label: OfflineLabel
  /** For a task PATCH: the values the change was made on. */
  base?: Record<string, unknown>
}

/** A non-2xx answer from our own API, with its `{ message, errors, code }` body when there is one. */
export class HttpError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string | null,
    public readonly body: Record<string, unknown> | null = null,
    /** Seconds from the Retry-After header (a 429), when the server sent one. */
    public readonly retryAfter: number | null = null,
  ) {
    super(`HTTP ${status}${code ? ` (${code})` : ''}`)
  }
}

function xsrfToken(): string {
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
  return match ? decodeURIComponent(match[1]) : ''
}

type Method = 'GET' | 'POST' | 'PATCH' | 'PUT' | 'DELETE'

/** Realtime (realtime/connection.ts) registers its socket id here; kept apart so http stays dependency-free. */
let currentSocketId: () => string | undefined = () => undefined
export function useSocketId(get: () => string | undefined): void {
  currentSocketId = get
}

/** Extra fetch options: `keepalive` lets a small write outlive the page (sent while leaving it). */
export interface RequestOptions {
  keepalive?: boolean
  /** Cancels the request (an AbortError is thrown; the connection is not treated as lost). */
  signal?: AbortSignal
}

/**
 * A same-origin JSON request with the session and CSRF token; throws HttpError on non-2xx.
 * Same-origin paths only: the CSRF token must never travel to another origin.
 */
export async function requestJson<T = unknown>(method: Method, url: string, body?: unknown, headers: Record<string, string> = {}, queue?: QueueOptions, options?: RequestOptions): Promise<T> {
  if (!url.startsWith('/') || url.startsWith('//')) throw new Error(`requestJson: not a same-origin path: ${url}`)
  const toQueue = () => {
    const write = enqueue({ method: method as Exclude<Method, 'GET'>, url, body: body as Record<string, unknown> | undefined, headers, label: queue!.label, base: queue!.base })
    return new QueuedOffline(write)
  }
  // Known to be offline: a queueable write waits on this device instead of failing.
  if (queue && method !== 'GET' && !online.value) throw toQueue()
  let response: Response
  try {
    response = await fetch(url, {
    method,
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...(method === 'GET' ? {} : { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrfToken() }),
      ...(method !== 'GET' && currentSocketId() ? { 'X-Socket-ID': currentSocketId() as string } : {}),
      ...headers,
    },
    body: body === undefined ? undefined : JSON.stringify(body),
    ...(options?.keepalive ? { keepalive: true } : {}),
    ...(options?.signal ? { signal: options.signal } : {}),
    })
  } catch (error) {
    if (options?.signal?.aborted) throw error // cancelled here, not offline
    // No answer at all: the network is gone (fetch only rejects then).
    setOnline(false)
    if (queue && method !== 'GET') throw toQueue()
    throw error
  }
  setOnline(true)
  notice(response)
  const payload = response.status === 204 ? null : await response.json().catch(() => null)
  if (!response.ok) {
    const record = payload && typeof payload === 'object' ? (payload as Record<string, unknown>) : null
    const retry = Number(response.headers?.get?.('Retry-After') ?? '')
    throw new HttpError(response.status, typeof record?.code === 'string' ? record.code : null, record, Number.isFinite(retry) && retry > 0 ? retry : null)
  }
  return payload as T
}

/** POST to a same-origin JSON endpoint (kept for existing callers). */
export function postJson<T = unknown>(url: string, body?: unknown, headers: Record<string, string> = {}): Promise<T> {
  return requestJson<T>('POST', url, body, headers)
}

/** A fresh Idempotency-Key for a resource-creating POST (a retry of the same intent reuses it). */
export function idempotencyKey(): Record<string, string> {
  return { 'Idempotency-Key': crypto.randomUUID() }
}

/**
 * M5.5 (Figma 121:9984): a signed-out answer (401, or 419 for an expired CSRF token) tells the app
 * once — it asks to sign in again without leaving the page, so what was typed stays; a response from
 * a newer build tells it once too — it offers a reload when it suits.
 */
let told = { session: false, version: false }
function notice(response: Response): void {
  if (typeof window === 'undefined') return
  if ((response.status === 401 || response.status === 419) && !told.session) {
    told.session = true
    window.dispatchEvent(new CustomEvent('venttask:session-expired'))
  }
  const version = response.headers.get('X-Venttask-Version')
  const mine = (window as unknown as { __venttaskVersion?: string }).__venttaskVersion
  if (version && mine && version !== mine && !told.version) {
    told.version = true
    window.dispatchEvent(new CustomEvent('venttask:new-version'))
  }
}

/** Tests only: forget what was already told. */
export function resetNotices(): void {
  told = { session: false, version: false }
}

