import { expect, test } from '@playwright/test'
import { cleanUp, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M2.5 (spec 7.6, Figma 112:2417) in en, hu, de, ru and es: ⌘K finds a task (indexed through the
 * outbox and the search queue), opens it in its panel, and turns typed words into a new task.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`search (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('⌘K finds a task and opens it; "create task" carries the words', async ({ page }, info) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const word = unique(`Zebra${info.project.name}`).replace(/[^A-Za-z0-9]/g, '')
      await newTask(page, ws.slug, { title: `Ölbaum ${word}`, project_id: project.id })
      await page.goto(`/w/${ws.slug}`)
      // ⌘K is the palette's: wait until the shell (and with it the palette) is on the page.
      await expect(page.locator('.vt-quick, .quick__input').first()).toBeVisible()

      await page.keyboard.press('ControlOrMeta+k')
      const input = page.getByRole('combobox', { name: msg(l, 'search.placeholder') })
      await expect(input).toBeFocused()
      // Indexing is asynchronous (outbox → search queue → engine): type until it is found.
      const hit = page.getByRole('option', { name: new RegExp(`Ölbaum ${word}`) })
      await expect(async () => {
        await input.fill('')
        await input.pressSequentially(`olbaum ${word.toLowerCase()}`)
        await expect(hit).toBeVisible({ timeout: 1500 })
      }).toPass({ timeout: 20000 })
      await expect(page.getByRole('group', { name: msg(l, 'search.groups.tasks') })).toBeVisible()
      await hit.click()
      await expect(page.locator('.panel[role="dialog"]')).toBeVisible()
      await page.keyboard.press('Escape')

      await page.getByRole('button', { name: msg(l, 'search.button') }).click()
      await input.pressSequentially('Call the notary')
      await page.getByRole('option', { name: new RegExp(msg(l, 'search.cmd.newTask', { text: 'Call the notary' }).replace(/[.*+?^${}()|[\]\\]/g, '\\$&')) }).click()
      await expect(page.getByRole('dialog', { name: msg(l, 'myDay.quickAdd.title') }).getByRole('textbox').first()).toHaveValue(/Call the notary/)
    })
  })
}
