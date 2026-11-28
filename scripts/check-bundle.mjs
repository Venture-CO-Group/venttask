#!/usr/bin/env node
/**
 * M5.6 bundle budget (spec 19: My Day LCP ≤ 1.2 s). After `npm run build`, adds up — gzipped — the
 * JavaScript and CSS a first visit to each page must load before it can render: the app entry, the
 * page's own chunk and everything they import statically. Lazy chunks (the rich-text editor, other
 * languages, other pages) do not count. Fails above the budget, so a heavy import cannot slip in.
 *
 *   node scripts/check-bundle.mjs
 */
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { gzipSync } from 'node:zlib'

const BUDGET_KB = { js: 240, css: 45 }
const root = resolve(import.meta.dirname, '..')
const manifest = JSON.parse(readFileSync(resolve(root, 'public/build/manifest.json'), 'utf8'))

const gz = (file) => gzipSync(readFileSync(resolve(root, 'public/build', file)), { level: 9 }).length

/** Every file a chunk needs before it runs: itself, its static imports (recursively), their CSS. */
function closure(key, seen = new Set()) {
  if (seen.has(key)) return seen
  seen.add(key)
  for (const next of manifest[key]?.imports ?? []) closure(next, seen)
  return seen
}

const entry = 'resources/js/app.ts'
const pages = Object.keys(manifest).filter((key) => key.startsWith('resources/js/pages/') && key.endsWith('.vue'))
let failed = 0
const rows = []
for (const page of pages) {
  const keys = new Set([...closure(entry), ...closure(page)])
  const files = { js: new Set(), css: new Set() }
  for (const key of keys) {
    files.js.add(manifest[key].file)
    for (const css of manifest[key].css ?? []) files.css.add(css)
  }
  const js = [...files.js].reduce((n, f) => n + gz(f), 0) / 1024
  const css = [...files.css].reduce((n, f) => n + gz(f), 0) / 1024
  const over = js > BUDGET_KB.js || css > BUDGET_KB.css
  if (over) failed++
  rows.push(`${over ? 'OVER' : 'ok  '} ${page.replace('resources/js/pages/', '').padEnd(28)} js ${js.toFixed(1).padStart(6)} kB  css ${css.toFixed(1).padStart(5)} kB`)
}
console.log(`bundle budget (gzip, first visit): js ≤ ${BUDGET_KB.js} kB, css ≤ ${BUDGET_KB.css} kB`)
console.log(rows.sort().join('\n'))
if (pages.length === 0) {
  console.error('no pages in public/build/manifest.json — run npm run build first')
  process.exit(1)
}
if (failed > 0) {
  console.error(`${failed} page(s) over the budget`)
  process.exit(1)
}
