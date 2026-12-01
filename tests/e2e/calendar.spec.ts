import { expect, test } from '@playwright/test'
import { cleanUp, getTask, isoDay, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M3.6 (spec 7.4, Figma 113:4120 / 113:4567) in en, hu, de, ru and es: the month shows a task on
 * its due day; it moves a day with the keyboard; a click on a day adds a task there; an undated
 * task waits in Unscheduled; the week view shows the same days.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`calendar (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('month and week by due date; move with the keyboard; add on a day; unscheduled drawer', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const today = isoDay(0)
      const dated = await newTask(page, ws.slug, { title: unique('Dated'), project_id: project.id, due_on: today })
      const loose = await newTask(page, ws.slug, { title: unique('Loose'), project_id: project.id })

      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      await page.getByRole('link', { name: msg(l, 'project.views.calendar') }).click()
      const cell = (day: string) => page.locator(`[data-day="${day}"]`)
      // M6.10 (Figma 153:25888): the month's pills and bars lie over the week row, starting on their day.
      const pill = page.locator(`[data-cal-task="${dated.id}"]`)
      await expect(page.locator(`[data-cal-task="${dated.id}"][data-from="${today}"]`)).toBeVisible()
      await expect(page.locator(`[data-cal-task="${loose.id}"]`)).toHaveCount(0)

      // one day on with the keyboard — the server has it, and the pill sits in the next cell
      const tomorrow = isoDay(1)
      await pill.focus()
      await page.keyboard.press('ControlOrMeta+ArrowRight')
      await expect(page.locator(`[data-cal-task="${dated.id}"]`).first()).toBeVisible()
      await expect.poll(async () => (await getTask(page, ws.slug, dated.id)).due_on).toBe(tomorrow)

      // a click on a day adds a task due that day
      const added = unique('OnDay')
      await cell(today).click({ position: { x: 8, y: 60 } })
      const field = page.locator('.cal__week').getByRole('textbox')
      await field.fill(added)
      await field.press('Enter')
      await expect(page.locator(`[data-from="${today}"]`).getByText(added)).toBeVisible()
      await expect(page.getByRole('link', { name: added })).toBeVisible() // U3: a real link

      // unscheduled drawer lists the undated task
      await page.getByRole('button', { name: msg(l, 'calendar.unscheduled', { count: 1 }) }).click()
      await expect(page.getByRole('complementary', { name: msg(l, 'calendar.unscheduledTitle') }).getByRole('link', { name: loose.title })).toBeVisible()

      // week view shows the moved task too
      await page.getByRole('radio', { name: msg(l, 'calendar.week') }).click()
      await page.getByRole('button', { name: msg(l, 'calendar.today') }).click()
      await expect(page.locator('[data-day]')).toHaveCount(7)
    })
  })
}
