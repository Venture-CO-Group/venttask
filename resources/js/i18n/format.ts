/**
 * Date, time, number and relative-time formatting in the account's language and time zone
 * (spec 13.6). Everything goes through Intl; nothing is assembled from string pieces.
 */
export type WeekStart = 0 | 1 // 0 = Sunday, 1 = Monday

export interface FormatOptions {
  timeZone?: string
  /** The account's override; null/undefined = the language default. */
  weekStart?: WeekStart | null
}

export interface Formatter {
  readonly locale: string
  readonly weekStart: WeekStart
  date(value: Date): string
  time(value: Date): string
  number(value: number): string
  relative(value: number, unit: Intl.RelativeTimeFormatUnit): string
}

/** Language default: Sunday for English (en-US), Monday for hu, de, ru, es. */
export function defaultWeekStart(locale: string): WeekStart {
  return locale === 'en' ? 0 : 1
}

/** en → en-US conventions (12-hour clock offered there); the rest use the language's CLDR defaults. */
function intlLocale(locale: string): string {
  return locale === 'en' ? 'en-US' : locale
}

export function createFormatter(locale: string, options: FormatOptions = {}): Formatter {
  const tag = intlLocale(locale)
  const timeZone = options.timeZone
  const dateFormat = new Intl.DateTimeFormat(tag, { dateStyle: 'short', timeZone })
  const dateFormatFourDigitYear = new Intl.DateTimeFormat(tag, { year: 'numeric', month: '2-digit', day: '2-digit', timeZone })
  const timeFormat = new Intl.DateTimeFormat(tag, { hour: 'numeric', minute: '2-digit', hour12: locale === 'en', timeZone })
  const numberFormat = new Intl.NumberFormat(tag)
  const relativeFormat = new Intl.RelativeTimeFormat(tag, { numeric: 'auto' })

  return {
    locale,
    weekStart: options.weekStart ?? defaultWeekStart(locale),
    // A four-digit year everywhere; the short style alone would give "11/26/26" in English.
    date: (value) => (dateFormat.resolvedOptions().locale ? dateFormatFourDigitYear.format(value) : ''),
    time: (value) => timeFormat.format(value),
    number: (value) => numberFormat.format(value),
    relative: (value, unit) => relativeFormat.format(value, unit),
  }
}
