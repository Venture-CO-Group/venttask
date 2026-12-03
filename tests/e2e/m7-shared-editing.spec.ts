import { expect, test, type BrowserContext, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, getTask, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.11 (Figma 167:26638, ADR-0024) — the task panel's description edited together, behind
 * venttask.features.crdt (skipped while it is off: the CRDT endpoints are 404 then, and the panel
 * keeps the classic editor). In en, hu, de, ru and es, on a desktop (1440×900) and a phone (390×844).
 *
 * Two browser contexts open the same task: what one types shows up in the other (≤ 1 s locally);
 * a /v1 PATCH resets both to the canonical text with the info toast; a refused sync is a danger
 * toast with Retry; offline keeps typing; a reader follows with the lock note; losing access closes
 * the session with the danger card. The e2e account is one person: both contexts are the same
 * member, so the presence row (others only) stays empty here — names, colours and labels are
 * covered by Vitest (CrdtDescription.spec, presence.spec); the label's motion and phone rules are
 * checked on the rendered CSS below. WCAG audit on the panel. Screenshots: test-results/m7-shared-editing/.
 */
test.use({ actionTimeout: 10_000 })
test.setTimeout(150_000)

const words = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })
const LIMIT = Number(process.env.E2E_LATENCY_MS ?? (process.env.CI ? 3000 : 1000))

async function shot(page: Page, name: string, locale: Locale, mobile: boolean) {
  await page.waitForTimeout(300)
  await page.screenshot({ path: `test-results/m7-shared-editing/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })
}

const shared = (page: Page) => page.getByTestId('crdt-description')
const area = (page: Page) => shared(page).locator('.rte__area')

async function typeAt(page: Page, text: string) {
  await area(page).click()
  await page.keyboard.press('End')
  await page.keyboard.type(text)
}

/** The rendered rule for a caret's name label (scoped CSS): its animation and whether it shows. */
async function labelStyle(page: Page): Promise<{ animation: string; display: string }> {
  return shared(page).evaluate((root) => {
    const caret = document.createElement('span')
    caret.className = 'crdt-caret'
    const label = document.createElement('span')
    label.className = 'crdt-caret__label'
    label.textContent = 'Anna'
    caret.append(label)
    root.append(caret)
    const style = getComputedStyle(label)
    const out = { animation: style.animationName, display: style.display }
    caret.remove()
    return out
  })
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.11 shared description editing (${locale})`, () => {
    let other: BrowserContext | null = null
    test.beforeEach(async ({ page }) => {
      await page.goto('/me/workspaces')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => {
      await other?.close()
      other = null
      await cleanUp(page)
    })

    test('two contexts edit at once, reset, failure toast, offline, reader, access lost', async ({ page, browser, isMobile }, info) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Shared'), project_id: project.id })
      const base = `/api/v1/w/${ws.slug}/crdt/task_description/${task.id}`
      test.skip((await call(page, 'GET', base)).status === 404, 'venttask.features.crdt is off in this environment')
      const patched = await call(page, 'PATCH', `/api/v1/w/${ws.slug}/tasks/${task.id}`, { description: words('Goal: launch the landing pages.') }, { 'If-Match': `"${task.version}"` })
      expect(patched.status).toBe(200)

      const url = `/w/${ws.slug}/p/${project.id}?task=${task.id}`
      await page.goto(url)
      await expect(shared(page)).toBeVisible()
      await expect(area(page)).toContainText('Goal: launch the landing pages.')
      await expect(shared(page).getByTestId('crdt-synced')).toHaveText(msg(l, 'collab.crdt.synced'))

      other = await browser.newContext({ storageState: 'tests/e2e/.auth/user.json', ignoreHTTPSErrors: true, viewport: info.project.use.viewport ?? undefined, isMobile, hasTouch: isMobile })
      const second = await other.newPage()
      await second.goto(url)
      await expect(area(second)).toContainText('Goal: launch the landing pages.')

      // Both type; each sees the other's words — converged.
      const started = Date.now()
      await typeAt(page, ' Anna was here.')
      await expect(area(second)).toContainText('Anna was here.', { timeout: 5_000 })
      expect(Date.now() - started, 'the other context shows it within the limit').toBeLessThan(LIMIT + 1_500) // + typing time
      await typeAt(second, ' Bence too.')
      await expect(area(page)).toContainText('Bence too.', { timeout: 5_000 })
      await expect(area(page)).toHaveText(await area(second).innerText(), { timeout: 5_000 })
      await shot(page, 'editing', l, isMobile)

      // The text becomes the description (checkpoint on blur), the canonical one the API serves.
      await page.getByTestId('crdt-description').locator('.crdt__title').click()
      await expect.poll(async () => JSON.stringify((await getTask(page, ws.slug, task.id)).description), { timeout: 10_000 }).toContain('Bence too.')

      // Reduced motion: the caret label does not animate; a phone shows no label (colour only).
      expect((await labelStyle(page)).display).toBe(isMobile ? 'none' : 'block')
      await page.emulateMedia({ reducedMotion: 'reduce' })
      expect((await labelStyle(page)).animation).toBe('none')
      await page.emulateMedia({ reducedMotion: 'no-preference' })
      expect((await labelStyle(page)).animation).not.toBe('none')

      // A write from elsewhere (/v1 PATCH): both start again from it, with the info toast.
      const now = await getTask(page, ws.slug, task.id)
      const api = await call(page, 'PATCH', `/api/v1/w/${ws.slug}/tasks/${task.id}`, { description: words('Rewritten through the API.') }, { 'If-Match': `"${now.version}"` })
      expect(api.status).toBe(200)
      await expect(area(page)).toHaveText('Rewritten through the API.', { timeout: 10_000 })
      await expect(area(second)).toHaveText('Rewritten through the API.', { timeout: 10_000 })
      await expect(page.locator('.vt-toast').filter({ hasText: msg(l, 'collab.crdt.resetTitle') })).toBeVisible()
      await shot(page, 'reset-toast', l, isMobile)

      // A refused sync: the danger toast with Retry stays; Retry sends it once it goes through.
      const updates = new RegExp(`${base}/updates$`)
      const pulls = new RegExp(`${base}/updates\\?`)
      await page.route(updates, (route) => (route.request().method() === 'POST' ? route.fulfill({ status: 500, json: { message: 'x', errors: {}, code: 'server_error' } }) : route.continue()))
      await typeAt(page, ' Kept here.')
      const failed = page.locator('.vt-toast--error').filter({ hasText: msg(l, 'collab.crdt.failedTitle') })
      await expect(failed).toBeVisible({ timeout: 10_000 })
      await expect(shared(page).getByTestId('crdt-error')).toBeVisible()
      await shot(page, 'sync-failed', l, isMobile)
      await page.unroute(updates)
      await failed.getByRole('button', { name: msg(l, 'actions.retry') }).click()
      await expect(area(second)).toContainText('Kept here.', { timeout: 10_000 })
      await expect(shared(page).getByTestId('crdt-synced')).toBeVisible({ timeout: 10_000 })

      // Offline: the warning badge and the note; typing goes on and arrives when back.
      await page.context().setOffline(true)
      await typeAt(page, ' Typed offline.')
      await expect(shared(page).getByTestId('crdt-offline').or(shared(page).getByTestId('crdt-reconnecting'))).toBeVisible({ timeout: 10_000 })
      await shot(page, 'offline', l, isMobile)
      await page.context().setOffline(false)
      await expect(area(second)).toContainText('Typed offline.', { timeout: 15_000 })

      // Access lost: the session closes with the danger card; the text stays to copy; Close panel.
      await page.route(pulls, (route) => route.fulfill({ status: 404, json: { message: 'Not found', errors: {}, code: 'not_found' } }))
      await typeAt(second, ' One more.')
      const card = shared(page).getByTestId('crdt-revoked')
      await expect(card).toBeVisible({ timeout: 10_000 })
      await expect(card).toContainText(msg(l, 'collab.crdt.revokedTitle'))
      await expect(area(page)).toHaveAttribute('contenteditable', 'false')
      await shot(page, 'revoked', l, isMobile)
      await card.getByRole('button', { name: msg(l, 'collab.crdt.closePanel') }).click()
      await expect(shared(page)).toHaveCount(0)
      await page.unroute(pulls)

      // A reader: live changes, no tool row, the lock note.
      await page.route(new RegExp(`${base}$`), async (route) => {
        if (route.request().method() !== 'GET') return route.continue()
        const response = await route.fetch()
        const json = (await response.json()) as { data: Record<string, unknown> }
        await route.fulfill({ response, json: { data: { ...json.data, can_edit: false } } })
      })
      // The account (and its language) is shared with other flows: set it again before the reload.
      expect((await call(page, 'PATCH', '/me/profile', { locale: l })).status).toBeLessThan(400)
      await page.goto(url)
      await expect(shared(page).getByTestId('crdt-readonly')).toHaveText(msg(l, 'collab.crdt.readOnly'))
      await expect(area(page)).toHaveAttribute('contenteditable', 'false')
      await typeAt(second, ' Live for the reader.')
      await expect(area(page)).toContainText('Live for the reader.', { timeout: 10_000 })
      await shot(page, 'reader', l, isMobile)

      // af__summary: the assignee field's empty state (M7.2a), out of this package's scope.
      const found = (await audit(page)).filter((v) => !(v.rule === 'color-contrast' && /\.vt-|shell__badge|tabbar__badge|af__summary/.test(v.target)))
      expect(found.map((v) => `[${v.rule}] ${v.target} — ${v.detail}`)).toEqual([])
    })
  })
}
