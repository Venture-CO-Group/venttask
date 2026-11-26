import { expect, test } from '@playwright/test'
import { cleanUp, getTask, msg, newProject, newTask, unique, useLocale, workspace } from './support/app'

/** M1.5 (Figma 121:9510): offline, changes wait on the device; back online, they are sent. */
test('changes made offline wait on the device and sync when the connection is back', async ({ page, context }) => {
  await page.goto('/workspaces/new')
  await useLocale(page, 'en')
  const ws = await workspace(page)
  const project = await newProject(page, ws.slug)
  const a = await newTask(page, ws.slug, { title: unique('Offline A'), project_id: project.id })
  const b = await newTask(page, ws.slug, { title: unique('Offline B'), project_id: project.id })
  await page.goto(`/w/${ws.slug}/p/${project.id}`)
  await expect(page.locator('.row__text', { hasText: a.title })).toBeVisible()

  await context.setOffline(true)
  await page.getByRole('checkbox', { name: msg('en', 'project.complete', { title: a.title }) }).click()
  await page.locator('.row', { hasText: b.title }).locator('.prio').click()
  await page.getByRole('menuitem', { name: msg('en', 'project.priority.high') }).click()

  // Nothing jumped back; the banner says two changes wait on this device.
  const banner = page.locator('.offline')
  await expect(banner).toBeVisible()
  await expect(banner).toContainText('2 changes are saved on this device')
  await expect(page.getByRole('checkbox', { name: msg('en', 'project.complete', { title: a.title }) })).toHaveAttribute('aria-checked', 'true')
  await expect(page.locator('.vt-toast--error')).toHaveCount(0)

  await context.setOffline(false)
  await expect(page.locator('.vt-toast', { hasText: 'Back online · 2 changes synced' })).toBeVisible({ timeout: 20_000 })
  await expect(banner).toHaveCount(0)
  expect((await getTask(page, ws.slug, a.id)).completed).toBe(true)
  expect((await getTask(page, ws.slug, b.id)).priority).toBe('high')
  await cleanUp(page)
})
