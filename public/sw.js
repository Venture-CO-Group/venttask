/*
 * ventTask service worker (M5.4) — what makes the app installable and gives it an offline page.
 *
 * It keeps two things only: the build's own hashed files ('/build/', cache-first: a name never
 * changes content) and the data-free '/offline' page. Pages are always fetched from the network
 * (they carry the person's data and their session); without one, the offline page answers. API
 * answers are never touched — the app's offline queue (resources/js/offline) owns writes made
 * offline. Signing out clears the cache, a language change fetches the offline page again (messages
 * from the page).
 *
 * M6.7 E5 — browser notifications. A push arrives empty (nothing about the work passes through the
 * push service); the worker asks ventTask for this browser's lines — the kind of event and, for a
 * workspace-visible project, its name, never a task's title — and shows them. That answer is never
 * cached ('no-store', and the fetch handler below never touches /api). A click focuses an open
 * ventTask tab or opens one.
 */
// v2 (M5.6): drops v1, whose offline page could hold the signed-in shell.
const CACHE = 'venttask-static-v2'
// The offline page and exactly the files it needs, apart (M5 review): never trimmed with the build
// files; replaced whole when the page sends a new language or a new build.
const OFFLINE_CACHE = 'venttask-offline-v1'
const OFFLINE = '/offline'
const BUILD = '/build/'
const MAX_BUILD_FILES = 120

// The offline page in the account's language (the page tells which; fetched again when it
// changes). Fetched without cookies: the server answers the same data-free page to everyone.
const LOCALES = ['en', 'hu', 'de', 'ru', 'es']
async function keepOffline(locale) {
  const language = LOCALES.includes(locale) ? locale : ''
  const response = await fetch(`${OFFLINE}/${language}`.replace(/\/$/, ''), { credentials: 'omit', headers: { Accept: 'text/html' } })
  if (!response.ok) return
  await caches.delete(OFFLINE_CACHE)
  const cache = await caches.open(OFFLINE_CACHE)
  await cache.put(OFFLINE, response)
  await keepOfflineFiles(cache, language)
}

/**
 * Pages and languages are loaded on demand (M5.6), so the offline page's own chunks may never have
 * been fetched online: take them from the build manifest — the app entry, the status page and the
 * language, with everything they import — and keep them too.
 */
async function keepOfflineFiles(cache, language) {
  const answer = await fetch(`${BUILD}manifest.json`, { credentials: 'omit', cache: 'no-store' })
  if (!answer.ok) return
  const manifest = await answer.json()
  const files = new Set()
  const visit = (key) => {
    const chunk = manifest[key]
    if (!chunk || files.has(chunk.file)) return
    files.add(chunk.file)
    for (const css of chunk.css ?? []) files.add(css)
    for (const next of chunk.imports ?? []) visit(next)
  }
  visit('resources/js/app.ts')
  visit('resources/js/pages/Errors/Status.vue')
  if (language && language !== 'en') visit(`lang/${language}/app.json`)
  await Promise.all(
    [...files].map(async (file) => {
      const url = `${BUILD}${file}`
      if (!(await cache.match(url))) await cache.add(new Request(url, { credentials: 'omit' })).catch(() => undefined)
    }),
  )
}

self.addEventListener('install', (event) => {
  event.waitUntil(keepOffline(null).then(() => self.skipWaiting()))
})

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== CACHE && key !== OFFLINE_CACHE).map((key) => caches.delete(key))))
      .then(() => self.clients.claim()),
  )
})

async function trim(cache) {
  const keys = (await cache.keys()).filter((request) => new URL(request.url).pathname.startsWith(BUILD))
  // Oldest first (insertion order): the files of builds long gone leave first.
  await Promise.all(keys.slice(0, Math.max(0, keys.length - MAX_BUILD_FILES)).map((request) => cache.delete(request)))
}

async function buildFile(request) {
  const cache = await caches.open(CACHE)
  const hit = (await cache.match(request)) ?? (await (await caches.open(OFFLINE_CACHE)).match(request))
  if (hit) return hit
  const response = await fetch(request)
  if (response.ok && response.type === 'basic') {
    await cache.put(request, response.clone())
    await trim(cache)
  }
  return response
}

async function page(request) {
  try {
    return await fetch(request)
  } catch {
    const cache = await caches.open(OFFLINE_CACHE)
    return (await cache.match(OFFLINE)) ?? Response.error()
  }
}

self.addEventListener('fetch', (event) => {
  const { request } = event
  if (request.method !== 'GET') return
  const url = new URL(request.url)
  if (url.origin !== self.location.origin) return
  if (url.pathname.startsWith(BUILD)) {
    event.respondWith(buildFile(request))
    return
  }
  // A full page load (not an Inertia visit, which is an XHR with JSON): network, else offline page.
  if (request.mode === 'navigate') event.respondWith(page(request))
})

self.addEventListener('message', (event) => {
  if (event.data === 'venttask:sign-out') event.waitUntil(Promise.all([caches.delete(CACHE), caches.delete(OFFLINE_CACHE)]))
  if (event.data?.type === 'venttask:refresh-offline') event.waitUntil(keepOffline(event.data.locale).catch(() => undefined))
})

// ---- M6.7 E5: Web Push ------------------------------------------------------------------------
const PUSH_LINES = '/api/v1/me/push/lines'

async function deviceHash() {
  const subscription = await self.registration.pushManager.getSubscription()
  if (!subscription) return null
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(subscription.endpoint))
  return [...new Uint8Array(digest)].map((b) => b.toString(16).padStart(2, '0')).join('')
}

async function showPushLines() {
  let lines = []
  try {
    const device = await deviceHash()
    if (device) {
      const response = await fetch(PUSH_LINES, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-Push-Device': device } })
      if (response.ok) lines = (await response.json()).data ?? []
    }
  } catch {
    lines = []
  }
  // A push must show something (userVisibleOnly): signed out or offline, just the app's name — no text of ours to translate.
  if (lines.length === 0) lines = [{ title: 'ventTask', body: '', url: '/app', tag: 'vt-generic' }]
  await Promise.all(
    lines.map((line) =>
      self.registration.showNotification(line.title, { body: line.body, tag: line.tag, icon: '/icons/icon-192.png', badge: '/icons/icon-192.png', data: { url: line.url } }),
    ),
  )
}

self.addEventListener('push', (event) => {
  event.waitUntil(showPushLines())
})

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  const raw = event.notification.data?.url ?? '/app'
  // Only a path of this site (the server gives one): never an outside address.
  const target = new URL(typeof raw === 'string' && raw.startsWith('/') && !raw.startsWith('//') ? raw : '/app', self.location.origin)
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
      const open = windows.find((w) => new URL(w.url).origin === self.location.origin)
      if (open) return open.focus().then((w) => (w ?? open).navigate(target.href)).catch(() => self.clients.openWindow(target.href))
      return self.clients.openWindow(target.href)
    }),
  )
})
