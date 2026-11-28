#!/usr/bin/env node
/**
 * Renders the installable-app icons (M5.4) from the design system itself: the VtAppIcon for
 * ventTask (app=task, the check glyph) on the base background, through @venture-co-group/design
 * tokens and the @venture-co-group/ui stylesheet. Nothing here draws its own artwork or colour.
 *
 *   node scripts/pwa-icons.mjs        → public/icons/*.png + public/manifest.webmanifest
 *
 * Run it again after a design package update; the PNGs are committed (the browser needs files).
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const pkg = (p) => resolve(root, 'node_modules/@venture-co-group', p)
const ui = readFileSync(pkg('ui/dist/venture-ui.js'), 'utf8')

// The check glyph and its stroke, exactly as VtIcon draws it.
const path = /\n\s*check: \[\s*"([^"]+)"/.exec(ui)?.[1]
const stroke = /stroke: \{\s*width: ([\d.]+)/.exec(ui)?.[1]
const scope = /\.vt-appicon\[(data-v-[0-9a-f]+)\]/.exec(readFileSync(pkg('ui/dist/style.css'), 'utf8'))?.[1]
if (!path || !stroke || !scope) throw new Error('VtAppIcon could not be read from @venture-co-group/ui')

/** size: canvas px; share: the app icon's share of the canvas (maskable icons keep a safe zone). */
const icons = [
  { file: 'icon-192.png', size: 192, share: 0.75 },
  { file: 'icon-512.png', size: 512, share: 0.75 },
  { file: 'icon-maskable-512.png', size: 512, share: 0.56 },
  { file: 'apple-touch-icon.png', size: 180, share: 0.75 },
]

// Inlined: a page set from a string may not load file:// stylesheets.
const css = readFileSync(pkg('design/dist/tokens.css'), 'utf8') + readFileSync(pkg('ui/dist/style.css'), 'utf8')
const out = resolve(root, 'public/icons')
mkdirSync(out, { recursive: true })
const browser = await chromium.launch()
try {
  for (const icon of icons) {
    const s = Math.round(icon.size * icon.share)
    const page = await browser.newPage({ viewport: { width: icon.size, height: icon.size } })
    await page.setContent(`<!doctype html><html data-theme="dark"><head>
      <style>${css}</style>
      <style>html,body{margin:0;height:100%;background:var(--vt-bg-base)}body{display:grid;place-items:center}</style>
    </head><body>
      <span class="vt-appicon" ${scope} data-app="task" style="--vt-app-current:var(--vt-app-task);width:${s}px;height:${s}px;border-radius:${(s * 9) / 32}px;border-width:${s / 32}px">
        <svg width="${Math.round((s * 17) / 32)}" height="${Math.round((s * 17) / 32)}" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="${stroke}" stroke-linecap="round" stroke-linejoin="round"><path d="${path}"/></svg>
      </span>
    </body></html>`)
    await page.screenshot({ path: resolve(out, icon.file) })
    await page.close()
    console.log(`public/icons/${icon.file}`)
  }
} finally {
  await browser.close()
}

// The manifest's colours are the design tokens' values (a manifest cannot reference CSS variables).
const tokens = readFileSync(pkg('design/dist/tokens.css'), 'utf8')
const token = (name) => {
  const value = new RegExp(`--${name}:\\s*(#[0-9a-fA-F]{6})`).exec(tokens)?.[1]
  if (!value) throw new Error(`token --${name} not found`)
  return value.toLowerCase()
}
const manifest = {
  name: 'ventTask',
  short_name: 'ventTask',
  id: '/',
  start_url: '/',
  scope: '/',
  display: 'standalone',
  orientation: 'any',
  theme_color: token('vt-bg-base'),
  background_color: token('vt-bg-base'),
  icons: [
    { src: '/icons/icon-192.png', sizes: '192x192', type: 'image/png', purpose: 'any' },
    { src: '/icons/icon-512.png', sizes: '512x512', type: 'image/png', purpose: 'any' },
    { src: '/icons/icon-maskable-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
  ],
}
writeFileSync(resolve(root, 'public/manifest.webmanifest'), `${JSON.stringify(manifest, null, 2)}\n`)
console.log('public/manifest.webmanifest')
