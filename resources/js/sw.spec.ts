import { readFileSync } from 'node:fs'
import { describe, expect, it, vi } from 'vitest'

/*
 * M6.7 E5: the service worker's push side (public/sw.js). An empty push makes it fetch this browser's
 * lines (no-store, its device hash) and show them; a click opens only a path of this site.
 */
type Listener = (event: { waitUntil: (p: Promise<unknown>) => void; [k: string]: unknown }) => void

function worker(fetchAnswer: () => Promise<Response>) {
  const listeners: Record<string, Listener> = {}
  const shown: [string, NotificationOptions][] = []
  const opened: string[] = []
  const self = {
    location: { origin: 'https://task.example' },
    addEventListener: (type: string, fn: Listener) => (listeners[type] = fn),
    registration: {
      pushManager: { getSubscription: async () => ({ endpoint: 'https://fcm.googleapis.com/fcm/send/x' }) },
      showNotification: async (title: string, options: NotificationOptions) => void shown.push([title, options]),
    },
    clients: { matchAll: async () => [], openWindow: async (url: string) => void opened.push(url), claim: async () => undefined },
    skipWaiting: async () => undefined,
  }
  const fetchMock = vi.fn(fetchAnswer)
  new Function('self', 'fetch', 'caches', readFileSync('public/sw.js', 'utf8'))(self, fetchMock, {})
  const fire = async (type: string, extra: Record<string, unknown> = {}) => {
    let pending: Promise<unknown> = Promise.resolve()
    listeners[type]!({ waitUntil: (p) => (pending = p), ...extra })
    await pending
  }
  return { fire, shown, opened, fetchMock }
}

describe('service worker push — M6.7 E5', () => {
  it('fetches the lines with no-store and its device hash, and shows them', async () => {
    const w = worker(async () => new Response(JSON.stringify({ data: [{ title: 'New mention in Launch', body: 'Open to read', url: '/w/a?task=1', tag: 'vt-1' }] })))
    await w.fire('push')
    const [url, init] = w.fetchMock.mock.calls[0] as unknown as [string, RequestInit & { headers: Record<string, string> }]
    expect(url).toBe('/api/v1/me/push/lines')
    expect(init.cache).toBe('no-store')
    expect(init.headers['X-Push-Device']).toMatch(/^[0-9a-f]{64}$/)
    expect(w.shown).toEqual([['New mention in Launch', expect.objectContaining({ body: 'Open to read', tag: 'vt-1', data: { url: '/w/a?task=1' } })]])
  })

  it('still shows the app\'s name when the lines cannot be fetched', async () => {
    const w = worker(async () => new Response('', { status: 401 }))
    await w.fire('push')
    expect(w.shown[0]![0]).toBe('ventTask')
  })

  it('opens only a path of this site on a click', async () => {
    const w = worker(async () => new Response('{}'))
    const close = vi.fn()
    await w.fire('notificationclick', { notification: { close, data: { url: 'https://evil.example/x' } } })
    await w.fire('notificationclick', { notification: { close, data: { url: '/w/a/inbox' } } })
    expect(w.opened).toEqual(['https://task.example/app', 'https://task.example/w/a/inbox'])
  })
})
