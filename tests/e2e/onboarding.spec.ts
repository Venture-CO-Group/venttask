import { expect, test } from '@playwright/test'
import { cleanUp, LOCALES, msg, trackProject, useLocale, workspace, type Locale } from './support/app'

/**
 * M5.3 (spec 12, Figma 119:8896–119:9133) in en, hu, de, ru and es: the create page, then the
 * welcome steps — start fresh, a first project with three teaching tasks, the team skipped — end in
 * the new project. (The e2e account is at its free-workspace limit, so the steps run on its own.)
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`onboarding (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('create page, then start fresh, first project, skip the team', async ({ page }) => {
      await page.goto('/workspaces/new')
      await expect(page.getByLabel(msg(l, 'onboarding.create.language'))).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}/welcome`)
      await expect(page.getByRole('heading', { name: msg(l, 'onboarding.start.title') })).toBeVisible()
      await page.getByText(msg(l, 'onboarding.start.fresh.title')).click()
      await page.getByRole('button', { name: msg(l, 'onboarding.continue') }).click()

      await expect(page.getByRole('heading', { name: msg(l, 'onboarding.project.title') })).toBeVisible()
      await page.getByText(msg(l, 'onboarding.project.templates.kanban'), { exact: true }).click()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      const created = page.waitForResponse((r) => r.url().endsWith(`/api/v1/w/${ws.slug}/projects`) && r.request().method() === 'POST')
      await page.getByRole('button', { name: msg(l, 'onboarding.project.create') }).click()
      trackProject(ws.slug, ((await (await created).json()) as { data: { id: string } }).data.id)

      await expect(page.getByRole('heading', { name: msg(l, 'onboarding.team.title') })).toBeVisible()
      await page.getByRole('button', { name: msg(l, 'onboarding.team.skip') }).click()
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}/p/[0-9A-Z]{26}`))
      await expect(page.getByText(msg(l, 'templates.tutorial.tick')).first()).toBeVisible()
    })
  })
}
