import { expect, test } from '@playwright/test'
import { call, cleanUp, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M4.4 (spec 11.6, Figma 118:9968) in en, hu, de, ru and es: Settings · Import & export lists the
 * imports, takes a project out as CSV and JSON (always a download), and asks for the workspace archive.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`import & export (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('export a project as CSV and JSON, request the workspace archive', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      await newTask(page, ws.slug, { title: unique('Exported'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/settings/import-export`)
      await expect(page.getByRole('heading', { name: msg(l, 'importExport.title'), level: 2 })).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

      await page.getByRole('combobox').selectOption(project.id)
      for (const format of ['csv', 'json'] as const) {
        const download = page.waitForEvent('download')
        await page.getByRole('button', { name: msg(l, `importExport.project.${format}`), exact: true }).click()
        expect((await download).suggestedFilename()).toMatch(new RegExp(`\\.${format}$`))
      }

      // One archive at a time: while the previous one is prepared the button waits, and says so.
      const request = page.getByRole('button', { name: msg(l, 'importExport.workspace.request') })
      if (await request.isEnabled()) {
        await request.click()
        await expect(page.getByText(msg(l, 'importExport.workspace.requested'))).toBeVisible()
      }
      await expect(page.getByText(msg(l, 'importExport.workspace.preparing')).or(page.getByRole('button', { name: msg(l, 'importExport.workspace.download') }))).toBeVisible()
      expect((await call(page, 'GET', `/api/v1/w/${ws.slug}/exports`)).status).toBe(200)
    })
  })
}
