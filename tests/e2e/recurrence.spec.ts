import { expect, test } from '@playwright/test'
import { call, cleanUp, isoDay, LOCALES, msg, newProject, newTask, track, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M3.5 (spec 8.1, 8.4; Figma 114:5098) in en, hu, de, ru and es: set a task to repeat daily and
 * complete it — exactly one next instance appears, due tomorrow; make a task wait on another — it
 * gets the clock mark until the other is done.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`repeat and waits-on (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('a daily task repeats once when completed; a waiting task is marked', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const title = unique('Daily')
      const task = await newTask(page, ws.slug, { title, project_id: project.id, due_on: isoDay(0) })
      const blocker = await newTask(page, ws.slug, { title: unique('Blocker'), project_id: project.id })

      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      const dialog = page.locator('.panel[role="dialog"]')
      await dialog.getByRole('button', { name: msg(l, 'project.repeat.pick', { value: msg(l, 'project.repeat.none') }) }).click()
      await page.getByRole('menuitem', { name: msg(l, 'project.repeat.daily'), exact: true }).click()
      await expect(dialog.getByText(msg(l, 'project.repeat.hint'))).toBeVisible()

      // waits on the other task
      await dialog.getByRole('button', { name: msg(l, 'project.waiting.none') }).click()
      await dialog.locator('.ts__option', { hasText: blocker.title }).click()
      await expect(dialog.locator('.ts__chip', { hasText: blocker.title })).toBeVisible()
      await page.keyboard.press('Escape')
      await page.keyboard.press('Escape')
      const row = page.locator('[role="row"]', { hasText: title }).first()
      await expect(row.getByTitle(msg(l, 'project.waiting.blocked'))).toBeVisible()
      await expect(row.getByTitle(msg(l, 'project.repeat.repeats'))).toBeVisible()

      // complete it: the next instance appears once, due tomorrow
      await row.getByRole('checkbox').check()
      await expect(page.locator('.row__text', { hasText: title })).toHaveCount(2)
      const tasks = (await call<{ data: { id: string; title: string; due_on: string | null; completed: boolean }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/tasks`)).json.data.filter((t) => t.title === title)
      expect(tasks.map((t) => [t.completed, t.due_on]).sort()).toEqual([[false, isoDay(1)], [true, isoDay(0)]])
      for (const t of tasks) track(ws.slug, t.id)
    })
  })
}
