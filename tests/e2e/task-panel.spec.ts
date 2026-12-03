import { expect, test, type Page } from '@playwright/test'
import { cleanUp, errorToast, getTask, isoDay, LOCALES, msg, mySub, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M1.3 gate (Figma 114:3248, 114:5098) in en, hu, de, ru and es, signed in through ventSSO.
 * Description, comments, files and activity are M2; presence is M1.5.
 */
const panel = (page: Page) => page.locator('.panel[role="dialog"]')

async function openProject(page: Page) {
  const ws = await workspace(page)
  const project = await newProject(page, ws.slug)
  const title = unique('Panel task')
  const task = await newTask(page, ws.slug, { title, project_id: project.id })
  await page.goto(`/w/${ws.slug}/p/${project.id}`)
  return { ws, project, task, title }
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`task panel (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('opens from a title with ?task=, Back and Esc close it, focus returns to the row', async ({ page }) => {
      const { task, title } = await openProject(page)
      const row = page.locator('.row__text', { hasText: title })
      await row.click()
      await expect(panel(page)).toBeVisible()
      await expect(page).toHaveURL(new RegExp(`[?&]task=${task.id}`))

      await page.goBack()
      await expect(panel(page)).toHaveCount(0)
      await expect(page).not.toHaveURL(/[?&]task=/)

      await row.click()
      await expect(panel(page)).toBeVisible()
      const main = await page.locator('main').elementHandle()
      await page.keyboard.press('Escape')
      await expect(panel(page)).toHaveCount(0)
      await expect(page).not.toHaveURL(/[?&]task=/)
      // The same page instance: Inertia did not re-mount it (scroll, selection and drafts survive).
      expect(await main!.evaluate((el) => el.isConnected)).toBe(true)
      await expect(page.locator('.row:focus-within, .row:focus', { hasText: title })).toHaveCount(1)
    })

    test('each field saves at once; a refused save jumps back with an error toast', async ({ page }) => {
      const { ws, task, title } = await openProject(page)
      await page.locator('.row__text', { hasText: title }).click()
      const input = panel(page).getByRole('textbox', { name: msg(l, 'project.panel.title') })
      const renamed = `${title} ✓`
      await input.fill(renamed)
      await input.press('Enter')
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).title, { intervals: [300, 700, 1000] }).toBe(renamed)

      await refuseNext(page, 'PATCH', new RegExp(`/tasks/${task.id}$`))
      await input.fill(`${title} ✗`)
      await input.press('Enter')
      await expect(errorToast(page)).toBeVisible()
      await expect(input).toHaveValue(renamed)
      expect((await getTask(page, ws.slug, task.id)).title).toBe(renamed)
    })

    test('pickers: assignee, due date (tomorrow, none), priority, another project', async ({ page, isMobile }) => {
      const { ws, task, title } = await openProject(page)
      const other = await newProject(page, ws.slug)
      const me = await mySub(page, ws.slug)
      await page.reload()
      await page.locator('.row__text', { hasText: title }).click()
      const p = panel(page)

      // M7.2a: the multi-select assignee picker (a bottom sheet on a phone).
      await p.getByTestId('assignees-trigger').click()
      await page.getByTestId('assignees-picker').locator(`[data-testid="assignee-option"][data-sub="${me}"] label.vt-check`).click()
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).assignee_sub, { intervals: [300, 700, 1000] }).toBe(me)
      // Closed with Done on a phone; on a desktop a click outside the popover (Escape would close the panel too).
      if (isMobile) await page.getByTestId('assignees-done').click()
      else await p.locator('dl.fields > dt').first().click()
      await expect(page.getByTestId('assignees-picker')).toHaveCount(0)

      await p.locator('.value', { hasText: msg(l, 'project.due.none') }).click()
      await page.getByRole('button', { name: msg(l, 'project.panel.tomorrow'), exact: true }).click()
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).due_on, { intervals: [300, 700, 1000] }).toBe(isoDay(1))
      await page.keyboard.press('Escape')

      await p.locator('.value[data-priority]').click()
      await page.getByRole('menuitem', { name: msg(l, 'project.priority.high') }).click()
      await expect(p.locator('.value[data-priority="high"]')).toBeVisible()
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).priority, { intervals: [300, 700, 1000] }).toBe('high')

      await p.locator('.chip--add').click()
      await page.locator('.list__item', { hasText: other.name }).click()
      await expect(p.locator('.projects .chip', { hasText: other.name })).toBeVisible()
    })

    test('subtasks: add with Enter, complete one; the counter follows', async ({ page }) => {
      const { title } = await openProject(page)
      await page.locator('.row__text', { hasText: title }).click()
      const add = panel(page).getByRole('textbox', { name: msg(l, 'project.panel.addSubtask') })
      await add.fill('First step')
      await add.press('Enter')
      await add.fill('Second step')
      await add.press('Enter')
      const count = panel(page).locator('.subtasks__count')
      await expect(count).toContainText('2')
      await panel(page).getByRole('checkbox', { name: msg(l, 'project.complete', { title: 'First step' }) }).click()
      await expect(panel(page).getByRole('checkbox', { name: msg(l, 'project.complete', { title: 'First step' }) })).toHaveAttribute('aria-checked', 'true')
      await expect(page.locator('.row', { hasText: title }).locator('.row__sub')).toContainText('1/2')
    })

    test('the view behind stays visible under the veil and keeps scrolling', async ({ page, isMobile }) => {
      test.skip(isMobile, 'on a phone the panel is a full-screen sheet (UI/UX 5.3)')
      const { title } = await openProject(page)
      await page.locator('.row__text', { hasText: title }).click()
      await expect(panel(page)).toBeVisible()
      await expect(page.locator('.row__text', { hasText: title })).toBeVisible()
      expect(await page.evaluate(() => getComputedStyle(document.body).overflow)).not.toBe('hidden')
    })
  })
}
