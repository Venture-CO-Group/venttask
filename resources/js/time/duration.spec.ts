import { describe, expect, it } from 'vitest'
import { createI18n, loadLocale } from '@/i18n'
import { formatClock, formatCountdown, formatDuration, formatDurationLong, parseDuration } from './duration'

/** M6.4 T5 (dev note 1): "1h 30m", "90m", "1,5 h" — and the units of all five languages. */
describe('parseDuration', () => {
  it.each([
    ['1h 30m', 90], ['90m', 90], ['1,5 h', 90], ['1.5h', 90], ['1:30', 90], ['2', 120], ['0,25', 15],
    ['6 h', 360], ['45 min', 45], ['2 óra 15 perc', 135], ['1 ó 30 p', 90], ['1 Std. 30 Min.', 90], ['3 Stunden', 180],
    ['1 ч 30 мин', 90], ['2 часа', 120], ['1 hora 30 minutos', 90], ['1 h 30 min', 90], ['  4h  ', 240],
  ])('%s → %i minutes', (input, minutes) => {
    expect(parseDuration(input)).toBe(minutes)
  })

  it.each(['', 'soon', '1x', '1h banana', 'h', '-2h', '1:75'])('refuses %j', (input) => {
    expect(parseDuration(input)).toBeNull()
  })
})

describe('formatDuration', () => {
  it('reads like the design in every language, never pieced together', async () => {
    for (const locale of ['en', 'hu', 'de', 'ru', 'es'] as const) await loadLocale(locale)
    const show = (locale: 'en' | 'hu' | 'de' | 'ru' | 'es', minutes: number) => formatDuration(minutes, createI18n(locale).t)
    expect([show('en', 260), show('en', 120), show('en', 45)]).toEqual(['4 h 20 m', '2 h', '45 m'])
    expect(show('hu', 260)).toBe('4 ó 20 p')
    expect(show('de', 260)).toBe('4 Std. 20 Min.')
    expect(show('ru', 260)).toBe('4 ч 20 мин')
    expect(show('es', 100)).toBe('1 h 40 min')
  })

  it('says it with the plural forms for a screen reader — Russian one / few / many', async () => {
    await loadLocale('ru')
    const ru = createI18n('ru').t
    expect(formatDurationLong(61, ru)).toBe('1 час 1 минута')
    expect(formatDurationLong(3 * 60 + 2, ru)).toBe('3 часа 2 минуты')
    expect(formatDurationLong(5 * 60 + 11, ru)).toBe('5 часов 11 минут')
    expect(formatDurationLong(21, ru)).toBe('21 минута')
    expect(formatDurationLong(120, createI18n('en').t)).toBe('2 hours')
  })
})

describe('clocks', () => {
  it('shows a running stopwatch and a countdown', () => {
    expect(formatClock(42 * 60 + 13)).toBe('0:42:13')
    expect(formatClock(3 * 3600 + 5)).toBe('3:00:05')
    expect(formatCountdown(18 * 60 + 2)).toBe('18:02')
    expect(formatCountdown(0.4)).toBe('0:01')
  })
})
