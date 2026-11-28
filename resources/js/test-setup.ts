import { loadLocale, SUPPORTED_LOCALES } from './i18n'

// Specs render in any of the five languages synchronously: load every catalog up front.
await Promise.all(SUPPORTED_LOCALES.map((locale) => loadLocale(locale)))
