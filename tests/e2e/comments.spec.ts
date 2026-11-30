import { expect, test, type Page } from '@playwright/test'
import { call, cleanUp, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M2.1 (spec 8.2, Figma 114:4199) in en, hu, de, ru and es: the description, comments with a
 * mention, a reaction, pinning, deleting with Undo, and the activity on the same timeline.
 */
const panel = (page: Page) => page.locator('.panel[role="dialog"]')

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`comments and activity (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('describe, comment with a mention, react, pin, delete and undo', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Talk'), project_id: project.id })
      const me = (await call<{ data: { sub: string; name: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/members`)).json.data[0]!
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      await expect(panel(page)).toBeVisible()

      // The description: written in the editor, saved when leaving it, shown as formatted text.
      await panel(page).getByRole('button', { name: msg(l, 'collab.description.edit') }).click()
      const description = panel(page).locator('.desc .rte__area')
      await description.click()
      await page.keyboard.type('Plan for the launch')
      await panel(page).locator('.panel__titleinput').click() // leave the editor
      await expect(panel(page).locator('.desc .rt')).toContainText('Plan for the launch')

      // A comment that mentions me: typed, picked from the @ list, sent with ⌘/Ctrl+Enter.
      const composer = panel(page).getByRole('textbox', { name: msg(l, 'collab.composer.label') })
      await composer.click()
      await page.keyboard.type('Looks good ')
      await page.keyboard.type(`@${me.name.split(' ')[0]!.slice(0, 3)}`)
      await expect(page.locator('.mentions [role="option"]').first()).toBeVisible()
      await page.keyboard.press('Enter')
      await page.keyboard.press(process.platform === 'darwin' ? 'Meta+Enter' : 'Control+Enter')
      const comment = panel(page).locator('.tl__list .comment').filter({ hasText: 'Looks good' })
      await expect(comment).toBeVisible()
      await expect(comment.locator('.rt__mention')).toHaveText(`@${me.name}`)

      // The description edit shows on the timeline too.
      await panel(page).getByRole('tab', { name: msg(l, 'collab.tabs.all') }).click()
      await expect(panel(page).locator('.activity', { hasText: msg(l, 'collab.activity.description', { name: me.name }) })).toBeVisible()

      // React, then pin it to the top.
      await comment.locator('.reaction--add').click()
      await page.getByRole('button', { name: msg(l, 'collab.reaction.react', { emoji: '🎉' }) }).click()
      await expect(comment.locator('.reaction[aria-pressed="true"]')).toContainText('🎉 1')
      await comment.getByRole('button', { name: msg(l, 'collab.comment.actions') }).click()
      await page.getByRole('menuitem', { name: msg(l, 'collab.comment.pin') }).click()
      await expect(panel(page).locator('.comment--pinned')).toContainText('Looks good')

      // Delete: its place stays as "deleted"; Undo brings it back.
      await comment.getByRole('button', { name: msg(l, 'collab.comment.actions') }).click()
      await page.getByRole('menuitem', { name: msg(l, 'collab.comment.delete') }).click()
      await expect(panel(page).locator('.comment__deleted')).toHaveText(msg(l, 'collab.comment.deletedText'))
      await page.locator('.vt-toast').last().getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(panel(page).locator('.tl__list .comment').filter({ hasText: 'Looks good' })).toBeVisible()
    })
  })
}

test('a comment shows up in another window without a reload', async ({ page, browser }, info) => {
  test.skip(info.project.name === 'mobile', 'one pair of windows is enough')
  await page.goto('/workspaces/new')
  await useLocale(page, 'en')
  const ws = await workspace(page)
  const project = await newProject(page, ws.slug)
  const task = await newTask(page, ws.slug, { title: unique('Live talk'), project_id: project.id })
  const other = await browser.newContext({ storageState: 'tests/e2e/.auth/user.json', ignoreHTTPSErrors: true })
  const second = await other.newPage()
  const subscribed = new Promise<void>((resolve) => {
    second.on('websocket', (socket) => socket.on('framereceived', ({ payload }) => {
      if (String(payload).includes('subscription_succeeded') && String(payload).includes('private-project.')) resolve()
    }))
  })
  await second.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
  await subscribed
  await call(page, 'POST', `/api/v1/w/${ws.slug}/tasks/${task.id}/comments`, { body: { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Hello from the other side' }] }] } })
  await expect(second.locator('.tl__list .comment', { hasText: 'Hello from the other side' })).toBeVisible({ timeout: 5000 })
  await other.close()
  await cleanUp(page)
})
