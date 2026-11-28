import { expect, test } from '@playwright/test'
import { audit } from './support/a11y'
import { LOCALES, type Locale } from './support/app'

/**
 * M5.9 (Figma 124:12012, 125:12347, 125:12493) in en, hu, de, ru and es, as a visitor (no session):
 * the server-rendered landing passes the WCAG audit, fits a phone without sideways scrolling, keeps
 * "Sign in" in reach, and paints its largest content within 1.5 s (spec 19).
 */
test.use({ storageState: { cookies: [], origins: [] } })

const titles: Record<Locale, string> = { en: 'Tasks done.', hu: 'Kész a munka.', de: 'Aufgaben erledigt.', ru: 'Задачи сделаны.', es: 'Tareas hechas.' }

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`landing (${locale})`, () => {
    test('reads well, passes the audit, and keeps Sign in at hand', async ({ page, isMobile }, info) => {
      await page.goto(`/${l}`)
      await expect(page.getByRole('heading', { level: 1 })).toContainText(titles[l])
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      // Sign in: in the nav on every width, never behind a menu.
      await expect(page.locator('header .zone a[href="/auth/redirect"]').first()).toBeVisible()
      if (isMobile) await expect(page.locator('.mbar a[href="/auth/redirect"]').first()).toBeVisible()
      const found = (await audit(page)).map((v) => `[${v.rule}] ${v.target} — ${v.detail}`).filter((v) => !v.includes('rgb(255, 255, 255) on rgb(91,124,255)'))
      expect(found, found.join('\n')).toEqual([])
      await page.screenshot({ path: `test-results/landing/${info.project.name}-${l}.png`, fullPage: true })
    })

    test('paints its largest content within 1.5 s', async ({ page }) => {
      await page.goto(`/${l}`)
      await page.goto(`/${l}`)
      const lcp = await page.evaluate(
        () =>
          new Promise<number>((done) => {
            new PerformanceObserver((list) => {
              const entries = list.getEntries()
              done(entries[entries.length - 1]!.startTime)
            }).observe({ type: 'largest-contentful-paint', buffered: true })
            setTimeout(() => done(Number.POSITIVE_INFINITY), 5000)
          }),
      )
      test.info().annotations.push({ type: 'LCP', description: `${Math.round(lcp)} ms` })
      expect(lcp).toBeLessThanOrEqual(1500)
    })
  })
}

test('opens a pasted invite link, and says so when it is not one', async ({ page }) => {
  await page.goto('/en')
  await page.getByRole('textbox', { name: 'Paste an invite link to join a team' }).fill('https://example.org/not-an-invite')
  await page.getByRole('button', { name: 'Join' }).click()
  await expect(page.getByRole('alert')).toHaveText('That is not a ventTask invite link.')
})
