// Catalogue checks behind `check:i18n` (ADR-0008): key parity, no empty value, valid ICU, and the
// same ICU arguments in every language. Arguments come from the ICU parser (intl-messageformat),
// so a one-word plural branch such as `one {task}` is text, not a variable.
import { IntlMessageFormat } from 'intl-messageformat'

export const LOCALES = ['en', 'hu', 'de', 'ru', 'es']
export const REFERENCE = 'en'

export function flatten(obj, prefix = '') {
  return Object.entries(obj).flatMap(([k, v]) => {
    const key = prefix ? `${prefix}.${k}` : k
    return v !== null && typeof v === 'object' ? flatten(v, key) : [[key, v]]
  })
}

function collectArguments(nodes, names) {
  for (const node of nodes) {
    // 1 argument, 2 number, 3 date, 4 time, 5 select, 6 plural, 8 tag
    if ([1, 2, 3, 4, 5, 6].includes(node.type)) names.add(node.value)
    if (node.options) for (const option of Object.values(node.options)) collectArguments(option.value, names)
    if (node.children) collectArguments(node.children, names)
  }
  return names
}

/** @returns {string[]|null} sorted argument names, or null when the message is not valid ICU */
export function argumentsOf(message, locale) {
  try {
    return [...collectArguments(new IntlMessageFormat(String(message), locale).getAst(), new Set())].sort()
  } catch {
    return null
  }
}

/**
 * @param {Record<string, Record<string, unknown>>} catalogs  locale → parsed JSON of one message file
 * @param {string} file  file name, for the messages
 * @returns {string[]} problems; empty = OK
 */
export function checkCatalogs(catalogs, file = 'app.json') {
  const errors = []
  const ref = new Map(flatten(catalogs[REFERENCE] ?? {}))
  if (ref.size === 0) errors.push(`${REFERENCE}/${file}: no messages`)

  for (const locale of LOCALES) {
    if (!catalogs[locale]) {
      errors.push(`${locale}/${file}: missing file`)
      continue
    }
    const other = new Map(flatten(catalogs[locale]))
    for (const [key, refValue] of ref) {
      if (!other.has(key)) {
        errors.push(`${locale}/${file}: missing key ${key}`)
        continue
      }
      const value = other.get(key)
      if (typeof value !== 'string' || value.trim() === '') {
        errors.push(`${locale}/${file}: empty value ${key}`)
        continue
      }
      const args = argumentsOf(value, locale)
      if (args === null) {
        errors.push(`${locale}/${file}: invalid ICU message ${key}`)
        continue
      }
      const refArgs = argumentsOf(refValue, REFERENCE) ?? []
      if (args.join(',') !== refArgs.join(',')) {
        errors.push(`${locale}/${file}: variables differ in ${key} (${args.join(',')} vs ${refArgs.join(',')})`)
      }
    }
    for (const key of other.keys()) if (!ref.has(key)) errors.push(`${locale}/${file}: extra key ${key}`)
  }

  return errors
}
