import { readdirSync, readFileSync, existsSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import { LOCALES, REFERENCE, checkCatalogs } from './i18n-check-lib.mjs'

const root = join(dirname(fileURLToPath(import.meta.url)), '..', 'lang')
const files = readdirSync(join(root, REFERENCE)).filter((f) => f.endsWith('.json'))
const errors = files.length === 0 ? [`no message files in lang/${REFERENCE}`] : []

for (const file of files) {
  const catalogs = {}
  for (const locale of LOCALES) {
    const path = join(root, locale, file)
    if (existsSync(path)) catalogs[locale] = JSON.parse(readFileSync(path, 'utf8'))
  }
  errors.push(...checkCatalogs(catalogs, file))
}

if (errors.length) {
  console.error(`check:i18n — ${errors.length} problem(s):\n` + errors.map((e) => `  · ${e}`).join('\n'))
  process.exit(1)
}
console.log(`check:i18n — ${files.length} file(s), ${LOCALES.length} locales, all keys and variables match`)
