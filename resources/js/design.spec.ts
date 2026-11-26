import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it } from 'vitest'
import { designTokens } from '@/testing/designTokens'

/**
 * The design contract of the app's own components (UI/UX plan §7, §9): only @venture/design tokens
 * (no own token, no hex), only motion tokens for time (so prefers-reduced-motion reaches every
 * animation), and the contrast of the app/task hue where we put text on or in it.
 */
const { css: tokensCss, vars } = designTokens()

function files(dir: string, ext: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) return files(path, ext)
    return path.endsWith(ext) ? [path] : []
  })
}

const root = join(__dirname, '..', '..')
const styles = files(join(root, 'resources/js'), '.vue').map((path) => {
  const source = readFileSync(path, 'utf8')
  return { path: relative(root, path), css: [...source.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map((m) => m[1]).join('\n') }
})
const appCss = readFileSync(join(root, 'resources/css/app.css'), 'utf8')

describe('token contract', () => {
  it.each(styles)('$path uses only --vt-* variables that exist in design', ({ css }) => {
    const used = [...css.matchAll(/var\((--vt-[a-z0-9-]+)/g)].map((m) => m[1]!)
    expect(used.filter((name) => !vars.has(name))).toEqual([])
  })

  it.each(styles)('$path writes spacing and sizes with tokens, not raw pixels (frontend-tokens rule)', ({ css }) => {
    // Hairlines (1–2 px borders, the sr-only 1 px box) are not spacing; everything else uses --vt-space-*.
    const raw = [...css.matchAll(/^\s*((?:padding|margin|gap|width|height|min-width|min-height|max-width|max-height|top|left|right|bottom|inset)[a-z-]*)\s*:([^;]*);/gm)]
      .filter((m) => /(?<![\d.])(?:[3-9]|[1-9]\d+)px/.test(m[2]!))
      .map((m) => `${m[1]}:${m[2]}`)
    expect(raw).toEqual([])
  })

  it.each(styles)('$path overrides no design token and writes no hex colour', ({ css }) => {
    // Setting a venture-ui component knob (--vt-toast-offset-bottom) is fine; redefining a token is not.
    const defined = [...css.matchAll(/^\s*(--vt-[a-z0-9-]+)\s*:/gm)].map((m) => m[1]!)
    expect(defined.filter((name) => vars.has(name))).toEqual([])
    expect(css.match(/#[0-9a-f]{3,8}\b/gi) ?? []).toEqual([])
  })
})

describe('reduced motion (prefers-reduced-motion: reduce)', () => {
  it.each(styles)('$path times every transition and animation with a motion token', ({ css }) => {
    const timed = [...css.matchAll(/(?:^|[;{\s])(transition|animation)(?:-duration)?\s*:\s*([^;]+);/g)].map((m) => m[2]!)
    for (const value of timed) {
      if (/^none$/.test(value.trim())) continue
      expect(value, value).not.toMatch(/\b\d+(?:\.\d+)?m?s\b/)
      expect(value, value).toMatch(/var\(--vt-motion-[a-z]+-duration\)/)
    }
  })

  it('design collapses every motion except the crossfade to 0 ms under reduced motion', () => {
    const block = tokensCss.match(/@media \(prefers-reduced-motion: reduce\)\s*\{([\s\S]*?)\n\}/)?.[1] ?? ''
    const motions = [...vars.keys()].filter((n) => /^--vt-motion-[a-z]+-duration$/.test(n))
    expect(motions.length).toBeGreaterThan(0)
    for (const name of motions) {
      if (name === '--vt-motion-crossfade-duration') expect(block).not.toContain(name)
      else expect(block).toMatch(new RegExp(`${name}:\\s*0ms`))
    }
  })

  it('keeps the app-wide safety net for third-party animations', () => {
    expect(appCss).toMatch(/@media \(prefers-reduced-motion: reduce\)[\s\S]*transition-duration: 0\.01ms !important/)
  })
})

/** WCAG 2.x relative luminance and contrast ratio; `#rrggbbaa` is composited over `under`. */
function rgb(hex: string, under?: [number, number, number]): [number, number, number] {
  const h = hex.replace('#', '')
  const c = [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16)) as [number, number, number]
  if (h.length !== 8 || !under) return c
  const a = parseInt(h.slice(6, 8), 16) / 255
  return c.map((v, i) => Math.round(v * a + under[i]! * (1 - a))) as [number, number, number]
}
function luminance([r, g, b]: [number, number, number]): number {
  const lin = (v: number) => ((v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
  return 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b)
}
function contrast(a: [number, number, number], b: [number, number, number]): number {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x) as [number, number]
  return (hi + 0.05) / (lo + 0.05)
}
const token = (name: string) => {
  const value = vars.get(name)
  if (!value?.startsWith('#')) throw new Error(`${name} is not a hex colour: ${value}`)
  return value
}

describe('contrast of app/task (≥ 4.5:1)', () => {
  it.each(['--vt-surface-1', '--vt-bg-base', '--vt-bg-raised'])('app/task text over %s', (surface) => {
    expect(contrast(rgb(token('--vt-app-task')), rgb(token(surface)))).toBeGreaterThanOrEqual(4.5)
  })

  it('dark text on an app/task badge (the unread count)', () => {
    expect(contrast(rgb(token('--vt-bg-base')), rgb(token('--vt-app-task')))).toBeGreaterThanOrEqual(4.5)
  })

  it('would catch white text on app/task', () => {
    expect(contrast(rgb(token('--vt-text-on-accent')), rgb(token('--vt-app-task')))).toBeLessThan(4.5)
  })

  it('the guest card: warning text on its soft warning fill', () => {
    const fill = rgb(token('--vt-status-warning-soft'), rgb(token('--vt-bg-raised')))
    expect(contrast(rgb(token('--vt-status-warning')), fill)).toBeGreaterThanOrEqual(4.5)
    expect(contrast(rgb(token('--vt-text-secondary')), fill)).toBeGreaterThanOrEqual(4.5)
  })
})
