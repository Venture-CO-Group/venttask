import { computed, type ComputedRef } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { useI18n, PSEUDO_LOCALE } from '../i18n'
import { createFormatter, type Formatter, type WeekStart } from '../i18n/format'
import { appearance } from '../settings/appearance'

interface Preferences {
  weekStart: WeekStart | null
  timezone: string
}

/** Formatting in the account's language, time zone and week start (spec 13.6). */
export function useFormat(): ComputedRef<Formatter> {
  const { locale } = useI18n()
  const page = usePage<{ preferences: Preferences | null }>()

  return computed(() => {
    const preferences = page.props.preferences
    const language = locale.value === PSEUDO_LOCALE ? 'en' : locale.value
    return createFormatter(language, { timeZone: preferences?.timezone, weekStart: preferences?.weekStart, dateFormat: appearance.dateFormat })
  })
}
