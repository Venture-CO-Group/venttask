/**
 * M7.9 — the public board's own small script (ADR-0023: never the app bundle, no Reverb). The page
 * is complete without it; with it: the device's theme (when the light theme is on), "updated 2 min
 * ago" and a timed due date in the reader's own time zone (Intl, the page's language), and on a
 * wide screen the section headers do not fold (on a phone they do — dev note 4).
 */

const WIDE = '(min-width: 641px)'

/** Without the colour-scheme hint the server painted dark: follow the device from here. */
export function followTheme(root: Document = document): void {
  const html = root.documentElement
  if (!html.hasAttribute('data-theme-auto') || typeof window.matchMedia !== 'function') return
  html.dataset.theme = window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark'
}

const STEPS: [Intl.RelativeTimeFormatUnit, number][] = [
  ['second', 60],
  ['minute', 60],
  ['hour', 24],
  ['day', 7],
  ['week', 4.345],
  ['month', 12],
  ['year', Number.POSITIVE_INFINITY],
]

/** "2 minutes ago" in the page's language; empty when Intl cannot say it. */
export function relative(iso: string, locale: string, now: number = Date.now()): string {
  const at = Date.parse(iso)
  if (Number.isNaN(at)) return ''
  let value = (at - now) / 1000
  try {
    const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto', style: 'short' })
    for (const [unit, size] of STEPS) {
      if (Math.abs(value) < size) return format.format(Math.round(value), unit)
      value /= size
    }
  } catch {
    return ''
  }
  return ''
}

export function setup(root: Document = document, now: number = Date.now(), timeZone?: string): void {
  const locale = root.documentElement.lang || 'en'
  root.querySelectorAll<HTMLTimeElement>('time[data-relative]').forEach((el) => {
    const text = relative(el.dateTime, locale, now)
    if (text) {
      el.title = el.textContent ?? ''
      el.textContent = text
    }
  })
  root.querySelectorAll<HTMLTimeElement>('time[data-timed]').forEach((el) => {
    const at = new Date(el.dateTime)
    if (Number.isNaN(at.getTime())) return
    try {
      el.textContent = new Intl.DateTimeFormat(locale, { month: 'short', day: 'numeric', timeZone }).format(at)
    } catch {
      /* the server's UTC day stays */
    }
  })
  // A column header folds only on a phone; on a wide screen it is a plain heading.
  root.querySelectorAll<HTMLElement>('.pb-column > summary').forEach((summary) => {
    summary.addEventListener('click', (event) => {
      if (typeof window.matchMedia === 'function' && window.matchMedia(WIDE).matches) event.preventDefault()
    })
  })
}

if (typeof document !== 'undefined' && !import.meta.env?.VITEST) {
  followTheme()
  setup()
}
