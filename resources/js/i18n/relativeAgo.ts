/**
 * "5 min ago", "yesterday" (Intl, short style) for an ISO moment — the ⌘K recents and My Day's
 * "Jump back in" (M6.1 U2, M6.10). The largest unit that keeps the number small.
 */
export function relativeAgo(locale: string, iso: string, now: number = Date.now()): string {
  const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto', style: 'short' })
  const steps: [Intl.RelativeTimeFormatUnit, number][] = [['second', 60], ['minute', 60], ['hour', 24], ['day', 7], ['week', 4.35], ['month', 12], ['year', Infinity]]
  let value = (Date.parse(iso) - now) / 1000
  for (const [unit, size] of steps) {
    if (Math.abs(value) < size) return format.format(Math.round(value), unit)
    value /= size
  }
  return ''
}
