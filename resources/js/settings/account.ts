import { requestJson } from '@/http'
import { loadLocale, type I18n, type Locale } from '@/i18n'

/**
 * The account's language, time zone and week start (spec 13.6; M6.1: also sent to ventSSO when it can
 * take them). Saved with a JSON PATCH and applied in place — the open page is not re-requested, so a
 * modal opened over it stays where it is; the next visit brings the same values from the server.
 */
interface PageLike {
  props: Record<string, unknown>
}

export async function switchLanguage(i18n: I18n, page: PageLike, locale: Locale): Promise<void> {
  const previous = i18n.locale.value
  // The new language's messages first, then the switch: no flash of English in between.
  await loadLocale(locale)
  i18n.setLocale(locale)
  page.props.locale = locale
  try {
    await requestJson('PATCH', '/me/profile', { locale })
  } catch (error) {
    i18n.setLocale(previous) // back, and the caller says so
    page.props.locale = previous
    throw error
  }
}

export async function saveRegional(page: PageLike, change: { timezone?: string; week_start?: 0 | 1 | null }): Promise<void> {
  const before = page.props.preferences as Record<string, unknown> | null
  const next = { ...(before ?? {}) }
  if (change.timezone !== undefined) next.timezone = change.timezone
  if (change.week_start !== undefined) next.weekStart = change.week_start
  page.props.preferences = next
  try {
    await requestJson('PATCH', '/me/profile', change)
  } catch (error) {
    page.props.preferences = before
    throw error
  }
}
