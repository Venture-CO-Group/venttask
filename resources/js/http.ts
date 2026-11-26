/** A non-2xx answer from our own API, with its `{ message, errors, code }` body when there is one. */
export class HttpError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string | null,
  ) {
    super(`HTTP ${status}${code ? ` (${code})` : ''}`)
  }
}

function xsrfToken(): string {
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
  return match ? decodeURIComponent(match[1]) : ''
}

/** POST to a same-origin JSON endpoint with the session and CSRF token; throws HttpError on non-2xx. */
export async function postJson<T = unknown>(url: string, body?: unknown): Promise<T> {
  // Same-origin paths only: the CSRF token must never travel to another origin.
  if (!url.startsWith('/') || url.startsWith('//')) throw new Error(`postJson: not a same-origin path: ${url}`)
  const response = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-XSRF-TOKEN': xsrfToken(),
    },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  const payload = await response.json().catch(() => null)
  if (!response.ok) {
    const code = payload && typeof payload === 'object' && typeof payload.code === 'string' ? payload.code : null
    throw new HttpError(response.status, code)
  }
  return payload as T
}
