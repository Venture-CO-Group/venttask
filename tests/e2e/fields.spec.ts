import { expect, test } from '@playwright/test'
import { call, cleanUp, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M3.4 (spec 4, 8.3; Figma 116:6362, 115:6271) in en, hu, de, ru and es: make a label, put it on a
 * task in the panel, see it on the list and filter by it; define a select field and fill it in.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`labels and custom fields (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('label a task, filter by the label, define and fill a custom field', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Labelled'), project_id: project.id })
      await newTask(page, ws.slug, { title: unique('Plain'), project_id: project.id })
      const labelName = unique('L').replace(/\s/g, '')

      // Settings · Labels: create
      await page.goto(`/w/${ws.slug}/settings/labels`)
      await page.getByRole('button', { name: msg(l, 'labels.new') }).click()
      await page.getByRole('textbox', { name: msg(l, 'labels.name') }).fill(labelName)
      await page.getByRole('radio', { name: msg(l, 'labels.hue.studio') }).click()
      await page.getByRole('button', { name: msg(l, 'project.save'), exact: true }).click()
      await expect(page.locator('.tag', { hasText: labelName })).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true) // no sideways scroll

      // Project settings: a select field shown on cards
      await page.goto(`/w/${ws.slug}/p/${project.id}/settings`)
      await page.getByRole('tab', { name: msg(l, 'projectSettings.tabs.sections') }).click()
      await page.getByRole('button', { name: msg(l, 'fields.add') }).click()
      const panel = page.getByRole('form', { name: msg(l, 'fields.add') })
      await panel.locator('label', { hasText: msg(l, 'fields.name') }).getByRole('textbox').fill('Type')
      await panel.getByRole('combobox').first().selectOption('select')
      await panel.getByRole('button', { name: msg(l, 'fields.addOption') }).click()
      await panel.getByRole('textbox', { name: msg(l, 'fields.optionName') }).fill('Content')
      await panel.getByRole('switch', { name: msg(l, 'fields.showOnCards') }).click()
      await panel.getByRole('button', { name: msg(l, 'fields.done') }).click()
      await expect(page.locator('.fe__row', { hasText: 'Type' })).toBeVisible()

      // The task panel: label it, fill the field
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      const dialog = page.locator('.panel[role="dialog"]')
      await dialog.getByRole('button', { name: msg(l, 'project.panel.noLabels') }).click()
      await page.getByRole('checkbox', { name: labelName }).check()
      await page.keyboard.press('Escape')
      await dialog.getByRole('combobox', { name: 'Type' }).selectOption({ label: 'Content' })
      await expect(dialog.getByRole('combobox', { name: 'Type' })).toHaveValue(/.+/)
      await page.keyboard.press('Escape')

      // The list shows both chips on that row only; the label filter narrows the list to it
      const row = page.locator('[role="row"]', { hasText: task.title })
      await expect(row.locator('.row__chip', { hasText: labelName })).toBeVisible()
      await expect(row.locator('.row__chip', { hasText: 'Content' })).toBeVisible()
      await page.locator('.tool', { hasText: msg(l, 'project.filter.title') }).click()
      await page.getByRole('checkbox', { name: labelName }).check()
      await expect(page.locator('.row__text')).toHaveCount(1)

      // tidy up the label (workspace-wide)
      const id = (await call<{ data: { id: string; name: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/labels`)).json.data.find((x) => x.name === labelName)!.id
      await call(page, 'DELETE', `/api/v1/w/${ws.slug}/labels/${id}`)
    })
  })
}
