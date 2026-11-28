import { expect, test } from '@playwright/test'
import { LOCALES, msg, useLocale, workspace, type Locale } from './support/app'

/**
 * M5.5 (Figma 121:10462) in en, hu, de, ru and es: a page that does not exist — or belongs to
 * someone else — is the app's own "not found" page in the reader's language, with the way home.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`states (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })

    test('a missing page is our own, translated, with the way home', async ({ page }) => {
      const ws = await workspace(page)
      const response = await page.goto(`/w/${ws.slug}/p/01JZZZZZZZZZZZZZZZZZZZZZZZ`)
      expect(response?.status()).toBe(404)
      await expect(page.getByRole('heading', { name: msg(l, 'errorPages.notFound.title') })).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      await page.getByRole('button', { name: msg(l, 'errorPages.home') }).click()
      await expect(page).toHaveURL(/\/w\//)
    })
  })
}
