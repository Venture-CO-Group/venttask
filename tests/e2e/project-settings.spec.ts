import { expect, test } from '@playwright/test'
import { cleanUp, LOCALES, msg, newProject, useLocale, workspace, type Locale } from './support/app'

/** M3.3 (Figma 115:5565 / 116:5388) in en, hu, de, ru and es: settings save as you go; archive shows the banner; restore. */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`project settings (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('describe the project, archive it, restore it from the banner', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      await page.getByRole('link', { name: msg(l, 'project.settings') }).click()
      // The settings page's own chunk can take longer than 5 s on the phone profile under a full run.
      await expect(page).toHaveURL(new RegExp(`/p/${project.id}/settings`), { timeout: 15_000 })
      await expect(page.getByRole('heading', { name: project.name, level: 2 })).toBeVisible({ timeout: 15_000 })
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true) // no sideways scroll

      const description = page.locator('label', { hasText: msg(l, 'projectSettings.general.description') }).getByRole('textbox')
      await description.fill('Launch on Dec 19')
      await description.press('Tab')
      await expect(page.getByText(msg(l, 'projectSettings.general.saved'), { exact: true })).toBeVisible()

      await page.getByRole('tab', { name: msg(l, 'projectSettings.tabs.members') }).click()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true) // no sideways scroll
      await page.getByRole('tab', { name: msg(l, 'projectSettings.tabs.danger') }).click()
      await page.getByRole('button', { name: msg(l, 'projectSettings.danger.archiveButton') }).click()
      await expect(page.getByRole('button', { name: msg(l, 'projectSettings.danger.restoreButton') })).toBeVisible()

      await page.getByRole('link', { name: msg(l, 'projectSettings.back') }).click()
      await expect(page.getByRole('status').filter({ hasText: msg(l, 'project.archived.title') })).toBeVisible()
      await expect(page.getByText('Launch on Dec 19')).toBeVisible()
      await page.getByRole('button', { name: msg(l, 'project.archived.restore') }).click()
      await expect(page.getByRole('status').filter({ hasText: msg(l, 'project.archived.title') })).toHaveCount(0)
    })
  })
}
