/**
 * M5.4: the installable app. The service worker (public/sw.js) only runs in a production build —
 * in development Vite serves unhashed files that must never be cached.
 */
export function registerServiceWorker(enabled: boolean = import.meta.env.PROD): void {
  if (!enabled || typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return
  const register = () => {
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {
      // Not installable in this browser (private mode, blocked): the app works the same without.
    })
  }
  if (document.readyState === 'complete') register()
  else window.addEventListener('load', register, { once: true })
}

const OFFLINE_LOCALE_KEY = 'vt-offline-locale:v2'

/** Sign-out: nothing cached stays behind on a shared device (the next sign-in fetches it again). */
export function forgetCachedApp(): void {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return
  navigator.serviceWorker.controller?.postMessage('venttask:sign-out')
  try {
    localStorage.removeItem(OFFLINE_LOCALE_KEY)
  } catch {
    // no storage
  }
}


/**
 * The offline page is kept in the language it was fetched in: when the account's language changes,
 * the worker fetches it again (once per language change, not on every load).
 */
export function keepOfflinePageIn(locale: string): void {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return
  // A new build ships new files for the offline page too: the language AND the build decide.
  const build = (window as unknown as { __venttaskVersion?: string }).__venttaskVersion ?? ''
  const marker = `${locale}|${build}`
  try {
    if (localStorage.getItem(OFFLINE_LOCALE_KEY) === marker) return
  } catch {
    // no storage: refresh every time, it is one small request
  }
  void navigator.serviceWorker.ready
    .then((registration) => {
      registration.active?.postMessage({ type: 'venttask:refresh-offline', locale })
      try {
        localStorage.setItem(OFFLINE_LOCALE_KEY, marker)
      } catch {
        // nothing to remember it in
      }
    })
    .catch(() => {})
}
