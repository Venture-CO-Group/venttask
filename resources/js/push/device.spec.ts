import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { deviceName, dismissOptIn, dropPush, enablePush, optInDismissed, pushState } from './device'

/*
 * M6.7 E5: the browser side of push — a test double for the Push API (no browser push service in
 * tests): the permission is asked only on enablePush, the subscription goes to ventTask, sign-out
 * drops it on both sides, the opt-in card's "Not now" lasts 30 days.
 */
const KEY = 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM'
let permission: NotificationPermission
let subscription: { endpoint: string; toJSON: () => unknown; unsubscribe: ReturnType<typeof vi.fn> } | null
let calls: [string, string, unknown][]

function stub(answer: NotificationPermission) {
  permission = 'default'
  subscription = null
  const requestPermission = vi.fn(async () => (permission = answer))
  const Notification = { requestPermission, get permission() { return permission } }
  vi.stubGlobal('Notification', Notification)
  vi.stubGlobal('PushManager', function PushManager() {})
  const pushManager = {
    getSubscription: vi.fn(async () => subscription),
    subscribe: vi.fn(async (options: { applicationServerKey: Uint8Array }) => {
      expect(options.applicationServerKey).toHaveLength(65)
      subscription = { endpoint: 'https://fcm.googleapis.com/fcm/send/x', toJSON: () => ({ endpoint: 'https://fcm.googleapis.com/fcm/send/x', keys: { p256dh: 'p', auth: 'a' } }), unsubscribe: vi.fn(async () => true) }
      return subscription
    }),
  }
  const registration = { pushManager }
  Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistration: vi.fn(async () => registration), register: vi.fn(), ready: Promise.resolve(registration) } })
  return { requestPermission, pushManager }
}

beforeEach(() => {
  calls = []
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push([init.method ?? 'GET', url, init.body ? JSON.parse(String(init.body)) : null])
    return new Response(init.method === 'DELETE' ? null : JSON.stringify({ data: { device_id: 'D' } }), { status: init.method === 'DELETE' ? 204 : 200 })
  }))
})
afterEach(() => {
  vi.unstubAllGlobals()
  Reflect.deleteProperty(navigator, 'serviceWorker')
  localStorage.clear()
})

describe('push on this device — M6.7 E5', () => {
  it('asks the browser only on Allow, then hands the subscription to ventTask', async () => {
    const { requestPermission, pushManager } = stub('granted')
    expect(await pushState({ available: true, public_key: KEY, devices: 0 })).toBe('default')
    expect(requestPermission).not.toHaveBeenCalled()

    expect(await enablePush(KEY)).toBe('on')
    expect(pushManager.subscribe).toHaveBeenCalledWith(expect.objectContaining({ userVisibleOnly: true }))
    expect(calls).toEqual([['PUT', '/api/v1/me/push/subscription', { endpoint: 'https://fcm.googleapis.com/fcm/send/x', keys: { p256dh: 'p', auth: 'a' } }]])
    expect(await pushState({ available: true, public_key: KEY, devices: 1 })).toBe('on')
  })

  it('stays off when refused, and says so', async () => {
    stub('denied')
    expect(await enablePush(KEY)).toBe('denied')
    expect(calls).toEqual([])
    expect(await pushState({ available: true, public_key: KEY, devices: 0 })).toBe('denied')
  })

  it('is not offered without a key or without the Push API', async () => {
    stub('default')
    expect(await pushState({ available: false, public_key: null, devices: 0 })).toBe('unavailable')
    vi.unstubAllGlobals()
    Reflect.deleteProperty(navigator, 'serviceWorker')
    expect(await pushState({ available: true, public_key: KEY, devices: 0 })).toBe('unsupported')
  })

  it('drops the subscription on both sides at sign-out', async () => {
    stub('granted')
    await enablePush(KEY)
    const sub = subscription!
    await dropPush()
    expect(calls.at(-1)).toEqual(['DELETE', '/api/v1/me/push/subscription', { endpoint: 'https://fcm.googleapis.com/fcm/send/x' }])
    expect(sub.unsubscribe).toHaveBeenCalled()
  })

  it('hides the opt-in card for 30 days after "Not now", for good after a choice', () => {
    const now = Date.UTC(2026, 10, 30)
    expect(optInDismissed(now)).toBe(false)
    dismissOptIn(false, now)
    expect(optInDismissed(now + 29 * 86_400_000)).toBe(true)
    expect(optInDismissed(now + 31 * 86_400_000)).toBe(false)
    dismissOptIn(true, now)
    expect(optInDismissed(now + 365 * 86_400_000)).toBe(true)
  })
})

describe('deviceName — M6.10 (Figma 160:26506 "This device · Chrome on macOS")', () => {
  it('names the browser and the system, or nothing when it cannot tell', () => {
    expect(deviceName('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')).toEqual({ browser: 'Chrome', os: 'macOS' })
    expect(deviceName('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0')).toEqual({ browser: 'Edge', os: 'Windows' })
    expect(deviceName('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1')).toEqual({ browser: 'Safari', os: 'iOS' })
    expect(deviceName('curl/8.0')).toBeNull()
  })
})
