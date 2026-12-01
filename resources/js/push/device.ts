import { idempotencyKey, requestJson } from '@/http'

/**
 * M6.7 E5 (spec 23.7, Figma 136:16693 · 146:25502): this browser's push subscription. The browser's
 * permission prompt only ever follows a click on "Allow" (never on load); the subscription is the
 * person's, per device, and is dropped on sign-out. The push itself carries nothing — the service
 * worker fetches its content-free line (public/sw.js).
 */
export type PushState = 'unsupported' | 'unavailable' | 'default' | 'denied' | 'on'

export interface PushStatus {
  available: boolean
  public_key: string | null
  devices: number
}

export const pushApi = {
  status: () => requestJson<{ data: PushStatus }>('GET', '/api/v1/me/push'),
  save: (subscription: PushSubscriptionJSON) => requestJson<{ data: { device_id: string } }>('PUT', '/api/v1/me/push/subscription', subscription),
  remove: (endpoint: string) => requestJson('DELETE', '/api/v1/me/push/subscription', { endpoint }),
  test: (endpoint: string) => requestJson<{ data: { sent: boolean } }>('POST', '/api/v1/me/push/test', { endpoint }, idempotencyKey()),
}

export function pushSupported(): boolean {
  return typeof window !== 'undefined' && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window
}

/** The worker that takes the pushes: the app's own (production), registered on demand otherwise. */
async function registration(): Promise<ServiceWorkerRegistration> {
  const existing = await navigator.serviceWorker.getRegistration('/')
  if (!existing) await navigator.serviceWorker.register('/sw.js', { scope: '/' })
  return navigator.serviceWorker.ready
}

async function current(): Promise<PushSubscription | null> {
  const reg = await navigator.serviceWorker.getRegistration('/')
  return reg ? reg.pushManager.getSubscription() : null
}

/** Where this browser stands: not possible here, not offered yet, not asked, refused, or on. */
export async function pushState(status: PushStatus): Promise<PushState> {
  if (!pushSupported()) return 'unsupported'
  if (!status.available || !status.public_key) return 'unavailable'
  if (Notification.permission === 'denied') return 'denied'
  if (Notification.permission === 'granted' && (await current())) return 'on'
  return 'default'
}

function keyBytes(base64url: string): Uint8Array<ArrayBuffer> {
  const padded = (base64url + '='.repeat((4 - (base64url.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/')
  const raw = atob(padded)
  const out = new Uint8Array(new ArrayBuffer(raw.length))
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i)
  return out
}

/** After a click on "Allow": the browser asks, then this device subscribes and ventTask keeps it. */
export async function enablePush(publicKey: string): Promise<PushState> {
  const permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission()
  if (permission !== 'granted') return permission === 'denied' ? 'denied' : 'default'
  const reg = await registration()
  const subscription = (await reg.pushManager.getSubscription()) ?? (await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(publicKey) }))
  await pushApi.save(subscription.toJSON())
  return 'on'
}

/** "Send test" on this device. */
export async function testPush(): Promise<boolean> {
  const subscription = await current()
  if (!subscription) return false
  return (await pushApi.test(subscription.endpoint)).data.sent
}

/** A signed-in visit with a live subscription tells ventTask again (refreshed keys, this session's device). */
export async function resyncPush(): Promise<void> {
  if (!pushSupported() || Notification.permission !== 'granted') return
  const subscription = await current()
  if (subscription) await pushApi.save(subscription.toJSON())
}

/** Sign-out: this browser stops taking pushes (the server forgets it too). Never throws. */
export async function dropPush(): Promise<void> {
  try {
    if (!pushSupported()) return
    const subscription = await current()
    if (!subscription) return
    await pushApi.remove(subscription.endpoint).catch(() => undefined)
    await subscription.unsubscribe()
  } catch {
    // nothing to drop here
  }
}

// ---- the My Day opt-in card (Figma 146:25502 dev note 2): once, "Not now" hides it for 30 days ----
const OPT_IN_KEY = 'vt-push-optin:v1'
const THIRTY_DAYS = 30 * 86_400_000

export function optInDismissed(now = Date.now()): boolean {
  try {
    const raw = localStorage.getItem(OPT_IN_KEY)
    if (raw === null) return false
    if (raw === 'done') return true
    return now - Number(raw) < THIRTY_DAYS
  } catch {
    return false
  }
}

/** "Not now" (for 30 days) or done (allowed or refused: never again). */
export function dismissOptIn(done: boolean, now = Date.now()): void {
  try {
    localStorage.setItem(OPT_IN_KEY, done ? 'done' : String(now))
  } catch {
    // no storage: the card may come back next time
  }
}

/**
 * M6.10 (Figma 160:26506): "This device · Chrome on macOS" — the browser and system names from the
 * user agent (product names, not translated); null when they cannot be told.
 */
export function deviceName(ua: string): { browser: string; os: string } | null {
  const browser = /Edg\//.test(ua) ? 'Edge' : /OPR\//.test(ua) ? 'Opera' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : null
  const os = /iPhone|iPad|iPod/.test(ua) ? 'iOS' : /Android/.test(ua) ? 'Android' : /CrOS/.test(ua) ? 'ChromeOS' : /Mac OS X|Macintosh/.test(ua) ? 'macOS' : /Windows/.test(ua) ? 'Windows' : /Linux/.test(ua) ? 'Linux' : null
  return browser && os ? { browser, os } : null
}
