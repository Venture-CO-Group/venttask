import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@venture-co-group/ui'
import { requestJson } from '@/http'
import { createI18n } from '@/i18n'
import { forgetQueue, online, queued, QueuedOffline, setOnline, signInRequired, useQueueOf } from './queue'
import { flush } from './sync'

const i18n = createI18n('en')
const t = (key: string, values?: Record<string, string | number>) => i18n.t(key, values)
const label = { label: { key: 'offline.label.changed', params: { title: 'Hero' } } }
let calls: { method: string; url: string; body: unknown; ifMatch: string | null }[] = []

beforeEach(() => {
  localStorage.clear()
  useQueueOf('')
  useQueueOf('me')
  queued.value = []
  calls = []
  useToast().clear()
  setOnline(true)
})
afterEach(() => vi.unstubAllGlobals())

function serve(answer: (method: string, url: string, body: Record<string, unknown>) => Response) {
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const body = init.body ? JSON.parse(String(init.body)) : {}
    calls.push({ method: init.method ?? 'GET', url, body, ifMatch: (init.headers as Record<string, string>)['If-Match'] ?? null })
    return answer(init.method ?? 'GET', url, body)
  }))
}
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status })

describe('offline queue (M1.5, Figma 121:9510)', () => {
  it('keeps a queueable write on this device when the network is gone, merging edits of one task', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))
    await expect(requestJson('PATCH', '/api/v1/w/a/tasks/T', { title: 'One' }, { 'If-Match': '"1"' }, { ...label, base: { title: 'Hero' } })).rejects.toBeInstanceOf(QueuedOffline)
    expect(online.value).toBe(false)
    // Known offline: the next one does not even try the network.
    await expect(requestJson('PATCH', '/api/v1/w/a/tasks/T', { due_on: '2026-11-27' }, { 'If-Match': '"1"' }, { ...label, base: { due_on: null } })).rejects.toBeInstanceOf(QueuedOffline)
    expect(queued.value).toHaveLength(1)
    expect(queued.value[0]).toMatchObject({ body: { title: 'One', due_on: '2026-11-27' }, base: { title: 'Hero', due_on: null }, headers: { 'If-Match': '"1"' } })
    expect(JSON.parse(localStorage.getItem('vt-offline-queue:me') ?? '[]')).toHaveLength(1)
  })

  it('never queues a write that was not marked for it', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))
    await expect(requestJson('DELETE', '/api/v1/w/a/tasks/T')).rejects.toBeInstanceOf(TypeError)
    expect(queued.value).toHaveLength(0)
  })

  it('sends what waited, in order, says how many, and tells the pages', async () => {
    setOnline(false)
    await requestJson('PUT', '/api/v1/w/a/tasks/T/my-day', {}, {}, label).catch(() => {})
    await requestJson('POST', '/api/v1/w/a/tasks', { title: 'New' }, { 'Idempotency-Key': 'k1' }, label).catch(() => {})
    serve(() => json({ data: {} }))
    const synced = vi.fn()
    window.addEventListener('vt:synced', synced)
    await flush(t, useToast().toast)
    expect(calls.map((c) => c.method)).toEqual(['PUT', 'POST'])
    expect(queued.value).toHaveLength(0)
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'success', title: 'Back online · 2 changes synced' })
    expect(synced).toHaveBeenCalled()
    window.removeEventListener('vt:synced', synced)
  })

  it('keeps their field and puts mine on their version when the task changed meanwhile (409)', async () => {
    setOnline(false)
    await requestJson('PATCH', '/api/v1/w/a/tasks/T', { title: 'Mine', due_on: '2026-11-28' }, { 'If-Match': '"1"' }, { ...label, base: { title: 'Hero', due_on: null } }).catch(() => {})
    serve((method, _url, body) => (calls.length === 1
      ? json({ message: 'x', code: 'version_conflict', current: { id: 'T', title: 'Hero', due_on: '2026-11-27', version: 2 } }, 409)
      : json({ data: { id: 'T', ...body, version: 3 } })))
    await flush(t, useToast().toast)
    expect(calls[1]).toMatchObject({ method: 'PATCH', body: { title: 'Mine' }, ifMatch: '"2"' })
    expect(useToast().toasts[0]).toMatchObject({ variant: 'info', title: 'Someone changed the due date meanwhile', description: 'Your offline edits to the other fields were kept.' })
  })

  it('drops a write the server refuses for good and names it; stops (keeps the rest) while still offline', async () => {
    setOnline(false)
    await requestJson('PATCH', '/api/v1/w/a/tasks/GONE', { title: 'x' }, { 'If-Match': '"1"' }, label).catch(() => {})
    await requestJson('PATCH', '/api/v1/w/a/tasks/T2', { title: 'y' }, { 'If-Match': '"1"' }, label).catch(() => {})
    let first = true
    vi.stubGlobal('fetch', vi.fn(async () => {
      if (first) {
        first = false
        return json({ message: 'x', code: 'not_found' }, 404)
      }
      throw new TypeError('Failed to fetch')
    }))
    await flush(t, useToast().toast)
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error', title: 'Could not sync: Changed “Hero”. It was not saved.' })
    expect(queued.value.map((q) => q.url)).toEqual(['/api/v1/w/a/tasks/T2'])
    expect(online.value).toBe(false)
  })
  it('is one person\'s: someone else signing in on this browser never sends it, and sign-out clears it', async () => {
    setOnline(false)
    await requestJson('PATCH', '/api/v1/w/a/tasks/T', { title: 'Mine' }, { 'If-Match': '"1"' }, label).catch(() => {})
    expect(localStorage.getItem('vt-offline-queue:me')).not.toBeNull()

    useQueueOf('someone-else')
    expect(queued.value).toEqual([])
    // Even a foreign entry that got into the list is never sent.
    queued.value = [{ ...JSON.parse(localStorage.getItem('vt-offline-queue:me')!)[0], owner: 'me' }]
    serve(() => json({ data: {} }))
    await flush(t, useToast().toast)
    expect(calls).toEqual([])

    useQueueOf('me')
    forgetQueue()
    expect(queued.value).toEqual([])
    expect(Object.keys(localStorage).filter((k) => k.startsWith('vt-offline-queue'))).toEqual([])
  })
  it('never calls an edit kept when its second try was refused — it says it was not saved', async () => {
    setOnline(false)
    await requestJson('PATCH', '/api/v1/w/a/tasks/T', { title: 'Mine', due_on: '2026-11-28' }, { 'If-Match': '"1"' }, { ...label, base: { title: 'Hero', due_on: null } }).catch(() => {})
    serve(() => (calls.length === 1
      ? json({ message: 'x', code: 'version_conflict', current: { id: 'T', title: 'Hero', due_on: '2026-11-27', version: 2 } }, 409)
      : json({ message: 'x', code: 'validation_failed', errors: {} }, 422)))
    await flush(t, useToast().toast)
    expect(useToast().toasts.map((x) => x.variant)).toEqual(['error'])
    expect(useToast().toasts[0]?.title).toBe('Your change was not saved: Changed “Hero”.')
    expect(queued.value).toHaveLength(0)
  })

  it('keeps the queue and asks to sign in again when the session ended — without calling it offline', async () => {
    setOnline(false)
    await requestJson('PATCH', '/api/v1/w/a/tasks/T', { title: 'Mine' }, { 'If-Match': '"1"' }, label).catch(() => {})
    setOnline(true)
    serve(() => json({ message: 'Unauthenticated.' }, 401))
    await flush(t, useToast().toast)
    await flush(t, useToast().toast) // asked once, not again and again
    expect(queued.value).toHaveLength(1)
    expect(online.value).toBe(true)
    expect(signInRequired.value).toBe(true)
    expect(useToast().toasts).toHaveLength(1)
    expect(calls).toHaveLength(1)
  })
})
