/*
 * ventTask service worker (M5.4) — what makes the app installable and gives it an offline page.
 *
 * It keeps two things only: the build's own hashed files ('/build/', cache-first: a name never
 * changes content) and the data-free '/offline' page. Pages are always fetched from the network
 * (they carry the person's data and their session); without one, the offline page answers. API
 * answers are never touched — the app's offline queue (resources/js/offline) owns writes made
 * offline. Signing out clears the cache, a language change fetches the offline page again (messages
 * from the page).
 */
const CACHE = 'venttask-static-v1'
const OFFLINE = '/offline'
const BUILD = '/build/'
const MAX_BUILD_FILES = 120

// The offline page in the account's current language (fetched again when it changes).
const keepOffline = () => caches.open(CACHE).then((cache) => cache.add(new Request(OFFLINE, { credentials: 'same-origin', headers: { Accept: 'text/html' } })))

self.addEventListener('install', (event) => {
  event.waitUntil(keepOffline().then(() => self.skipWaiting()))
})

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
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
  const hit = await cache.match(request)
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
    const cache = await caches.open(CACHE)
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
  if (event.data === 'venttask:sign-out') event.waitUntil(caches.delete(CACHE))
  if (event.data === 'venttask:refresh-offline') event.waitUntil(keepOffline().catch(() => undefined))
})
