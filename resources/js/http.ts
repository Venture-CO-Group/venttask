/** A non-2xx answer from our own API, with its `{ message, errors, code }` body when there is one. */
export class HttpError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string | null,
    public readonly body: Record<string, unknown> | null = null,
  ) {
    super(`HTTP ${status}${code ? ` (${code})` : ''}`)
  }
}

function xsrfToken(): string {
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
  return match ? decodeURIComponent(match[1]) : ''
}

type Method = 'GET' | 'POST' | 'PATCH' | 'PUT' | 'DELETE'

/**
 * A same-origin JSON request with the session and CSRF token; throws HttpError on non-2xx.
 * Same-origin paths only: the CSRF token must never travel to another origin.
 */
export async function requestJson<T = unknown>(method: Method, url: string, body?: unknown, headers: Record<string, string> = {}): Promise<T> {
  if (!url.startsWith('/') || url.startsWith('//')) throw new Error(`requestJson: not a same-origin path: ${url}`)
  const response = await fetch(url, {
    method,
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...(method === 'GET' ? {} : { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrfToken() }),
      ...headers,
    },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  const payload = response.status === 204 ? null : await response.json().catch(() => null)
  if (!response.ok) {
    const record = payload && typeof payload === 'object' ? (payload as Record<string, unknown>) : null
    throw new HttpError(response.status, typeof record?.code === 'string' ? record.code : null, record)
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
