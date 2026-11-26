import { describe, expect, it } from 'vitest'
import { createFormatter, defaultWeekStart } from './format'

const instant = new Date(Date.UTC(2026, 10, 26, 14, 5, 0)) // 26 Nov 2026 14:05 UTC

describe('locale-aware formatting (Intl)', () => {
  it.each([
    ['en', '11/26/2026'],
    ['hu', '2026. 11. 26.'],
    ['de', '26.11.2026'],
    ['ru', '26.11.2026'],
    ['es', '26/11/2026'],
  ])('formats a short date in %s', (locale, expected) => {
    expect(createFormatter(locale, { timeZone: 'UTC' }).date(instant)).toBe(expected)
  })

  it.each([
    ['en', '1,234,567.5'],
    ['de', '1.234.567,5'],
    ['es', '1.234.567,5'],
  ])('formats numbers in %s', (locale, expected) => {
    expect(createFormatter(locale).number(1234567.5)).toBe(expected)
  })

  it('separates digit groups the Hungarian and Russian way', () => {
    // CLDR uses a (narrow) no-break space; compare on the digits and decimal separator.
    expect(createFormatter('hu').number(1234567.5).replace(/\s/g, ' ')).toBe('1 234 567,5')
    expect(createFormatter('ru').number(1234567.5).replace(/\s/g, ' ')).toBe('1 234 567,5')
  })

  it.each([
    ['en', 'in 3 days', 'tomorrow'],
    ['hu', '3 nap múlva', 'holnap'],
    ['de', 'in 3 Tagen', 'morgen'],
    ['ru', 'через 3 дня', 'завтра'],
    ['es', 'dentro de 3 días', 'mañana'],
  ])('formats relative time in %s, with words for the near days', (locale, inThreeDays, tomorrow) => {
    expect(createFormatter(locale).relative(3, 'day')).toBe(inThreeDays)
    expect(createFormatter(locale).relative(1, 'day')).toBe(tomorrow)
  })

  it('uses 24-hour time by default, 12-hour only for English', () => {
    expect(createFormatter('de', { timeZone: 'UTC' }).time(instant)).toBe('14:05')
    expect(createFormatter('hu', { timeZone: 'UTC' }).time(instant)).toBe('14:05')
    expect(createFormatter('en', { timeZone: 'UTC' }).time(instant)).toBe('2:05 PM')
  })

  it('shows times in the account time zone', () => {
    expect(createFormatter('hu', { timeZone: 'Europe/Budapest' }).time(instant)).toBe('15:05')
    expect(createFormatter('es', { timeZone: 'America/Mexico_City' }).time(instant)).toBe('8:05')
  })

  it('starts the week on Sunday for English and Monday for the others, unless overridden', () => {
    expect(defaultWeekStart('en')).toBe(0)
    for (const locale of ['hu', 'de', 'ru', 'es']) expect(defaultWeekStart(locale)).toBe(1)

    expect(createFormatter('hu').weekStart).toBe(1)
    expect(createFormatter('hu', { weekStart: 0 }).weekStart).toBe(0)
    expect(createFormatter('en', { weekStart: 1 }).weekStart).toBe(1)
    expect(createFormatter('en', { weekStart: null }).weekStart).toBe(0)
  })
})
