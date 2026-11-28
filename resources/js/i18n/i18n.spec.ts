import { describe, expect, it } from 'vitest'
import { createI18n, installLocaleSync, SUPPORTED_LOCALES, syncLocaleFromPage } from './index'

describe('i18n', () => {
  it('supports exactly five languages', () => {
    expect([...SUPPORTED_LOCALES]).toEqual(['en', 'hu', 'de', 'ru', 'es'])
  })

  it('falls back to English for an unsupported locale', () => {
    expect(createI18n('fr').locale.value).toBe('en')
  })

  it.each([
    [1, '1 задача перемещена'],
    [21, '21 задача перемещена'],
    [101, '101 задача перемещена'],
    [2, '2 задачи перемещены'],
    [3, '3 задачи перемещены'],
    [4, '4 задачи перемещены'],
    [22, '22 задачи перемещены'],
    [5, '5 задач перемещено'],
    [11, '11 задач перемещено'],
    [12, '12 задач перемещено'],
    [14, '14 задач перемещено'],
    [25, '25 задач перемещено'],
    [111, '111 задач перемещено'],
  ])('uses the Russian plural form for %i (1 / 2–4 / 5+)', (count, expected) => {
    expect(createI18n('ru').t('toast.tasksMoved', { count })).toBe(expected)
  })

  it('renders pseudo-localised text for ?locale=xx: marked, accented, about 30% longer', () => {
    const { t, locale } = createI18n('xx')
    expect(locale.value).toBe('xx')
    const english = createI18n('en').t('nav.myDay')
    const pseudo = t('nav.myDay')
    expect(pseudo.startsWith('⟦')).toBe(true)
    expect(pseudo.endsWith('⟧')).toBe(true)
    expect(pseudo).not.toContain(english)
    expect(pseudo.length).toBeGreaterThanOrEqual(Math.ceil(english.length * 1.3))
  })

  it('keeps ICU variables working in pseudo-localisation', () => {
    expect(createI18n('xx').t('myDay.evening', { name: 'Ada' })).toContain('Ada')
    const moved = createI18n('xx').t('toast.tasksMoved', { count: 3 })
    expect(moved).toContain('3')
    // plural branch text is accented too, not only the outer frame
    expect(moved).not.toMatch(/tasks/)
    expect(moved).toMatch(/ţášķš/)
  })

  it('switches on the same-URL redirect after PATCH /me/profile (Inertia success event)', async () => {
    const i18n = createI18n('en')
    const listeners: Record<string, (event: { detail: { page: { props: Record<string, unknown> } } }) => void> = {}
    installLocaleSync({ on: (name, callback) => (listeners[name] = callback) }, i18n)

    expect(Object.keys(listeners)).toEqual(['success'])
    listeners.success({ detail: { page: { props: { locale: 'de' } } } })
    await new Promise((done) => setTimeout(done)) // the language's messages load first
    expect(i18n.t('nav.myDay')).toBe('Mein Tag')
  })

  it('follows the locale of each Inertia page, without reload', async () => {
    const i18n = createI18n('en')
    await syncLocaleFromPage(i18n, { props: { locale: 'ru' } })
    expect(i18n.locale.value).toBe('ru')
    await syncLocaleFromPage(i18n, { props: { locale: 'nope' } })
    expect(i18n.locale.value).toBe('ru')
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
