import { describe, expect, it } from 'vitest'
import { createI18n, SUPPORTED_LOCALES } from './index'

describe('i18n', () => {
  it('supports exactly five languages', () => {
    expect([...SUPPORTED_LOCALES]).toEqual(['en', 'hu', 'de', 'ru', 'es'])
  })

  it('falls back to English for an unsupported locale', () => {
    expect(createI18n('fr').locale.value).toBe('en')
  })

  it('uses Russian plural forms', () => {
    const { t } = createI18n('ru')
    expect(t('toast.tasksMoved', { count: 1 })).toBe('1 задача перемещена')
    expect(t('toast.tasksMoved', { count: 3 })).toBe('3 задачи перемещены')
    expect(t('toast.tasksMoved', { count: 5 })).toBe('5 задач перемещено')
  })

  it('switches language without reload', () => {
    const i18n = createI18n('en')
    expect(i18n.t('nav.myDay')).toBe('My Day')
    i18n.setLocale('de')
    expect(i18n.t('nav.myDay')).toBe('Mein Tag')
  })

  it('returns the key for a missing message', () => {
    expect(createI18n('en').t('does.not.exist')).toBe('does.not.exist')
  })
})
