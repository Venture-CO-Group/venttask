/** M3.5 (spec 8.4, Figma 114:5098): the repeat choices offered for a task, from its due date. */
const DAYS = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'] as const

export interface RepeatChoice {
  /** The message key under project.repeat.* */
  key: 'daily' | 'weekly' | 'monthlyDay' | 'monthlyLast' | 'yearly' | 'weekdays'
  rule: string
  values: Record<string, string | number>
}

/** The presets for a task due on `iso` (YYYY-MM-DD): names in the person's language via Intl. */
export function repeatChoices(iso: string, locale: string): RepeatChoice[] {
  const date = new Date(`${iso}T00:00:00Z`)
  const weekday = new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' }).format(date)
  const day = date.getUTCDate()
  const code = DAYS[date.getUTCDay()]!
  const isLast = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), day + 7)).getUTCMonth() !== date.getUTCMonth()
  return [
    { key: 'daily', rule: 'FREQ=DAILY', values: {} },
    { key: 'weekly', rule: `FREQ=WEEKLY;BYDAY=${code}`, values: { weekday } },
    { key: 'monthlyDay', rule: `FREQ=MONTHLY;BYMONTHDAY=${day}`, values: { day } },
    ...(isLast ? [{ key: 'monthlyLast' as const, rule: `FREQ=MONTHLY;BYDAY=-1${code}`, values: { weekday } }] : []),
    { key: 'yearly', rule: 'FREQ=YEARLY', values: { date: new Intl.DateTimeFormat(locale, { month: 'long', day: 'numeric', timeZone: 'UTC' }).format(date) } },
    { key: 'weekdays', rule: 'FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR', values: {} },
  ]
}

/** Which preset a stored rule is, or null when it is one the presets do not offer (shown as "custom"). */
export function choiceOf(rule: string | null | undefined, choices: RepeatChoice[]): RepeatChoice | null {
  return rule ? (choices.find((c) => c.rule === rule) ?? null) : null
}
