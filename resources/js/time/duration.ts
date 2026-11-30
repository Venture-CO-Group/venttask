/**
 * M6.4 T5 (Figma 142:21718, dev note 1): durations as people type and read them, in five languages.
 * "1h 30m", "90m", "1,5 h", "1:30", "2 óra 15 perc", "1 ч 30 мин", "1.5" (a bare number is hours).
 * Shown through ICU messages (never pieced together): time.duration.* short, time.durationLong.* for
 * screen readers (with plurals, RU one/few/many).
 */

const HOUR_UNITS = ['h', 'hr', 'hrs', 'hour', 'hours', 'ó', 'óra', 'órá', 'std', 'stunde', 'stunden', 'ч', 'час', 'часа', 'часов', 'hora', 'horas']
const MINUTE_UNITS = ['m', 'min', 'mins', 'minute', 'minutes', 'p', 'perc', 'minuten', 'м', 'мин', 'минута', 'минуты', 'минут', 'minuto', 'minutos']

/** The longest duration one entry may have (an estimate may be longer: up to 100 000 minutes). */
export const MAX_ESTIMATE_MINUTES = 100000

/** Whole minutes from what the person typed; null when it is not a duration. */
export function parseDuration(input: string): number | null {
  const text = input.trim().toLocaleLowerCase().replace(/\.(?=\s|$)/g, '')
  if (text === '') return null
  const clock = text.match(/^(\d{1,4}):([0-5]\d)$/)
  if (clock) return Number(clock[1]) * 60 + Number(clock[2])
  if (/^\d+([.,]\d+)?$/.test(text)) return Math.round(Number(text.replace(',', '.')) * 60)

  const part = /(\d+(?:[.,]\d+)?)\s*([\p{L}]+)/gu
  let minutes = 0
  let consumed = ''
  let found = false
  for (const match of text.matchAll(part)) {
    const value = Number(match[1].replace(',', '.'))
    const unit = match[2]
    if (HOUR_UNITS.includes(unit)) minutes += value * 60
    else if (MINUTE_UNITS.includes(unit)) minutes += value
    else return null
    consumed += match[0]
    found = true
  }
  // Nothing but the parts and spaces: "1h 30m", "1 h 30 min".
  if (!found || text.replace(/\s+/g, '') !== consumed.replace(/\s+/g, '')) return null
  return Math.round(minutes)
}

type T = (key: string, values?: Record<string, string | number>) => string

/** "4 h 20 m", "2 h", "45 m" — in the reader's language. */
export function formatDuration(minutes: number, t: T): string {
  const total = Math.max(0, Math.round(minutes))
  const h = Math.floor(total / 60)
  const m = total % 60
  if (h > 0 && m > 0) return t('time.duration.hm', { h, m })
  if (h > 0) return t('time.duration.h', { h })
  return t('time.duration.m', { m })
}

/** The same for a screen reader: "4 hours 20 minutes" with the language's plural forms. */
export function formatDurationLong(minutes: number, t: T): string {
  const total = Math.max(0, Math.round(minutes))
  const h = Math.floor(total / 60)
  const m = total % 60
  if (h > 0 && m > 0) return t('time.durationLong.hm', { h, m })
  if (h > 0) return t('time.durationLong.h', { h })
  return t('time.durationLong.m', { m })
}

/** A running stopwatch: 0:42:13 (hours not padded). */
export function formatClock(seconds: number): string {
  const s = Math.max(0, Math.floor(seconds))
  const h = Math.floor(s / 3600)
  const m = Math.floor((s % 3600) / 60)
  return `${h}:${String(m).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`
}

/** A countdown: 18:02. */
export function formatCountdown(seconds: number): string {
  const s = Math.max(0, Math.ceil(seconds))
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}
