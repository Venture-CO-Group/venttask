import '@venture-co-group/design/styles.css'
import '@venture-co-group/ui/style.css'
import '../css/app.css'
import { createApp, h, type DefineComponent } from 'vue'
import { createInertiaApp } from '@inertiajs/vue3'
import { createI18n, installI18n } from './i18n'

createInertiaApp({
  title: (title) => (title ? `${title} · ventTask` : 'ventTask'),
  resolve: (name) => {
    const pages = import.meta.glob<DefineComponent>('./pages/**/*.vue', { eager: true })
    const page = pages[`./pages/${name}.vue`]
    if (!page) throw new Error(`Unknown page: ${name}`)
    return page
  },
  setup({ el, App, props, plugin }) {
    const locale = (props.initialPage.props as { locale?: string }).locale
    const app = createApp({ render: () => h(App, props) })
    installI18n(app, createI18n(locale ?? document.documentElement.lang))
    app.use(plugin).mount(el)
  },
  progress: { color: '#FFE14D' },
})
