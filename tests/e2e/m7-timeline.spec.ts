import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, getTask, isoDay, LOCALES, msg, msgIn, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.5 Timeline (Figma 167:26618, dev notes 1–5) in en, hu, de, ru and es, on a desktop (1440×900) and
 * a phone (390×844, read-only). Bars, a dot, a diamond, a dependency conflict; Alt+→ moves a bar (If-Match,
 * Undo puts it back), a drag moves a dot, Unscheduled schedules from the keyboard, a stale version is the
 * info toast; the phone only reads; reduced motion; the WCAG audit in both themes.
 * Screenshots: test-results/m7-timeline/.
 */
test.use({ actionTimeout: 10_000 })

const tl = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('timeline', l, key, values)

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(300)
  await page.screenshot({ path: `test-results/m7-timeline/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png` })
}

/** A small plan around today: a range, a successor starting too early, a due-only task, a milestone, one unscheduled. */
async function plan(page: Page, slug: string) {
  const project = await newProject(page, slug, unique('Timeline'))
  const section = (await call<{ sections: { id: string }[] }>(page, 'GET', `/api/v1/w/${slug}/projects/${project.id}/tasks`)).json.sections[0]?.id ?? null
  const make = (title: string, extra: Record<string, unknown>) => newTask(page, slug, { title, project_id: project.id, section_id: section, ...extra })
  const wire = await make(unique('Wireframes'), { start_on: isoDay(-3), due_on: isoDay(1) })
  const visual = await make(unique('Visual'), { start_on: isoDay(0), due_on: isoDay(4) })
  const qa = await make(unique('QA'), { due_on: isoDay(3) })
  const launch = await make(unique('Launch'), { due_on: isoDay(6) })
  expect((await call(page, 'POST', `/api/v1/w/${slug}/tasks/${launch.id}/convert`, { to: 'milestone' }, { 'If-Match': `"${launch.version}"` })).status).toBe(200)
  const loose = await make(unique('Press kit'), {})
  expect((await call(page, 'PUT', `/api/v1/w/${slug}/tasks/${visual.id}/dependencies`, { blocker_ids: [wire.id] })).status).toBe(200)
  return { project, wire, visual, qa, launch, loose }
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.5 timeline (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('bars, dot, diamond, conflict; move with Alt+→ and undo; drag a dot; schedule from Unscheduled; a 409', async ({ page, isMobile }) => {
      test.skip(isMobile, 'the phone only reads (its own flow)')
      test.setTimeout(120_000)
      const ws = await workspace(page)
      const p = await plan(page, ws.slug)
      await page.goto(`/w/${ws.slug}/p/${p.project.id}`)
      await page.getByTestId('tab-timeline').click()
      await expect(page).toHaveURL(new RegExp(`/p/${p.project.id}/timeline`))
      const item = (id: string) => page.locator(`[data-tl-task="${id}"]`)
      await expect(item(p.visual.id)).toHaveClass(/is-bar/)
      await expect(item(p.qa.id)).toHaveClass(/is-dot/)
      await expect(item(p.launch.id)).toHaveClass(/is-milestone/)
      await expect(page.getByTestId('timeline-conflict-icon')).toHaveAttribute('aria-label', tl(l, 'conflict', { title: p.wire.title }))
      await expect(page.getByTestId('timeline-today-line')).toBeVisible()
      await shot(page, 'week', l, isMobile)

      // Alt+→: one day later, If-Match; the toast's Undo puts it back.
      await item(p.visual.id).focus()
      await page.keyboard.press('Alt+ArrowRight')
      await expect(page.getByText(tl(l, 'toast.moved'))).toBeVisible()
      await expect.poll(async () => (await getTask(page, ws.slug, p.visual.id)).due_on).toBe(isoDay(5))
      expect((await getTask(page, ws.slug, p.visual.id)).start_on).toBe(isoDay(1))
      await shot(page, 'moved', l, isMobile)
      await page.getByRole('button', { name: msg(l, 'actions.undo') }).first().click()
      await expect.poll(async () => (await getTask(page, ws.slug, p.visual.id)).due_on).toBe(isoDay(4))
      for (const close of await page.locator('.vt-toast__close').all()) await close.click().catch(() => undefined)

      // A drag by two days on the dot (whole days snap).
      const day = await page.locator('.tl__probe').evaluate((el) => (el as HTMLElement).offsetWidth)
      const box = (await item(p.qa.id).boundingBox())!
      await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2)
      await page.mouse.down()
      await page.mouse.move(box.x + box.width / 2 + day, box.y + box.height / 2, { steps: 4 })
      await page.mouse.move(box.x + box.width / 2 + day * 2 + 4, box.y + box.height / 2, { steps: 4 })
      await expect(page.locator('.tl__ghost')).toBeVisible()
      await expect(page.locator('.tl__tip')).toBeVisible()
      await shot(page, 'dragging', l, isMobile)
      await page.mouse.up()
      await expect.poll(async () => (await getTask(page, ws.slug, p.qa.id)).due_on).toBe(isoDay(5))

      // Unscheduled: Alt+→ on the tray item schedules it for today.
      await page.getByTestId('timeline-tray-toggle').click()
      await expect(page.getByTestId('timeline-tray')).toBeVisible()
      await shot(page, 'tray', l, isMobile)
      await page.getByTestId('timeline-tray-item').filter({ hasText: p.loose.title }).focus()
      await page.keyboard.press('Alt+ArrowRight')
      await expect.poll(async () => (await getTask(page, ws.slug, p.loose.id)).due_on).toBe(isoDay(0))
      await expect(item(p.loose.id)).toBeVisible()

      // Someone else changed the task meanwhile (realtime would bring it in a second — the answer here is
      // the 409 a stale If-Match gets, with the current task; Pest checks the server's side): the newer
      // dates stay, an info toast.
      const now = await getTask(page, ws.slug, p.wire.id)
      await page.route(new RegExp(`/api/v1/w/[^/]+/tasks/${p.wire.id}$`), async (route) => {
        if (route.request().method() !== 'PATCH') return route.continue()
        await route.fulfill({ status: 409, json: { message: 'Conflict', code: 'version_conflict', errors: {}, current: { ...now, due_on: isoDay(2), version: (now.version as number) + 1 } } })
      }, { times: 1 })
      await item(p.wire.id).focus()
      await page.keyboard.press('Alt+ArrowRight')
      await expect(page.getByText(tl(l, 'toast.changedBySomeone'))).toBeVisible()
      await expect(item(p.wire.id)).toHaveAttribute('data-to', isoDay(2))

      // Zoom: Month draws month bands; Day the widest columns.
      await page.getByTestId('timeline-zoom-month').click()
      await expect(page.locator('.tl__tick').first()).toBeVisible()
      await shot(page, 'month', l, isMobile)
      await page.getByTestId('timeline-zoom-day').click()
      await expect(page.locator('.tl__day').first()).toBeVisible()
      await page.getByTestId('timeline-today').click()
    })

    test('the phone only reads: no drag, no tray, a tap opens the task', async ({ page, isMobile }) => {
      test.skip(!isMobile, 'phone flow')
      const ws = await workspace(page)
      const p = await plan(page, ws.slug)
      await page.goto(`/w/${ws.slug}/p/${p.project.id}/timeline`)
      await expect(page.getByText(tl(l, 'viewOnly'))).toBeVisible()
      await expect(page.getByTestId('timeline-tray-toggle')).toHaveCount(0)
      await expect(page.locator(`[data-tl-task="${p.visual.id}"] [data-edge]`)).toHaveCount(0)
      await shot(page, 'phone', l, isMobile)
      await page.locator(`[data-tl-task="${p.qa.id}"]`).tap()
      await expect(page).toHaveURL(new RegExp(`task=${p.qa.id}`))
      expect((await getTask(page, ws.slug, p.qa.id)).due_on).toBe(isoDay(3))
    })

    test('reduced motion: nothing animates', async ({ page, isMobile }) => {
      test.skip(isMobile, 'desktop')
      await page.emulateMedia({ reducedMotion: 'reduce' })
      const ws = await workspace(page)
      const p = await plan(page, ws.slug)
      await page.goto(`/w/${ws.slug}/p/${p.project.id}/timeline`)
      const handle = page.locator(`[data-tl-task="${p.visual.id}"] [data-edge="to"]`)
      await expect(handle).toHaveCount(1)
      // The design package's reduced-motion reset leaves 0.01 ms: nothing a person sees.
      expect(Number.parseFloat(await handle.evaluate((el) => getComputedStyle(el).transitionDuration))).toBeLessThan(0.001)
    })

    test('the timeline passes the WCAG audit in both themes', async ({ page, isMobile }) => {
      test.setTimeout(120_000)
      const ws = await workspace(page)
      const p = await plan(page, ws.slug)
      const found: string[] = []
      try {
        for (const theme of ['dark', 'light'] as const) {
          expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
          await page.goto(`/w/${ws.slug}/p/${p.project.id}/timeline`)
          await expect(page.locator(`[data-tl-task="${p.visual.id}"]`)).toBeVisible()
          if (!isMobile) await page.getByTestId('timeline-tray-toggle').click()
          await page.mouse.move(0, 0)
          await page.waitForTimeout(400)
          for (const v of await audit(page)) {
            const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
            if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
            found.push(`${theme}: [${v.rule}] ${v.target} — ${v.detail}`)
          }
          await shot(page, 'audit', l, isMobile, theme)
        }
      } finally {
        await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
      }
      expect(found).toEqual([])
    })
  })
}
