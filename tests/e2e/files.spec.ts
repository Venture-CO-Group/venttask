import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { cleanUp, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M2.2 (spec 9) in en, hu, de, ru and es: a file goes from the browser straight to storage (a
 * presigned PUT through the local S3 stand-in), is listed as not scanned yet (ventSec is a Null
 * driver until HUMAN-QUEUE H7), downloads as an attachment with its own name, and can be removed
 * and brought back.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`files (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('attach, download as an attachment, remove and undo', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Files'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      const panel = page.locator('.panel[role="dialog"]')
      await expect(panel).toBeVisible()

      const name = `Árvíztűrő ${unique('brief')}.txt`
      await panel.locator('.att input[type="file"]').setInputFiles({ name, mimeType: 'text/plain', buffer: Buffer.from('the brief, in full') })
      await expect(page.locator('.vt-toast', { hasText: msg(l, 'files.toast.attached', { name }) })).toBeVisible()
      const row = panel.locator('.file', { hasText: name })
      await expect(row.locator('.file__badge')).toHaveText(msg(l, 'files.status.unscanned'))

      const download = page.waitForEvent('download')
      await row.locator('.file__link').click()
      const file = await download
      expect(file.suggestedFilename().normalize('NFC')).toBe(name.normalize('NFC')) // some browsers hand it back decomposed (NFD)
      expect(readFileSync(await file.path(), 'utf8')).toBe('the brief, in full')

      // The timeline says who attached what; the card counts the paperclip.
      await panel.getByRole('tab', { name: msg(l, 'collab.tabs.all') }).click()
      await expect(panel.locator('.activity', { hasText: name })).toBeVisible()

      await row.getByRole('button', { name: msg(l, 'files.remove', { name }) }).click()
      await expect(row).toHaveCount(0)
      await page.locator('.vt-toast').last().getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(panel.locator('.file', { hasText: name })).toBeVisible()
    })
  })
}
