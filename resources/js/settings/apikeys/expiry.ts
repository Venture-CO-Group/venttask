/**
 * Figma 167:26622 dev note 2: an expiry of 30, 90 (default), 180 or 365 days, or a custom date —
 * never more than 365 days, never none. Pure functions (Vitest), dates as the browser's local days.
 */
export const EXPIRY_PRESETS = [30, 90, 180, 365] as const
export const DEFAULT_EXPIRY_DAYS = 90
export const MAX_EXPIRY_DAYS = 365
/** A key expiring within this many days is shown with a warning (dev note 1). */
export const WARN_WITHIN_DAYS = 7

const DAY = 86_400_000

/** `YYYY-MM-DD` of a local date. */
export function localDay(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

/** The latest custom day one may pick (365 days from now, local). */
export function maxCustomDay(now: Date): string {
  return localDay(new Date(now.getTime() + MAX_EXPIRY_DAYS * DAY))
}

/** The earliest: tomorrow. */
export function minCustomDay(now: Date): string {
  return localDay(new Date(now.getTime() + DAY))
}

/**
 * What the server receives: a preset is now + N days; a custom day ends at its local 23:59:59, capped
 * a minute inside the 365-day limit. null = the day is outside the allowed range (inline error).
 */
export function expiresAt(choice: number | 'custom', customDay: string | null, now: Date): string | null {
  if (choice !== 'custom') return new Date(now.getTime() + choice * DAY).toISOString()
  if (!customDay || !/^\d{4}-\d{2}-\d{2}$/.test(customDay)) return null
  const [y, m, d] = customDay.split('-').map(Number)
  const end = new Date(y, m - 1, d, 23, 59, 59)
  const limit = now.getTime() + MAX_EXPIRY_DAYS * DAY - 60_000
  if (Number.isNaN(end.getTime()) || end.getTime() <= now.getTime() || customDay > maxCustomDay(now)) return null
  return new Date(Math.min(end.getTime(), limit)).toISOString()
}

/** true when the key is live and expires within WARN_WITHIN_DAYS. */
export function expiresSoon(expires: string, now: Date): boolean {
  const left = new Date(expires).getTime() - now.getTime()
  return left > 0 && left <= WARN_WITHIN_DAYS * DAY
}

/** "3 min ago", "yesterday", "Oct 2" — relative for the last week, a date before (Intl, the reader's language). */
export function lastUsed(iso: string, now: Date, locale: string, timeZone?: string): string {
  const at = new Date(iso)
  const minutes = Math.round((at.getTime() - now.getTime()) / 60_000)
  const rtf = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' })
  if (Math.abs(minutes) < 60) return rtf.format(Math.min(0, minutes), 'minute')
  if (Math.abs(minutes) < 1440) return rtf.format(Math.round(minutes / 60), 'hour')
  if (Math.abs(minutes) < 7 * 1440) return rtf.format(Math.round(minutes / 1440), 'day')
  return new Intl.DateTimeFormat(locale, { month: 'short', day: 'numeric', ...(timeZone ? { timeZone } : {}) }).format(at)
}
