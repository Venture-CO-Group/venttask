import { expect, test, type Page } from '@playwright/test'
import { call, cleanUp, newProject, newTask, unique, useLocale, workspace } from './support/app'

/**
 * M1.5 (ADR-0012): two clients of one project — what one changes, the other shows within about a
 * second, without a reload. (Presence needs two accounts: one account in two windows is one member.)
 */
test.describe('live sync between two clients', () => {
  test('a change in one window shows up in the other without a reload', async ({ page, browser }, info) => {
    test.skip(info.project.name === 'mobile', 'one pair of windows is enough')
    await page.goto('/workspaces/new')
    await useLocale(page, 'en')
    const ws = await workspace(page)
    const project = await newProject(page, ws.slug)
    const task = await newTask(page, ws.slug, { title: unique('Live'), project_id: project.id })
    const url = `/w/${ws.slug}/p/${project.id}`

    const other = await browser.newContext({ storageState: 'tests/e2e/.auth/user.json', ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 } })
    const second: Page = await other.newPage()
    // The latency is measured from a listening client: wait until its project channel is subscribed.
    const subscribed = new Promise<void>((resolve) => {
      second.on('websocket', (socket) => socket.on('framereceived', ({ payload }) => {
        if (String(payload).includes('subscription_succeeded') && String(payload).includes(`private-project.`)) resolve()
      }))
    })
    await Promise.all([page.goto(url), second.goto(url)])
    await subscribed
    await expect(second.locator('.row__text', { hasText: task.title })).toBeVisible()

    const renamed = `${task.title} (renamed)`
    await page.locator('.row', { hasText: task.title }).focus()
    await page.keyboard.press('Enter')
    const edit = page.locator('.row__edit')
    await edit.fill(renamed)
    const started = Date.now()
    await edit.press('Enter')
    await expect(second.locator('.row__text', { hasText: renamed })).toBeVisible({ timeout: 5000 })
    const ms = Date.now() - started
    // Spec: within a second. A loaded CI machine gets slack (E2E_LATENCY_MS); locally it is 1 s.
    expect(ms, 'another client sees a change within the limit').toBeLessThan(Number(process.env.E2E_LATENCY_MS ?? (process.env.CI ? 3000 : 1000)))

    // A task added in one window appears in the other.
    const added = unique('Arrived')
    await call(page, 'POST', `/api/v1/w/${ws.slug}/tasks`, { title: added, project_id: project.id })
    await expect(second.locator('.row__text', { hasText: added })).toBeVisible({ timeout: 5000 })

    await other.close()
    await cleanUp(page)
  })
})
