import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, getTask, isoDay, LOCALES, msg, mySub, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.4 (spec 23.4) — T5 estimate and time tracking (Figma 142:21718) and U7 focus mode with the
 * Pomodoro (142:22586), in en, hu, de, ru and es, on a desktop (1440×900) and a phone (390×844),
 * the WCAG audit on the panel's time section, the entry form, the topbar timer and focus mode in
 * both themes. Screenshots: test-results/m6-time/.
 */
test.use({ actionTimeout: 10_000 })

const panel = (page: Page) => page.locator('.panel[role="dialog"]')
const pill = (page: Page) => page.getByTestId('timer-pill')

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-time/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png` })
}

/** The e2e account's one timer and Pomodoro never outlive a test. */
async function reset(page: Page) {
  await call(page, 'POST', '/api/v1/me/timer/stop')
  await call(page, 'PUT', '/api/v1/me/focus', { phase: null })
}

const duration = (l: Locale, minutes: number) => {
  const h = Math.floor(minutes / 60)
  const m = minutes % 60
  return h > 0 && m > 0 ? msg(l, 'time.duration.hm', { h, m }) : h > 0 ? msg(l, 'time.duration.h', { h }) : msg(l, 'time.duration.m', { m })
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.4 time (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
      await reset(page)
    })
    test.afterEach(async ({ page }) => {
      await reset(page)
      await cleanUp(page)
    })

    test('estimate with If-Match; the timer runs across pages from the topbar; manual entries with Undo; a refusal jumps back', async ({ page, isMobile }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Time'))
      const task = await newTask(page, ws.slug, { title: unique('Review hero copy'), project_id: project.id })
      await newTask(page, ws.slug, { title: unique('Check DE / RU length'), parent_id: task.id })

      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      await expect(panel(page).getByTestId('time-section')).toBeVisible()
      await expect(panel(page).getByTestId('time-row')).toHaveText(msg(l, 'time.row.none'))

      // The estimate takes "1,5 h" (any language) and saves with If-Match.
      await panel(page).getByTestId('estimate-value').click()
      await page.getByTestId('estimate-input').fill('1,5 h')
      await page.getByTestId('estimate-input').press('Enter')
      await expect(panel(page).getByTestId('estimate-value')).toHaveText(duration(l, 90))
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).estimate_minutes).toBe(90)
      expect((await getTask(page, ws.slug, task.id)).version).toBe(task.version + 1)

      // Start: the topbar pill shows it, and it keeps running on another page.
      await panel(page).getByTestId('timer-toggle').click()
      await expect(pill(page)).toBeVisible()
      if (!isMobile) await expect(pill(page)).toContainText(task.title)
      await expect(panel(page).getByTestId('time-entry-running')).toBeVisible()
      await shot(page, 'panel-running', l, isMobile)
      await page.goto(`/w/${ws.slug}`)
      await expect(pill(page)).toBeVisible()
      await expect(page.getByTestId('timer-clock')).toHaveText(/^0:0\d:\d\d$/)
      // ■ stops it, from any page.
      await page.getByTestId('timer-stop').click()
      await expect(pill(page)).toHaveCount(0)
      await expect.poll(async () => (await call<{ data: { total_minutes: number } }>(page, 'GET', `/api/v1/w/${ws.slug}/tasks/${task.id}/time`)).json.data.total_minutes).toBe(1)

      // A manual entry: 45 minutes with a note.
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      await panel(page).getByTestId('time-add').click()
      await page.getByTestId('time-entry-amount').fill('45m')
      await page.getByTestId('time-entry-note').fill('Copy variants')
      await page.getByTestId('time-entry-save').click()
      const noted = panel(page).getByTestId('time-entry').filter({ hasText: 'Copy variants' })
      await expect(noted).toContainText(duration(l, 45))
      await expect(panel(page).getByTestId('time-row')).toHaveText(msg(l, 'time.row.logged', { time: duration(l, 46) }))
      await shot(page, 'panel-entries', l, isMobile)

      // Delete it — the Undo brings it back (rule 4).
      await noted.getByTestId('time-entry-delete').click()
      await expect(noted).toHaveCount(0)
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(panel(page).getByTestId('time-entry').filter({ hasText: 'Copy variants' })).toHaveCount(1)

      // A refused entry jumps back with an error toast (rule 6).
      await refuseNext(page, 'POST', /\/time-entries$/)
      await panel(page).getByTestId('time-add').click()
      await page.getByTestId('time-entry-amount').fill('20m')
      await page.getByTestId('time-entry-save').click()
      await expect(errorToast(page)).toBeVisible()
      await expect(panel(page).getByTestId('time-entry')).toHaveCount(2)

      // T on the open panel starts the timer; the CSV of my time is a download.
      await panel(page).getByRole('button', { name: msg(l, 'project.panel.close') }).focus()
      await page.keyboard.press('t')
      await expect(pill(page)).toBeVisible()
      const csv = await page.request.get(`/api/v1/w/${ws.slug}/time-entries/export`)
      expect(csv.status()).toBe(200)
      expect(csv.headers()['content-disposition']).toContain('attachment')
      expect(await csv.text()).toContain('Copy variants')
    })

    test('a timer running in my other workspace: only "running elsewhere", and stopping it from here starts mine', async ({ page, isMobile }) => {
      const here = await workspace(page, 0)
      const there = await workspace(page, 1)
      const secret = await newTask(page, there.slug, { title: unique('Other workspace task') })
      expect((await call(page, 'POST', `/api/v1/w/${there.slug}/tasks/${secret.id}/timer`)).status).toBe(201)
      const project = await newProject(page, here.slug, unique('Here'))
      const task = await newTask(page, here.slug, { title: unique('Pricing table'), project_id: project.id })

      await page.goto(`/w/${here.slug}/p/${project.id}?task=${task.id}`)
      await expect(pill(page)).toBeVisible()
      if (!isMobile) await expect(pill(page)).toContainText(msg(l, 'time.timer.elsewhereShort'))
      await expect(pill(page)).not.toContainText(secret.title)
      await panel(page).getByTestId('timer-toggle').click()
      const toast = page.locator('.vt-toast--error')
      await expect(toast).toContainText(msg(l, 'time.timer.elsewhere'))
      await expect(toast).not.toContainText(secret.title)
      await shot(page, 'elsewhere', l, isMobile)
      await toast.getByRole('button', { name: msg(l, 'time.timer.stopAndStart') }).click()
      await expect(panel(page).getByTestId('time-entry-running')).toBeVisible()
      if (!isMobile) await expect(pill(page)).toContainText(task.title)
    })

    test('focus mode: F (or the My Day button) — today only, the Pomodoro books the timer, Complete, Esc goes back', async ({ page, isMobile }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      const me = await mySub(page, ws.slug)
      const project = await newProject(page, ws.slug, unique('Focus'))
      const first = await newTask(page, ws.slug, { title: unique('Review hero copy'), project_id: project.id, assignee_sub: me, due_on: isoDay(0) })
      const second = await newTask(page, ws.slug, { title: unique('Approve pricing'), project_id: project.id, assignee_sub: me, due_on: isoDay(0) })
      const later = await newTask(page, ws.slug, { title: unique('Next week'), project_id: project.id, assignee_sub: me, due_on: isoDay(7) })

      await page.goto(`/w/${ws.slug}`)
      if (isMobile) await page.getByTestId('focus-open').click()
      else {
        await page.locator('main').click({ position: { x: 5, y: 5 } })
        await page.keyboard.press('f')
      }
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}/focus$`))
      await expect(page.getByRole('heading', { level: 1, name: msg(l, 'focus.title') })).toBeVisible()
      // Nothing else on the page: no sidebar, no topbar.
      await expect(page.locator('.shell__sidebar, .shell__topbar')).toHaveCount(0)
      // Today's tasks (the account may have older ones too): Next task brings mine to the front.
      await expect(page.locator('main')).toContainText(first.title)
      await expect(page.locator('main')).toContainText(second.title)
      await expect(page.locator('body')).not.toContainText(later.title)
      for (let i = 0; i < 30 && !((await page.getByTestId('focus-current').locator('h2').textContent()) ?? '').includes(first.title); i++) {
        await page.getByTestId('focus-next').click()
      }
      await expect(page.getByTestId('focus-current')).toContainText(first.title)
      await expect(page.getByTestId('pomodoro-time')).toHaveText('25:00')
      await expect(page.getByTestId('pomodoro-phase')).toHaveText(msg(l, 'focus.phase.focus', { round: 1, rounds: 4, focus: 25, short: 5 }))

      // Start: the current task's timer runs and notifications are held.
      await page.getByTestId('focus-toggle').click()
      await expect(page.getByTestId('focus-paused')).toBeVisible()
      await expect.poll(async () => (await call<{ data: { task_id: string | null } | null }>(page, 'GET', `/api/v1/w/${ws.slug}/timer`)).json.data?.task_id).not.toBeNull()
      await expect.poll(async () => (await call<{ data: { running: boolean } | null }>(page, 'GET', '/api/v1/me/focus')).json.data?.running).toBe(true)
      await shot(page, 'focus', l, isMobile)
      // A reload continues where it was (the state is the server's).
      await page.reload()
      await expect(page.getByTestId('focus-toggle')).toHaveText(msg(l, 'focus.pause'))
      // Pause: the timer stops.
      await page.getByTestId('focus-toggle').click()
      await expect.poll(async () => (await call<{ data: unknown }>(page, 'GET', `/api/v1/w/${ws.slug}/timer`)).json.data).toBeNull()

      // Complete moves on to the next task.
      await page.getByTestId('focus-complete').click()
      await expect.poll(async () => (await getTask(page, ws.slug, first.id)).completed).toBe(true)
      await expect(page.getByTestId('focus-current')).not.toContainText(first.title)

      // Esc: back to the previous page.
      await page.keyboard.press('Escape')
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}$`))
    })

    test('focus mode without motion: the ring stands still, numbers only', async ({ page }) => {
      await page.emulateMedia({ reducedMotion: 'reduce' })
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}/focus`)
      await expect(page.getByTestId('pomodoro-time')).toBeVisible()
      await expect(page.locator('.ring__arc')).toHaveCount(0)
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`the time section, the entry form, the topbar timer and focus mode pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(90_000)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const ws = await workspace(page)
          const me = await mySub(page, ws.slug)
          const project = await newProject(page, ws.slug, unique('Audit'))
          const task = await newTask(page, ws.slug, { title: unique('Audit task'), project_id: project.id, assignee_sub: me, due_on: isoDay(0) })
          await call(page, 'PATCH', `/api/v1/w/${ws.slug}/tasks/${task.id}`, { estimate_minutes: 360 }, { 'If-Match': `"${task.version}"` })
          await call(page, 'POST', `/api/v1/w/${ws.slug}/tasks/${task.id}/time-entries`, { minutes: 100, note: 'Copy variants A/B' })
          await call(page, 'POST', `/api/v1/w/${ws.slug}/tasks/${task.id}/timer`)
          const found: string[] = []
          const check = async (name: string) => {
            await page.waitForTimeout(400)
            for (const v of await audit(page)) {
              const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
              if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
              found.push(`${name}: [${v.rule}] ${v.target} — ${v.detail}`)
            }
            await shot(page, `audit-${name}`, l, isMobile, theme)
          }
          await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
          await expect(panel(page).getByTestId('time-entry-running')).toBeVisible()
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await panel(page).getByTestId('time-section').scrollIntoViewIfNeeded()
          await check('time-section')
          await panel(page).getByTestId('time-add').click()
          await expect(page.getByTestId('time-entry-form')).toBeVisible()
          await check('time-form')
          await page.keyboard.press('Escape')
          await page.goto(`/w/${ws.slug}/focus`)
          await expect(page.getByTestId('focus-current')).toBeVisible()
          await check('focus')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
