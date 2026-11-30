import { appearance } from '@/settings/appearance'

/** Today as YYYY-MM-DD in the given time zone (the user's, not the browser's). */
export function todayIn(timeZone?: string): string {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date())
  const get = (type: string) => parts.find((p) => p.type === type)?.value ?? ''
  return `${get('year')}-${get('month')}-${get('day')}`
}

/**
 * "Nov 28" / "28. Nov." / "28 нояб." — a plain date never moves with a time zone. With the
 * "ISO" date format (M6.1 Appearance) it is 2026-11-28; "medium" adds the year (Nov 28, 2026).
 */
export function shortDate(iso: string, locale: string): string {
  const day = iso.slice(0, 10)
  if (appearance.dateFormat === 'iso') return day
  const year = appearance.dateFormat === 'medium' ? { year: 'numeric' as const } : {}
  return new Intl.DateTimeFormat(locale, { month: 'short', day: 'numeric', ...year, timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`))
}

/** The offset (ms) of a time zone at an instant: local wall time minus UTC. */
function offsetAt(instant: Date, timeZone: string): number {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit',
  }).formatToParts(instant)
  const get = (type: string) => Number(parts.find((p) => p.type === type)?.value ?? 0)
  return Date.UTC(get('year'), get('month') - 1, get('day'), get('hour'), get('minute'), get('second')) - instant.getTime()
}

/** A wall-clock date and time in the user's zone → the UTC instant (ISO, Z). DST-safe (two passes). */
export function zonedToUtc(date: string, time: string, timeZone = 'UTC'): string {
  const wall = Date.UTC(Number(date.slice(0, 4)), Number(date.slice(5, 7)) - 1, Number(date.slice(8, 10)), Number(time.slice(0, 2)), Number(time.slice(3, 5)))
  let guess = wall - offsetAt(new Date(wall), timeZone)
  guess = wall - offsetAt(new Date(guess), timeZone)
  return new Date(guess).toISOString().replace('.000Z', 'Z')
}

/** A UTC instant → its wall-clock date and time in the user's zone. */
export function utcToZoned(iso: string, timeZone = 'UTC'): { date: string; time: string } {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }).formatToParts(new Date(iso))
  const get = (type: string) => parts.find((p) => p.type === type)?.value ?? ''
  return { date: `${get('year')}-${get('month')}-${get('day')}`, time: `${get('hour')}:${get('minute')}` }
}

/** YYYY-MM-DD plus n days. */
export function addDaysIso(iso: string, days: number): string {
  const d = new Date(`${iso}T00:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}
