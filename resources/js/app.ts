import '@venture-co-group/design/styles.css'
import '@venture-co-group/ui/style.css'
import '../css/app.css'
import { createApp, h, watch, type DefineComponent } from 'vue'
import { createInertiaApp, router } from '@inertiajs/vue3'
import { createI18n, installI18n, installLocaleSync, loadLocale } from './i18n'
import { installHistoryGate } from './historyGate'
import { keepOfflinePageIn, registerServiceWorker } from './pwa'

// Before Inertia's router adds its own popstate listener (see historyGate.ts).
installHistoryGate()

// The page's language is loaded before the first render (English ships with the app): the
// account language Inertia sends with the page, else the document's.
function initialLocale(): string {
  const json = document.querySelector('script[data-page="app"]')?.textContent ?? document.getElementById('app')?.dataset.page
  try {
    const locale = json ? (JSON.parse(json) as { props?: { locale?: unknown } }).props?.locale : undefined
    if (typeof locale === 'string') return locale
  } catch {
    // unreadable page data: the document's language below
  }
  return document.documentElement.lang
}
// Without the language's chunk the page still starts, in English (better than an empty page).
await loadLocale(initialLocale()).catch(() => undefined)

createInertiaApp({
  title: (title) => (title ? `${title} · ventTask` : 'ventTask'),
  // M5.6 (spec 19, LCP): each page is its own chunk — the first visit loads only what it shows.
  resolve: async (name) => {
    const pages = import.meta.glob<{ default: DefineComponent }>('./pages/**/*.vue')
    const page = pages[`./pages/${name}.vue`]
    if (!page) throw new Error(`Unknown page: ${name}`)
    return (await page()).default
  },
  setup({ el, App, props, plugin }) {
    // M5.5: the build this tab runs; a JSON answer from a newer one offers a reload (http.ts).
    ;(window as unknown as { __venttaskVersion?: string }).__venttaskVersion = props.initialPage.version ?? undefined
    const locale = (props.initialPage.props as { locale?: string }).locale
    const app = createApp({ render: () => h(App, props) })
    const i18n = createI18n(locale ?? document.documentElement.lang)
    installI18n(app, i18n)
    // A language switch (PATCH /me/profile) takes effect on the next page visit, without reload.
    installLocaleSync(router, i18n)
    app.use(plugin).mount(el)
    registerServiceWorker()
    if (import.meta.env.PROD) watch(i18n.locale, keepOfflinePageIn, { immediate: true })
  },
  progress: { color: '#FFE14D' },
})
