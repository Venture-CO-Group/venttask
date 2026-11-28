import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { cleanUp, LOCALES, msg, useLocale, workspace, type Locale } from './support/app'

/**
 * M4.1 (spec 11.2 steps 1–2, Figma 118:7908, 118:8270) in en, hu, de, ru and es: files go up and
 * are recognised (the real Asana export, a Windows-1250 CSV, a spreadsheet that is refused), the
 * draft keeps its own address, step 2 shows what each file holds, and discarding asks first.
 */
const asana = { name: 'szabadsag-2026.json', mimeType: 'application/json', buffer: readFileSync('docs/fixtures/asana/szabadsag-2026.json') }
const generic = { name: 'lista.csv', mimeType: 'text/csv', buffer: readFileSync('tests/Fixtures/import/generic-cp1250.csv') }
const rich = { name: 'asana-rich.json', mimeType: 'application/json', buffer: readFileSync('tests/Fixtures/import/asana-rich.json') }
const sheet = { name: 'budget.xlsx', mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', buffer: Buffer.from('PK') }

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`import (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('upload, recognise, look at each file, discard', async ({ page }) => {
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}/import`)
      await expect(page.getByRole('heading', { name: msg(l, 'import.source.title') })).toBeVisible()
      await expect(page.getByRole('heading', { name: msg(l, 'import.api.title') })).toBeVisible() // the token path, next to the files
      await page.locator('input[type="file"]').setInputFiles([asana, generic, sheet])

      const list = page.getByRole('list', { name: msg(l, 'import.source.list') })
      const row = (name: string) => list.getByRole('listitem').filter({ hasText: name })
      await expect(row(asana.name)).toContainText(msg(l, 'import.status.ready'))
      await expect(row(generic.name)).toContainText(msg(l, 'import.status.ready'))
      await expect(row(sheet.name)).toContainText(msg(l, 'import.status.refused'))
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}/import/[0-9A-Z]{26}$`))
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

      // The refused one can go; the draft survives a reload.
      await row(sheet.name).getByRole('button', { name: msg(l, 'import.source.remove', { name: sheet.name }) }).click()
      await page.reload()
      await expect(row(asana.name)).toContainText(msg(l, 'import.status.ready'))
      await expect(row(sheet.name)).toHaveCount(0)

      await page.getByRole('button', { name: msg(l, 'import.source.continue', { count: 2 }) }).click()
      await expect(page.getByRole('heading', { name: msg(l, 'import.detect.title') })).toBeVisible()
      await expect(page.getByText(msg(l, 'import.format.asana_json'))).toBeVisible()
      await expect(page.getByText(msg(l, 'import.detect.showing', { shown: 5, total: 82 }))).toBeVisible()
      await page.getByRole('tab', { name: generic.name }).click()
      await expect(page.getByText(msg(l, 'import.encoding.windows-1250'))).toBeVisible()
      await expect(page.getByRole('cell', { name: 'Árvíztűrő tükörfúrógép' })).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

      await page.getByRole('button', { name: msg(l, 'import.discard') }).click()
      const dialog = page.getByRole('dialog', { name: msg(l, 'import.confirmDiscard.title') })
      await dialog.getByRole('button', { name: msg(l, 'import.confirmDiscard.confirm') }).click()
      await expect(page.getByRole('heading', { name: msg(l, 'import.source.title') })).toBeVisible()
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}/import$`))
    })

    test('map, choose, run, read the report, undo', async ({ page }) => {
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}/import`)
      await page.locator('input[type="file"]').setInputFiles([rich])
      await expect(page.getByRole('list', { name: msg(l, 'import.source.list') }).getByRole('listitem')).toContainText(msg(l, 'import.status.ready'))
      await page.getByRole('button', { name: msg(l, 'import.source.continue', { count: 1 }) }).click()
      await page.getByRole('button', { name: msg(l, 'import.detect.continue') }).click()

      // 3 · Map: nobody guessed; the "Reviewer" field becomes a person field by default.
      await expect(page.getByRole('heading', { name: msg(l, 'import.map.title') })).toBeVisible()
      await expect(page.getByText(msg(l, 'import.map.matched', { matched: 0, total: 2 }))).toBeVisible()
      await page.getByRole('combobox', { name: msg(l, 'import.map.fieldFor', { name: 'Brief' }) }).selectOption('skip')
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      await page.getByRole('button', { name: msg(l, 'import.map.continue') }).click()

      // 4 · Options, then the run; the report checks the count against the source.
      await expect(page.getByRole('heading', { name: msg(l, 'import.options.title') })).toBeVisible()
      await page.getByRole('radio', { name: msg(l, 'import.options.open') }).check()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      await page.getByRole('button', { name: msg(l, 'import.options.start') }).click()
      await expect(page.getByRole('heading', { name: msg(l, 'import.report.title') })).toBeVisible({ timeout: 30_000 })
      await expect(page.getByText(msg(l, 'import.report.matchValue', { arrived: 3, source: 3 }))).toBeVisible()
      await expect(page.getByText(msg(l, 'import.warnings.completed_skipped', { count: 1 }))).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

      // Undo asks first, then everything the run created is gone.
      await page.getByRole('button', { name: msg(l, 'import.report.undo') }).click()
      const dialog = page.getByRole('dialog', { name: msg(l, 'import.confirmUndo.title') })
      await dialog.getByRole('button', { name: msg(l, 'import.confirmUndo.confirm') }).click()
      await expect(page.getByText(msg(l, 'import.report.undone'))).toBeVisible()
    })
  })
}
