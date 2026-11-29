import { useToast } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import type { Away } from './api'

/**
 * Out of office in other people's eyes (M6.1, Figma 135:16380): the picker row ("Out until Jan 4")
 * and the warning when assigning or @mentioning — never blocking. Dates are calendar days (DATE).
 */
type Translate = (key: string, values?: Record<string, string | number>) => string

export function awayDay(iso: string, locale: string): string {
  const tag = locale === 'en' ? 'en-US' : locale
  return new Intl.DateTimeFormat(tag, { month: 'short', day: 'numeric', timeZone: 'UTC' }).format(new Date(`${iso.slice(0, 10)}T00:00:00Z`))
}

/** "Out until Jan 4" */
export function awayBadge(t: Translate, locale: string, away: Away): string {
  return t('ooo.until', { date: awayDay(away.until, locale) })
}

/** "Anna is out of office until Jan 4 — Tamás is covering." (one sentence, one key per variant) */
export function awayWarning(t: Translate, locale: string, name: string, away: Away): string {
  const date = awayDay(away.until, locale)
  return away.delegate ? t('ooo.warning.covered', { name, date, delegate: away.delegate.name }) : t('ooo.warning.plain', { name, date })
}

/**
 * The warning toast when someone away is assigned or @mentioned: the change is made (never blocked);
 * with a delegate, one click gives it to them instead.
 */
export function useAwayWarning() {
  const { t, locale } = useI18n()
  const { toast } = useToast()
  return (person: { name: string; away?: Away | null } | null | undefined, giveToDelegate?: (sub: string) => void): void => {
    if (!person?.away) return
    const lang = locale.value === PSEUDO_LOCALE ? 'en' : locale.value
    const delegate = person.away.delegate
    toast({
      variant: 'warning',
      title: awayWarning(t, lang, person.name, person.away),
      description: person.away.message ?? undefined,
      action: delegate && giveToDelegate ? { label: t('ooo.assignDelegate', { name: delegate.name }), onAction: () => giveToDelegate(delegate.sub) } : undefined,
    })
  }
}
