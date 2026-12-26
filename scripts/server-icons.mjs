#!/usr/bin/env node
/**
 * The server-rendered public pages (public form, public board) draw the design system's own glyphs —
 * the path data of @venture-co-group/ui's VtIcon, copied here for the icons they use (no app bundle).
 *
 *   node scripts/server-icons.mjs   → resources/data/vt-icons.json
 *
 * Run it again after a ui package update.
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const ui = readFileSync(resolve(root, 'node_modules/@venture-co-group/ui/dist/venture-ui.js'), 'utf8')
const NAMES = ['check', 'link', 'globe', 'chevron-down', 'mail', 'calendar', 'upload', 'alert', 'ban', 'pause', 'clock']
const stroke = /stroke: \{\s*width: ([\d.]+)/.exec(ui)?.[1]
const icons = {}
for (const name of NAMES) {
  const m = new RegExp(`\\n\\s*"?${name}"?: \\[([^\\]]*)\\]`).exec(ui)
  if (!m) throw new Error(`VtIcon has no "${name}"`)
  icons[name] = [...m[1].matchAll(/"([^"]+)"/g)].map((p) => p[1])
}
mkdirSync(resolve(root, 'resources/data'), { recursive: true })
writeFileSync(resolve(root, 'resources/data/vt-icons.json'), `${JSON.stringify({ stroke: Number(stroke), icons }, null, 1)}\n`)
console.log(`resources/data/vt-icons.json: ${NAMES.length} icons`)
