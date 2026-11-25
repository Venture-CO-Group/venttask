import { readdirSync, readFileSync, existsSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..', 'lang')
const locales = ['en', 'hu', 'de', 'ru', 'es']
const reference = 'en'

const flatten = (obj, prefix = '') =>
  Object.entries(obj).flatMap(([k, v]) => {
    const key = prefix ? `${prefix}.${k}` : k
    return v !== null && typeof v === 'object' ? flatten(v, key) : [[key, v]]
  })

const argsOf = (message) => {
  const names = new Set()
  for (const m of String(message).matchAll(/\{\s*([A-Za-z_][\w]*)\s*[,}]/g)) names.add(m[1])
  return [...names].sort().join(',')
}

const balanced = (message) => {
  let depth = 0
  for (const ch of String(message)) {
    if (ch === '{') depth++
    if (ch === '}') depth--
    if (depth < 0) return false
  }
  return depth === 0
}

const errors = []
const files = readdirSync(join(root, reference)).filter((f) => f.endsWith('.json'))
if (files.length === 0) errors.push(`no message files in lang/${reference}`)

for (const file of files) {
  const ref = new Map(flatten(JSON.parse(readFileSync(join(root, reference, file), 'utf8'))))
  for (const locale of locales) {
    const path = join(root, locale, file)
    if (!existsSync(path)) {
      errors.push(`${locale}/${file}: missing file`)
      continue
    }
    const other = new Map(flatten(JSON.parse(readFileSync(path, 'utf8'))))
    for (const [key, value] of ref) {
      if (!other.has(key)) errors.push(`${locale}/${file}: missing key ${key}`)
      else {
        const v = other.get(key)
        if (typeof v !== 'string' || v.trim() === '') errors.push(`${locale}/${file}: empty value ${key}`)
        else if (!balanced(v)) errors.push(`${locale}/${file}: unbalanced braces in ${key}`)
        else if (argsOf(v) !== argsOf(value)) errors.push(`${locale}/${file}: variables differ in ${key} (${argsOf(v)} vs ${argsOf(value)})`)
      }
    }
    for (const key of other.keys()) if (!ref.has(key)) errors.push(`${locale}/${file}: extra key ${key}`)
  }
}

if (errors.length) {
  console.error(`check:i18n — ${errors.length} problem(s):\n` + errors.map((e) => `  · ${e}`).join('\n'))
  process.exit(1)
}
console.log(`check:i18n — ${files.length} file(s), ${locales.length} locales, all keys and variables match`)
