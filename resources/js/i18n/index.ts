import { IntlMessageFormat } from 'intl-messageformat'
import { inject, ref, type App, type InjectionKey, type Ref } from 'vue'

export const SUPPORTED_LOCALES = ['en', 'hu', 'de', 'ru', 'es'] as const
export type Locale = (typeof SUPPORTED_LOCALES)[number]
export const FALLBACK_LOCALE: Locale = 'en'

type Messages = Record<string, unknown>
type Values = Record<string, string | number | Date>

const files = import.meta.glob<Messages>('../../../lang/*/*.json', { eager: true, import: 'default' })

const catalog: Record<string, Record<string, string>> = {}

function flatten(input: Messages, prefix = '', out: Record<string, string> = {}): Record<string, string> {
  for (const [key, value] of Object.entries(input)) {
    const path = prefix ? `${prefix}.${key}` : key
    if (value !== null && typeof value === 'object') flatten(value as Messages, path, out)
    else out[path] = String(value)
  }
  return out
}

for (const [path, messages] of Object.entries(files)) {
  const match = path.match(/lang\/([a-z]{2})\/([\w-]+)\.json$/)
  if (!match) continue
  const [, locale, namespace] = match
  const flat = flatten(messages)
  catalog[locale] ??= {}
  for (const [key, value] of Object.entries(flat)) {
    catalog[locale][namespace === 'app' ? key : `${namespace}.${key}`] = value
  }
}

export function isLocale(value: unknown): value is Locale {
  return typeof value === 'string' && (SUPPORTED_LOCALES as readonly string[]).includes(value)
}

export interface I18n {
  locale: Ref<Locale>
  t: (key: string, values?: Values) => string
  setLocale: (next: Locale) => void
}

const formatters = new Map<string, IntlMessageFormat>()

export function createI18n(initial: string | undefined): I18n {
  const locale = ref<Locale>(isLocale(initial) ? initial : FALLBACK_LOCALE)

  const t = (key: string, values?: Values): string => {
    const current = locale.value
    const source = catalog[current]?.[key] ?? catalog[FALLBACK_LOCALE]?.[key]
    if (source === undefined) return key
    const cacheKey = `${current}\u0000${key}`
    let formatter = formatters.get(cacheKey)
    if (!formatter) {
      formatter = new IntlMessageFormat(source, current)
      formatters.set(cacheKey, formatter)
    }
    return String(formatter.format(values))
  }

  const setLocale = (next: Locale) => {
    locale.value = next
    if (typeof document !== 'undefined') document.documentElement.lang = next
  }

  return { locale, t, setLocale }
}

export const I18N_KEY: InjectionKey<I18n> = Symbol('i18n')

export function installI18n(app: App, i18n: I18n): void {
  app.provide(I18N_KEY, i18n)
  app.config.globalProperties.$t = i18n.t
}

export function useI18n(): I18n {
  const i18n = inject(I18N_KEY)
  if (!i18n) throw new Error('i18n is not installed')
  return i18n
}

declare module 'vue' {
  interface ComponentCustomProperties {
    $t: I18n['t']
  }
}
