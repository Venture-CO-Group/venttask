import { describe, expect, it } from 'vitest'
import { argumentsOf, checkCatalogs } from '../../../scripts/i18n-check-lib.mjs'

const valid = {
  en: { a: { hello: 'Hello {name}', tasks: '{count, plural, one {task} other {tasks}}' } },
  hu: { a: { hello: 'Szia {name}', tasks: '{count, plural, one {feladat} other {feladat}}' } },
  de: { a: { hello: 'Hallo {name}', tasks: '{count, plural, one {Aufgabe} other {Aufgaben}}' } },
  ru: { a: { hello: 'Привет, {name}', tasks: '{count, plural, one {задача} few {задачи} many {задач} other {задачи}}' } },
  es: { a: { hello: 'Hola {name}', tasks: '{count, plural, one {tarea} other {tareas}}' } },
}

function withLocale(locale: keyof typeof valid, messages: Record<string, unknown>) {
  return { ...valid, [locale]: { a: messages } }
}

describe('check:i18n', () => {
  it('passes a correct catalogue, one-word plural branches included', () => {
    expect(checkCatalogs(valid)).toEqual([])
  })

  it('reads ICU arguments, not plural branch text', () => {
    expect(argumentsOf('{count, plural, one {task} other {# tasks for {who}}}', 'en')).toEqual(['count', 'who'])
  })

  it('reports a missing key', () => {
    expect(checkCatalogs(withLocale('de', { hello: 'Hallo {name}' }))).toEqual(['de/app.json: missing key a.tasks'])
  })

  it('reports an extra key', () => {
    expect(checkCatalogs(withLocale('es', { ...valid.es.a, extra: 'x' }))).toEqual(['es/app.json: extra key a.extra'])
  })

  it('reports an empty value', () => {
    expect(checkCatalogs(withLocale('hu', { ...valid.hu.a, hello: '  ' }))).toEqual(['hu/app.json: empty value a.hello'])
  })

  it('reports differing variables', () => {
    expect(checkCatalogs(withLocale('ru', { ...valid.ru.a, hello: 'Привет, {user}' })))
      .toEqual(['ru/app.json: variables differ in a.hello (user vs name)'])
  })

  it('reports an invalid ICU message', () => {
    expect(checkCatalogs(withLocale('de', { ...valid.de.a, hello: 'Hallo {name' }))).toEqual(['de/app.json: invalid ICU message a.hello'])
  })

  it('reports a missing language file', () => {
    const { es: _es, ...rest } = valid
    expect(checkCatalogs(rest)).toEqual(['es/app.json: missing file'])
  })
})
