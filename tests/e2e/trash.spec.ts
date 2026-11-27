import { expect, test } from '@playwright/test'
import { call, cleanUp, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M3.7 (spec 8.5, Figma 116:5931) in en, hu, de, ru and es: a deleted task is in the trash; Restore
 * brings it back; deleting for good asks first, and Cancel keeps it.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`trash (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('restore one, cancel a permanent delete, then delete for good', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const keep = await newTask(page, ws.slug, { title: unique('Keep'), project_id: project.id })
      const gone = await newTask(page, ws.slug, { title: unique('Gone'), project_id: project.id })
      for (const t of [keep, gone]) expect((await call(page, 'DELETE', `/api/v1/w/${ws.slug}/tasks/${t.id}`)).status).toBe(200)

      await page.goto(`/w/${ws.slug}/settings/trash`)
      const row = (title: string) => page.locator('[role="row"]', { hasText: title })
      await expect(row(keep.title)).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true) // no sideways scroll
      await expect(row(gone.title)).toContainText(project.name)

      await row(keep.title).getByRole('button', { name: msg(l, 'trash.restoreItem', { title: keep.title }) }).click()
      await expect(row(keep.title)).toHaveCount(0)
      expect((await call(page, 'GET', `/api/v1/w/${ws.slug}/tasks/${keep.id}`)).status).toBe(200)

      await row(gone.title).getByRole('button', { name: msg(l, 'trash.deleteItem', { title: gone.title }) }).click()
      const dialog = page.getByRole('dialog', { name: msg(l, 'trash.confirm.title', { title: gone.title }) })
      await dialog.getByRole('button', { name: msg(l, 'actions.cancel') }).click()
      await expect(row(gone.title)).toBeVisible()

      await row(gone.title).getByRole('button', { name: msg(l, 'trash.deleteItem', { title: gone.title }) }).click()
      await dialog.getByRole('button', { name: msg(l, 'trash.confirm.delete') }).click()
      await expect(row(gone.title)).toHaveCount(0)
      expect((await call(page, 'POST', `/api/v1/w/${ws.slug}/tasks/${gone.id}/restore`)).status).toBe(404)
    })
  })
}
