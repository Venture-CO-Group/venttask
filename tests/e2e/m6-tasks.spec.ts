import { expect, test, type Page } from '@playwright/test'
import { call, cleanUp, getTask, isoDay, LOCALES, msg, msgIn, mySub, newProject, newTask, track, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.2 part A (spec 23.2) — task types and the approval decision (Figma 138:18615, 138:18792), date
 * ranges (138:19620), duplicate and follow-up (139:19635), reminders (138:19620), in en, hu, de, ru and
 * es, on desktop (1440×900) and on a phone (390×844). Covers (139:19947) need a clean scanned image:
 * Pest covers them (TaskLevelTest). Screenshots: test-results/m6-tasks/.
 */
test.use({ actionTimeout: 10_000 })

const panel = (page: Page) => page.locator('.panel[role="dialog"]')
async function shot(page: Page, name: string, locale: Locale, mobile: boolean) {
  await page.waitForTimeout(400) // let the panel / popover / modal finish fading in
  await page.screenshot({ path: `test-results/m6-tasks/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })
}

/** "Mar 3–7" as people type it in each language (Figma 138:18615 dev note 2). */
const RANGE: Record<Locale, string> = { en: 'Offsite Mar 3-7', hu: 'Kiállítás márc 3–7', de: 'Messe 3.–7. März', ru: 'Выставка 3–7 марта', es: 'Feria 3–7 mar' }

async function moreMenu(page: Page, l: Locale, item: string) {
  await panel(page).getByRole('button', { name: msg(l, 'project.panel.more') }).click()
  await page.getByRole('menuitem', { name: item }).click()
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.2 task level (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('milestone diamond and approval badge in the list; the assignee decides; Convert to has an Undo', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const me = await mySub(page, ws.slug)
      const milestone = await newTask(page, ws.slug, { title: unique('Beta ships'), project_id: project.id, type: 'milestone' })
      const approval = await newTask(page, ws.slug, { title: unique('Sign off'), project_id: project.id, type: 'approval', assignee_sub: me })
      await page.goto(`/w/${ws.slug}/p/${project.id}`)

      const milestoneRow = page.locator('.row', { hasText: milestone.title })
      await expect(milestoneRow.locator('.lead--milestone .lead__diamond')).toBeVisible()
      const approvalRow = page.locator('.row', { hasText: approval.title })
      await expect(approvalRow.getByText(msg(l, 'tasklevel.approval.status.waitingForYou'))).toBeVisible()
      await shot(page, 'types-list', l, isMobile)

      // The approval's leading control opens the decision; it does not complete the task.
      await approvalRow.locator('.lead--approval').click()
      const bar = page.getByTestId('approval-bar')
      await expect(bar).toBeVisible()
      await expect(panel(page).getByRole('button', { name: msg(l, 'project.panel.markComplete') })).toHaveCount(0)
      await shot(page, 'approval-bar', l, isMobile)
      await bar.getByTestId('approval-changes').click()
      await bar.getByTestId('approval-comment').fill('Shorter, please.')
      await bar.getByTestId('approval-post').click()
      await expect(panel(page).getByTestId('approval-badge')).toHaveText(msg(l, 'tasklevel.approval.status.changes_requested'))
      await expect.poll(async () => (await getTask(page, ws.slug, approval.id)).approval_status, { intervals: [300, 700, 1000] }).toBe('changes_requested')
      expect((await getTask(page, ws.slug, approval.id)).completed).toBe(false)
      // M6.10 (Figma 153:25790): after the decision the result line — the reason and Undo (60 s) — instead of the bar.
      const outcome = panel(page).getByTestId('approval-outcome')
      await expect(outcome).toContainText(msgIn('approvals', l, 'mine.changes_requested.reason', { reason: 'Shorter, please.' }))
      await expect(page.getByTestId('approval-bar')).toHaveCount(0)
      await shot(page, 'approval-outcome', l, isMobile)
      await outcome.getByTestId('approval-undo').click()
      await expect.poll(async () => (await getTask(page, ws.slug, approval.id)).approval_status, { intervals: [300, 700, 1000] }).toBe('pending')

      await bar.getByTestId('approval-approve').click()
      await bar.getByTestId('approval-post').click()
      await expect.poll(async () => (await getTask(page, ws.slug, approval.id)).completed, { intervals: [300, 700, 1000] }).toBe(true)
      await expect(page.getByTestId('approval-bar')).toHaveCount(0)
      await expect(panel(page).getByTestId('approval-badge')).toHaveText(msg(l, 'tasklevel.approval.status.approved'))
      await expect(panel(page).getByTestId('approval-outcome')).toBeVisible()
      await page.keyboard.press('Escape')

      // Convert the milestone back to a task, then Undo.
      await milestoneRow.locator('.row__text').click()
      await moreMenu(page, l, msg(l, 'tasklevel.convert.to.task'))
      await expect.poll(async () => (await getTask(page, ws.slug, milestone.id)).type, { intervals: [300, 700, 1000] }).toBe('task')
      // M6.10: the decisions above offer their own Undo toasts too — the newest is the conversion's.
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).last().click()
      await expect.poll(async () => (await getTask(page, ws.slug, milestone.id)).type, { intervals: [300, 700, 1000] }).toBe('milestone')
    })

    test('a range in the list and the calendar, from the Start / Due switch and from quick add', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Range'), project_id: project.id, due_on: isoDay(5) })
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      await page.locator('.row__text', { hasText: task.title }).click()

      await panel(page).locator('dl.fields > dd').nth(1).locator('.value').click()
      await page.getByTestId('range-start').click()
      // A start before the due date among the days the picker shows (it opens on today's month).
      const shown = (await page.locator('.vt-datepicker__day').evaluateAll((els) => els.map((e) => e.getAttribute('data-iso') ?? ''))).filter((d) => d !== '' && d < isoDay(5))
      const start = shown.at(-1)!
      await page.locator(`.vt-datepicker__day[data-iso="${start}"]`).first().click()
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).start_on, { intervals: [300, 700, 1000] }).toBe(start)
      // M6.10 (Figma 153:25953): the due day is a filled end of the range in the picker.
      await expect(page.locator(`.vt-datepicker__day[data-iso="${isoDay(5)}"]`)).toHaveAttribute('data-range', 'end')
      await shot(page, 'range-picker', l, isMobile)
      await page.keyboard.press('Escape')
      await page.keyboard.press('Escape')
      await expect(page.locator('.row', { hasText: task.title }).locator('.due')).toContainText('→')
      await shot(page, 'range-list', l, isMobile)

      await page.goto(`/w/${ws.slug}/p/${project.id}/calendar`)
      // M6.10 (Figma 153:25888): one bar over the range's days.
      await expect(page.locator(`[data-cal-task="${task.id}"].is-range`).first()).toBeVisible()
      await shot(page, 'range-calendar', l, isMobile)

      // Quick add reads the range in the person's language.
      const { status, json } = await call<{ data: { id: string; start_on: string; due_on: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/quick-add`, { text: RANGE[l] })
      expect(status).toBe(201)
      track(ws.slug, json.data.id)
      expect(json.data.start_on.slice(5)).toBe('03-03')
      expect(json.data.due_on.slice(5)).toBe('03-07')
    })

    test('duplicate with options opens the copy and can be undone; a follow-up links back', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const original = await newTask(page, ws.slug, { title: unique('Pricing page'), project_id: project.id, due_on: isoDay(3) })
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      await page.locator('.row__text', { hasText: original.title }).click()

      await moreMenu(page, l, msg(l, 'tasklevel.duplicate.menu'))
      const dialog = page.getByTestId('duplicate-dialog')
      await expect(dialog).toBeVisible()
      await expect(page.getByTestId('duplicate-name')).toHaveValue(msg(l, 'tasklevel.duplicate.copyName', { title: original.title }))
      await shot(page, 'duplicate', l, isMobile)
      await page.getByTestId('duplicate-submit').click()
      const copyTitle = msg(l, 'tasklevel.duplicate.copyName', { title: original.title })
      await expect(panel(page).getByRole('textbox', { name: msg(l, 'project.panel.title') })).toHaveValue(copyTitle)
      await expect(page.locator('.row__text', { hasText: copyTitle })).toBeVisible()
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.locator('.row__text', { hasText: copyTitle })).toHaveCount(0)

      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${original.id}`)
      await moreMenu(page, l, msg(l, 'tasklevel.followUp.menu'))
      await expect(page.getByTestId('follow-up-dialog')).toBeVisible()
      await shot(page, 'follow-up', l, isMobile)
      const followTitle = unique('Follow up')
      await page.getByTestId('follow-up-name').fill(followTitle)
      await page.getByTestId('follow-up-complete').click()
      await page.getByTestId('follow-up-submit').click()
      await expect(page.getByTestId('follow-up-dialog')).toHaveCount(0)
      await expect.poll(async () => (await getTask(page, ws.slug, original.id)).completed, { intervals: [300, 700, 1000] }).toBe(true)
      // On a phone the panel covers the list: close it first.
      await panel(page).getByRole('button', { name: msg(l, 'project.panel.close') }).click()
      await page.locator('.row__text', { hasText: followTitle }).click()
      await expect(panel(page).getByTestId('follow-up-of')).toContainText(original.title)
    })

    test('a personal reminder: set from the bell, shown under the due date, removed with an Undo', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Call the printer'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      await panel(page).getByTestId('reminder-button').click()
      await expect(page.getByTestId('reminder-menu')).toBeVisible()
      await shot(page, 'reminder-menu', l, isMobile)
      await page.getByTestId('reminder-tomorrow').click()
      const chip = panel(page).getByTestId('reminder-chip')
      await expect(chip).toContainText(msg(l, 'tasklevel.reminder.tomorrowAt', { time: '' }).trim())
      await expect.poll(async () => ((await getTask(page, ws.slug, task.id)).reminders as unknown[]).length, { intervals: [300, 700, 1000] }).toBe(1)

      await chip.getByRole('button').click()
      await expect(chip).toHaveCount(0)
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect.poll(async () => ((await getTask(page, ws.slug, task.id)).reminders as unknown[]).length, { intervals: [300, 700, 1000] }).toBe(1)
    })
  })
}
