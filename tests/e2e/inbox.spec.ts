import { execSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { cleanUp, isoDay, LOCALES, msg, msgIn, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M2.3 (spec 10, Figma 112:2959 / 117:8741) in en, hu, de, ru and es. The e2e account is alone in its
 * workspaces and is never told about its own actions — so the line comes from the system: the daily
 * "due today" run (notifications:due), run here as the scheduler would.
 */
const runDue = () => execSync('docker compose exec -T app php artisan notifications:due --any-hour', { stdio: 'pipe' })

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`inbox (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('a due-today line arrives, opens the task, goes "done" and comes back with Undo', async ({ page }, info) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const me = (await page.evaluate(async (slug) => (await (await fetch(`/api/v1/w/${slug}/members`)).json()).data[0].sub, ws.slug)) as string
      const title = unique(`Due ${info.project.name}`)
      await newTask(page, ws.slug, { title, project_id: project.id, assignee_sub: me, due_on: isoDay(0) })
      runDue()

      await page.goto(`/w/${ws.slug}/inbox`)
      const line = page.locator('.line', { hasText: title })
      await expect(line.locator('.line__text')).toHaveText(msg(l, 'inbox.kind.due_today', { task: title }))
      await expect(line).toHaveClass(/is-unread/)

      await page.getByRole('button', { name: msg(l, 'inbox.filter.due') }).click()
      await expect(line).toBeVisible()
      await line.locator('.line__main').click()
      await expect(page.locator('.panel[role="dialog"]')).toBeVisible()
      await expect(line).not.toHaveClass(/is-unread/)
      await page.keyboard.press('Escape')

      await line.getByRole('button', { name: msg(l, 'inbox.done', { task: title }) }).click()
      await expect(line).toHaveCount(0)
      await page.locator('.vt-toast').last().getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.locator('.line', { hasText: title })).toBeVisible()
    })

    test('settings are kept: e-mail for comments off', async ({ page }) => {
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}/settings/notifications`)
      // M6.7: the settings' texts are their own catalogue (lang/*/notifsettings.json).
      const box = page.getByRole('checkbox', { name: msgIn('notifsettings', l, 'toggle', { event: msgIn('notifsettings', l, 'events.commented'), channel: msgIn('notifsettings', l, 'email') }) })
      await expect(box).toBeChecked()
      await box.uncheck()
      await page.reload()
      await expect(box).not.toBeChecked()
      await box.check() // leave the account as it was
      await expect(box).toBeChecked()
    })
  })
}
