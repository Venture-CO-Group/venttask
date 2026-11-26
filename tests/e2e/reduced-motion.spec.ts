import { createRequire } from 'node:module'
import { expect, test } from '@playwright/test'

/**
 * The design-package contract the app relies on, in a real browser (UI/UX plan §7): under
 * prefers-reduced-motion the motion tokens collapse to 0 ms (crossfade stays), so anything timed
 * with them stops moving. It renders no ventTask page: design.spec.ts checks that every app
 * component is timed only with these tokens, and the in-app crawl of the shell waits for H2
 * (tests/e2e/shell.spec.ts).
 */
const require = createRequire(import.meta.url)
const tokensCss = require.resolve('@venture-co-group/design/tokens.css')

const probe = `
  <div id="probe" style="transition: transform var(--vt-motion-slow-duration) var(--vt-motion-slow-easing)"></div>
`

async function durations(page: import('@playwright/test').Page) {
  await page.setContent(probe)
  await page.addStyleTag({ path: tokensCss })
  return page.evaluate(() => {
    const root = getComputedStyle(document.documentElement)
    const read = (n: string) => root.getPropertyValue(`--vt-motion-${n}-duration`).trim()
    return {
      tokens: Object.fromEntries(['instant', 'fast', 'base', 'slow', 'spring', 'pulse', 'crossfade'].map((n) => [n, read(n)])),
      probe: getComputedStyle(document.getElementById('probe')!).transitionDuration,
    }
  })
}

test.describe('design motion tokens under reduced motion', () => {
  test.use({ reducedMotion: 'reduce' })

  test('collapses every motion token except the crossfade', async ({ page }) => {
    const { tokens, probe } = await durations(page)
    expect(tokens).toMatchObject({ instant: '0ms', fast: '0ms', base: '0ms', slow: '0ms', spring: '0ms', pulse: '0ms' })
    expect(tokens.crossfade).not.toBe('0ms')
    expect(probe).toBe('0s')
  })
})

test.describe('design motion tokens with full motion', () => {
  test.use({ reducedMotion: 'no-preference' })

  test('keeps the Figma timings', async ({ page }) => {
    const { tokens, probe } = await durations(page)
    expect(tokens).toMatchObject({ instant: '80ms', fast: '140ms', base: '200ms', slow: '320ms' })
    expect(probe).toBe('0.32s')
  })
})
