import { IntlMessageFormat } from 'intl-messageformat'
import { inject, ref, type App, type InjectionKey, type Ref } from 'vue'

export const SUPPORTED_LOCALES = ['en', 'hu', 'de', 'ru', 'es'] as const
export type Locale = (typeof SUPPORTED_LOCALES)[number]
export const FALLBACK_LOCALE: Locale = 'en'

type Messages = Record<string, unknown>
type Values = Record<string, string | number | Date>

// English is the base every page needs (and the fallback for a missing key); the other languages
// are their own chunks, loaded before the first render in that language (M5.6, spec 19: LCP).
const base = import.meta.glob<Messages>('../../../lang/en/app.json', { eager: true, import: 'default' })
// Only the UI's catalogue: landing.json is the server-rendered landing's (not shipped to the app).
const others = import.meta.glob<Messages>(['../../../lang/*/app.json', '!../../../lang/en/app.json'], { import: 'default' })

const catalog: Record<string, Record<string, string>> = {}

function flatten(input: Messages, prefix = '', out: Record<string, string> = {}): Record<string, string> {
  for (const [key, value] of Object.entries(input)) {
    const path = prefix ? `${prefix}.${key}` : key
    if (value !== null && typeof value === 'object') flatten(value as Messages, path, out)
    else out[path] = String(value)
  }
  return out
}

function add(path: string, messages: Messages): void {
  const match = path.match(/lang\/([a-z]{2})\/([\w-]+)\.json$/)
  if (!match) return
  const [, locale, namespace] = match
  catalog[locale] ??= {}
  for (const [key, value] of Object.entries(flatten(messages))) {
    catalog[locale][namespace === 'app' ? key : `${namespace}.${key}`] = value
  }
}

for (const [path, messages] of Object.entries(base)) add(path, messages)

const loading = new Map<string, Promise<void>>()
/** Makes a language's messages available; resolves at once for English or one already loaded. */
export function loadLocale(locale: string): Promise<void> {
  if (!isLocale(locale) || locale === FALLBACK_LOCALE) return Promise.resolve()
  let pending = loading.get(locale)
  if (!pending) {
    const files = Object.entries(others).filter(([path]) => path.includes(`/lang/${locale}/`))
    pending = Promise.all(files.map(async ([path, load]) => add(path, await load()))).then(() => undefined)
    // A failed load (network) is not remembered: the next call tries again (M5 review).
    pending.catch(() => loading.delete(locale))
    loading.set(locale, pending)
  }
  return pending
}

// M6.6: a screen's own messages (lang/*/formeditor.json, proofing.json) — loaded with its chunk,
// never with the app's first page (the bundle budget), every language at once (a switch needs no wait).
// M6.7: the notification settings and the push opt-in (lang/*/notifsettings.json).
// M6.8: Settings · Integrations (lang/*/integrations.json). M6.9: "Ask ventTask" (lang/*/assistant.json).
// M6.10: the icon & colour picker's emoji, glyph and colour names (lang/*/iconpicker.json), the folder
// dialog (lang/*/folders.json); the inline approval decision in My Day and the Inbox, and the row after
// the decision (lang/*/approvals.json). Part 4: time tracking's entries, CSV, Pomodoro settings, the
// timer elsewhere and the phone pill (lang/*/timetrack.json); the template manager, Duplicate project…
// and Export… (lang/*/projectops.json). Part 5: Messages' and Docs' Figma states — post menus, files,
// reactions, the doc toolbar, tree menu, Move to…, history and compare (lang/*/msgdocs.json). M7.9: the
// project's Share dialog — the read-only public board link (lang/*/boardlink.json).
// M7.6: Workspace settings → API keys (lang/*/apikeys.json). M7.7: Settings · Webhooks (lang/*/webhooks.json). M7.5: the Timeline's words (lang/*/timeline.json).
// M7.8: project automations (lang/*/automations.json). M5.1: Settings · Billing (lang/*/billing.json).
const namespaces = import.meta.glob<Messages>(
  ['../../../lang/*/formeditor.json', '../../../lang/*/proofing.json', '../../../lang/*/notifsettings.json', '../../../lang/*/integrations.json', '../../../lang/*/assistant.json', '../../../lang/*/iconpicker.json', '../../../lang/*/folders.json', '../../../lang/*/approvals.json', '../../../lang/*/timetrack.json', '../../../lang/*/projectops.json', '../../../lang/*/msgdocs.json', '../../../lang/*/boardlink.json', '../../../lang/*/apikeys.json', '../../../lang/*/claudelink.json', '../../../lang/*/table.json', '../../../lang/*/webhooks.json', '../../../lang/*/timeline.json', '../../../lang/*/automations.json', '../../../lang/*/billing.json'],
  { import: 'default' },
)
const loadingNamespaces = new Map<string, Promise<void>>()
/** Makes a lazy namespace (`formeditor`, `proofing`) available; its keys are `{namespace}.{key}`. */
export function loadNamespace(namespace: 'formeditor' | 'proofing' | 'notifsettings' | 'integrations' | 'assistant' | 'iconpicker' | 'folders' | 'approvals' | 'timetrack' | 'projectops' | 'msgdocs' | 'boardlink' | 'apikeys' | 'claudelink' | 'table' | 'webhooks' | 'timeline' | 'automations' | 'billing'): Promise<void> {
  let pending = loadingNamespaces.get(namespace)
  if (!pending) {
    const files = Object.entries(namespaces).filter(([path]) => path.endsWith(`/${namespace}.json`))
    pending = Promise.all(files.map(async ([path, load]) => add(path, await load()))).then(() => undefined)
    pending.catch(() => loadingNamespaces.delete(namespace))
    loadingNamespaces.set(namespace, pending)
  }
  return pending
}

export function isLocale(value: unknown): value is Locale {
  return typeof value === 'string' && (SUPPORTED_LOCALES as readonly string[]).includes(value)
}

/** ?locale=xx (outside production): English, accented, bracketed and padded ~30% — catches literals and truncation. */
export const PSEUDO_LOCALE = 'xx'
export type DisplayLocale = Locale | typeof PSEUDO_LOCALE

const ACCENTED: Record<string, string> = {
  a: 'á', b: 'ƀ', c: 'ç', d: 'ð', e: 'é', f: 'ƒ', g: 'ĝ', h: 'ĥ', i: 'í', j: 'ĵ', k: 'ķ', l: 'ĺ', m: 'ɱ',
  n: 'ñ', o: 'ö', p: 'þ', r: 'ŕ', s: 'š', t: 'ţ', u: 'ü', w: 'ŵ', y: 'ý', z: 'ž',
  A: 'Á', C: 'Ç', D: 'Ð', E: 'É', G: 'Ĝ', H: 'Ĥ', I: 'Í', L: 'Ĺ', M: 'Ṁ', N: 'Ñ', O: 'Ö', R: 'Ŕ', S: 'Š', T: 'Ţ',
  U: 'Ü', W: 'Ŵ', Y: 'Ý', Z: 'Ž',
}

/** Accents the literal text of an ICU message, leaving {arguments} and plural syntax intact. */
function pseudoMessage(source: string): string {
  let depth = 0
  let out = ''
  for (const ch of source) {
    if (ch === '{') depth++
    if (ch === '}') depth--
    // Inside plural/select bodies (depth 2, 4 …) the text is literal again; at odd depths it is syntax.
    out += depth % 2 === 0 ? (ACCENTED[ch] ?? ch) : ch
  }
  return out
}

function pseudoFrame(text: string): string {
  const padding = '·'.repeat(Math.max(1, Math.ceil(text.length * 0.3)))
  return `⟦${text}${padding}⟧`
}

export interface I18n {
  locale: Ref<DisplayLocale>
  t: (key: string, values?: Values) => string
  setLocale: (next: DisplayLocale) => void
}

const formatters = new Map<string, IntlMessageFormat>()

export function createI18n(initial: string | undefined): I18n {
  const locale = ref<DisplayLocale>(isLocale(initial) || initial === PSEUDO_LOCALE ? initial : FALLBACK_LOCALE)

  const t = (key: string, values?: Values): string => {
    const current = locale.value
    const pseudo = current === PSEUDO_LOCALE
    const language: Locale = pseudo ? FALLBACK_LOCALE : current
    const raw = catalog[language]?.[key] ?? catalog[FALLBACK_LOCALE]?.[key]
    if (raw === undefined) return pseudo ? pseudoFrame(key) : key
    const cacheKey = `${current}\u0000${key}`
    let formatter = formatters.get(cacheKey)
    if (!formatter) {
      formatter = new IntlMessageFormat(pseudo ? pseudoMessage(raw) : raw, language)
      formatters.set(cacheKey, formatter)
    }
    const text = String(formatter.format(values))
    return pseudo ? pseudoFrame(text) : text
  }

  const setLocale = (next: DisplayLocale) => {
    locale.value = next
    if (typeof document !== 'undefined') document.documentElement.lang = next
  }

  return { locale, t, setLocale }
}

/** Inertia sends the account language with every page; switching it needs no reload. */
export function syncLocaleFromPage(i18n: I18n, page: { props: Record<string, unknown> }): Promise<void> {
  const next = page.props.locale
  if (!(isLocale(next) || next === PSEUDO_LOCALE) || next === i18n.locale.value) return Promise.resolve()
  // The new language's messages first, then the switch: no flash of English in between.
  return loadLocale(next).then(() => i18n.setLocale(next))
}

interface PageEventRouter {
  on(event: 'success', callback: (event: { detail: { page: { props: Record<string, unknown> } } }) => void): unknown
}

/**
 * Follows the account language on every completed visit. `success` (not `navigate`): a language
 * switch redirects back to the same URL, which Inertia treats as a replace and does not announce
 * as a navigation; history (back/forward) restores are not visits, so a stale cached page cannot
 * switch the language back.
 */
export function installLocaleSync(router: PageEventRouter, i18n: I18n): void {
  router.on('success', (event) => syncLocaleFromPage(i18n, event.detail.page))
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
