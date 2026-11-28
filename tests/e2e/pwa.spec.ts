import { expect, test } from '@playwright/test'
import { LOCALES, msg, useLocale, workspace, type Locale } from './support/app'

/**
 * M5.4 in en, hu, de, ru and es: ventTask installs as an app (manifest, icons) and, without a
 * network, its service worker answers with the offline page in the reader's language.
 */
test.use({ serviceWorkers: 'allow' })

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`installable app (${locale})`, () => {
    test.beforeEach(async ({ page, isMobile }) => {
      // Chromium refuses a service worker on the local self-signed certificate; WebKit (the phone project) allows it.
      test.skip(!isMobile, 'service worker needs a trusted certificate in Chromium')
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })

    test('installs as an app, with an offline page in my language', async ({ page, context }) => {
      const manifest = await page.request.get('/manifest.webmanifest')
      expect(manifest.ok()).toBe(true)
      expect((await manifest.json()).display).toBe('standalone')
      await expect(page.locator('link[rel="manifest"]')).toHaveAttribute('href', '/manifest.webmanifest')

      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}`)
      await page.evaluate(async () => {
        await navigator.serviceWorker.ready
      })
      await page.reload() // the worker now controls the page, and has the offline page in this language
      await page.waitForTimeout(500)
      await context.setOffline(true)
      try {
        await page.goto(`/w/${ws.slug}/inbox`).catch(() => undefined)
        await expect(page.getByRole('heading', { name: msg(l, 'errorPages.offline.title') })).toBeVisible()
      } finally {
        await context.setOffline(false)
      }
    })
  })
}
