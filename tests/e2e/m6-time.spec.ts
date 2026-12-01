import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, getTask, isoDay, LOCALES, msg, msgIn, mySub, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.4 (spec 23.4) — T5 estimate and time tracking (Figma 142:21718) and U7 focus mode with the
 * Pomodoro (142:22586), in en, hu, de, ru and es, on a desktop (1440×900) and a phone (390×844),
 * the WCAG audit on the panel's time section, the entry form, the topbar timer and focus mode in
 * both themes. Screenshots: test-results/m6-time/.
 */
test.use({ actionTimeout: 10_000 })

const panel = (page: Page) => page.locator('.panel[role="dialog"]')
/** The topbar pill on a desktop; on a phone the pill floats above the tab bar (M6.10, Figma 155:26239). */
const pill = (page: Page) => page.locator('[data-testid="timer-pill"], [data-testid="phone-timer-pill"]')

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
      // ■ (✓ on a phone) stops it, from any page.
      await page.getByTestId('timer-stop').click()
      await expect(pill(page)).toHaveCount(0)
      await expect.poll(async () => (await call<{ data: { total_minutes: number } }>(page, 'GET', `/api/v1/w/${ws.slug}/tasks/${task.id}/time`)).json.data.total_minutes).toBe(1)

      // A manual entry (Figma 155:25963): 45 minutes with a note; a future day is refused at once.
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      await panel(page).getByTestId('time-add').click()
      await page.getByTestId('time-entry-day').fill(isoDay(1))
      await expect(page.getByTestId('time-entry-error')).toHaveText(msgIn('timetrack', l, 'form.future'))
      await page.getByTestId('time-entry-day').fill(isoDay(0))
      await page.getByTestId('time-entry-amount').fill('45m')
      await page.getByTestId('time-entry-note').fill('Copy variants')
      await page.getByTestId('time-entry-save').click()
      const noted = panel(page).getByTestId('time-entry').filter({ hasText: 'Copy variants' })
      await expect(noted).toContainText(duration(l, 45))
      await expect(noted).toContainText(msgIn('timetrack', l, 'source.manual'))
      await expect(panel(page).getByTestId('time-row')).toHaveText(msg(l, 'time.row.logged', { time: duration(l, 46) }))
      await shot(page, 'panel-entries', l, isMobile)

      // Edit it from its ··· menu: the same dialog, filled.
      await noted.getByTestId('time-entry-more').click()
      await page.getByTestId('time-entry-edit').click()
      await expect(page.getByTestId('time-entry-note')).toHaveValue('Copy variants')
      await page.getByTestId('time-entry-amount').fill('50m')
      await page.getByTestId('time-entry-save').click()
      await expect(noted).toContainText(duration(l, 50))

      // Delete it — "Time entry deleted (50 m)" with an Undo (rule 4).
      await noted.getByTestId('time-entry-more').click()
      await page.getByTestId('time-entry-delete').click()
      await expect(noted).toHaveCount(0)
      const undoToast = page.locator('.vt-toast').filter({ hasText: msgIn('timetrack', l, 'deleted', { time: duration(l, 50) }) })
      await undoToast.getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(panel(page).getByTestId('time-entry').filter({ hasText: 'Copy variants' })).toHaveCount(1)

      // A refused entry jumps back with an error toast (rule 6).
      await refuseNext(page, 'POST', /\/time-entries$/)
      await panel(page).getByTestId('time-add').click()
      await page.getByTestId('time-entry-amount').fill('20m')
      await page.getByTestId('time-entry-save').click()
      await expect(errorToast(page)).toBeVisible()
      await expect(panel(page).getByTestId('time-entry')).toHaveCount(2)

      // The CSV dialog (Figma 155:26037): scope chips, from–to, a download.
      await panel(page).getByTestId('time-export').click()
      await expect(page.getByTestId('time-export-dialog')).toBeVisible()
      await expect(page.getByTestId('time-export-task')).toBeVisible()
      await expect(page.getByTestId('time-export-project')).toBeVisible()
      const [download] = await Promise.all([page.waitForEvent('download'), page.getByTestId('time-export-download').click()])
      expect(download.suggestedFilename()).toMatch(/time\.csv$/)

      // T on the open panel starts the timer; the CSV of my time is a download.
      await panel(page).getByRole('button', { name: msg(l, 'project.panel.close') }).focus()
      await page.keyboard.press('t')
      await expect(pill(page)).toBeVisible()
      const csv = await page.request.get(`/api/v1/w/${ws.slug}/time-entries/export`)
      expect(csv.status()).toBe(200)
      expect(csv.headers()['content-disposition']).toContain('attachment')
      expect(await csv.text()).toContain('Copy variants')
    })

    test('a timer running in my other workspace: the warning block names it, "Stop it & start here" switches with an Undo', async ({ page, isMobile }) => {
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
      // Figma 155:26137: the block says where — my own workspace, mine to know.
      const block = panel(page).getByTestId('timer-elsewhere')
      await expect(block).toContainText(there.name)
      await expect(block).toContainText(msgIn('timetrack', l, 'elsewhere.text', { title: task.title }))
      await shot(page, 'elsewhere', l, isMobile)
      await block.getByTestId('timer-take-over').click()
      await expect(panel(page).getByTestId('time-entry-running')).toBeVisible()
      await expect(page.locator('.vt-toast').filter({ hasText: there.name })).toBeVisible()
      if (!isMobile) await expect(pill(page)).toContainText(task.title)
      // Undo: mine goes, the other one runs on.
      await page.locator('.vt-toast').filter({ hasText: there.name }).getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect.poll(async () => (await call<{ data: { workspace: { slug: string } | null } | null }>(page, 'GET', '/api/v1/me/timer')).json.data?.workspace?.slug).toBe(there.slug)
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

      // The Pomodoro's settings are a popover on the timer (Figma 155:26096), saved for me.
      await page.getByTestId('pomodoro-open').click()
      await expect(page.getByTestId('pomodoro-settings')).toBeVisible()
      await expect(page.getByTestId('pomodoro-focus')).toHaveText(msgIn('timetrack', l, 'pomodoro.min', { count: 25 }))
      await page.getByTestId('pomodoro-focus-more').click()
      await expect(page.getByTestId('pomodoro-focus')).toHaveText(msgIn('timetrack', l, 'pomodoro.min', { count: 30 }))
      await shot(page, 'pomodoro-settings', l, isMobile)
      await expect.poll(async () => (await call<{ data: { pomodoro: { focus: number } } }>(page, 'PATCH', '/api/v1/me/preferences', {})).json.data.pomodoro.focus).toBe(30)
      await page.getByTestId('pomodoro-focus-less').click()
      await expect.poll(async () => (await call<{ data: { pomodoro: { focus: number } } }>(page, 'PATCH', '/api/v1/me/preferences', {})).json.data.pomodoro.focus).toBe(25)
      await page.keyboard.press('Escape')

      // Start: notifications are held (a finished round is booked to the task, source pomodoro).
      await page.getByTestId('focus-toggle').click()
      await expect(page.getByTestId('focus-paused')).toBeVisible()
      await expect.poll(async () => (await call<{ data: { running: boolean } | null }>(page, 'GET', '/api/v1/me/focus')).json.data?.running).toBe(true)
      await shot(page, 'focus', l, isMobile)
      // A reload continues where it was (the state is the server's).
      await page.reload()
      await expect(page.getByTestId('focus-toggle')).toHaveText(msg(l, 'focus.pause'))
      // Pause.
      await page.getByTestId('focus-toggle').click()
      await expect.poll(async () => (await call<{ data: { running: boolean } | null }>(page, 'GET', '/api/v1/me/focus')).json.data?.running).toBe(false)

      // Complete moves on to the next task.
      await page.getByTestId('focus-complete').click()
      await expect.poll(async () => (await getTask(page, ws.slug, first.id)).completed).toBe(true)
      await expect(page.getByTestId('focus-current')).not.toContainText(first.title)

      // Esc: back to the previous page.
      await page.keyboard.press('Escape')
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}$`))
    })

    test('focus mode with nothing for today: "Nothing to focus on" — Pick tasks pins up to 3 (Figma 155:26173)', async ({ page }) => {
      const ws = await workspace(page)
      const me = await mySub(page, ws.slug)
      const project = await newProject(page, ws.slug, unique('Pick'))
      const later = await newTask(page, ws.slug, { title: unique('Next week'), project_id: project.id, assignee_sub: me, due_on: isoDay(9) })
      // Pins from an earlier run are gone with the session (reset); today may hold the account's older tasks.
      const day = await call<{ blocks: { overdue: { workspace: { slug: string }; completed: boolean }[]; today: { workspace: { slug: string }; completed: boolean }[] } }>(page, 'GET', '/api/v1/me/day')
      const busy = [...(day.json.blocks?.overdue ?? []), ...(day.json.blocks?.today ?? [])].some((x) => !x.completed && x.workspace.slug === ws.slug)
      test.skip(busy, 'the e2e account has tasks for today in this workspace')
      await page.goto(`/w/${ws.slug}/focus`)
      await expect(page.getByTestId('focus-empty')).toContainText(msgIn('timetrack', l, 'focus.emptyTitle'))
      await page.getByTestId('focus-pick').click()
      await page.getByTestId(`focus-pick-${later.id}`).click()
      await page.getByTestId('focus-pick-save').click()
      await expect(page.getByTestId('focus-current')).toContainText(later.title)
      await expect.poll(async () => (await call<{ data: { pinned?: string[] } | null }>(page, 'GET', '/api/v1/me/focus')).json.data?.pinned).toEqual([later.id])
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
          await page.getByTestId('pomodoro-open').click()
          await expect(page.getByTestId('pomodoro-settings')).toBeVisible()
          await check('pomodoro-settings')
          await page.keyboard.press('Escape')
          await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
          await panel(page).getByTestId('time-export').click()
          await expect(page.getByTestId('time-export-dialog')).toBeVisible()
          await check('time-export')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
