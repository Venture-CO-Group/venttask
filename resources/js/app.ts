import '@venture-co-group/design/styles.css'
import '@venture-co-group/ui/style.css'
import '../css/app.css'
import { createApp, h, watch, type DefineComponent } from 'vue'
import { createInertiaApp, router } from '@inertiajs/vue3'
import { createI18n, installI18n, installLocaleSync } from './i18n'
import { installHistoryGate } from './historyGate'
import { keepOfflinePageIn, registerServiceWorker } from './pwa'

// Before Inertia's router adds its own popstate listener (see historyGate.ts).
installHistoryGate()

createInertiaApp({
  title: (title) => (title ? `${title} · ventTask` : 'ventTask'),
  resolve: (name) => {
    const pages = import.meta.glob<DefineComponent>('./pages/**/*.vue', { eager: true })
    const page = pages[`./pages/${name}.vue`]
    if (!page) throw new Error(`Unknown page: ${name}`)
    return page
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
