import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, getTask, isoDay, LOCALES, msg, mySub, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.3 part B (spec 23.3) — N8 Workload (Figma 141:21436) and N9 Dashboard (141:21924), project
 * tab and workspace level, in en, hu, de, ru and es, on a desktop (1440×900: dragging a task from
 * the side list onto another week) and a phone (390×844: the task menu), the WCAG audit on both
 * screens in both themes. Screenshots: test-results/m6-workload/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-workload/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png` })
}

const cellOf = (page: Page, sub: string, week: number) => page.locator(`tr[data-sub="${sub}"] [data-cell$=":${week}"]`)

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.3 part B (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('workload: counts per week, the tooltip, the side list; move a week later and back (If-Match, Undo); a refusal jumps back', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const me = await mySub(page, ws.slug)
      const project = await newProject(page, ws.slug, unique('Workload'))
      const task = await newTask(page, ws.slug, { title: unique('Translate landing'), project_id: project.id, assignee_sub: me, due_on: isoDay(0) })
      await newTask(page, ws.slug, { title: unique('Blog template'), project_id: project.id, assignee_sub: me, due_on: isoDay(7) })

      await page.goto(`/w/${ws.slug}/p/${project.id}/workload`)
      await expect(page.getByTestId('tab-workload')).toHaveAttribute('aria-current', 'page')
      const now = cellOf(page, me, 0)
      // No estimates yet (T5 arrives with M6.4): the task count is the mode.
      await expect(page.getByTestId('workload-count')).toHaveAttribute('aria-pressed', 'true')
      await expect(now).toContainText(msg(l, 'workload.cell.count', { count: 1 }))
      await expect(cellOf(page, me, 1)).toContainText(msg(l, 'workload.cell.count', { count: 1 }))
      // M6.10 (Figma 154:26060): hours without any estimate → "No estimates yet", back to the task count.
      await page.getByTestId('workload-hours').click()
      await expect(page.getByTestId('workload-no-estimates')).toContainText(msg(l, 'workload.noEstimates.title'))
      await page.getByTestId('workload-no-estimates').getByRole('button', { name: msg(l, 'workload.noEstimates.action') }).click()

      // Focus → the tooltip with the task; Enter → the side list.
      await now.focus()
      await expect(page.getByRole('tooltip')).toContainText(task.title)
      await now.press('Enter')
      const side = page.getByTestId('workload-side')
      await expect(side).toContainText(task.title)
      await shot(page, 'workload', l, isMobile)

      if (isMobile) {
        await side.getByRole('button', { name: msg(l, 'workload.side.move', { title: task.title }) }).click()
        await page.getByRole('menuitem', { name: msg(l, 'workload.side.later'), exact: true }).click()
      } else {
        const row = side.locator('li', { hasText: task.title })
        await row.dragTo(cellOf(page, me, 1))
      }
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).due_on).toBe(isoDay(7))
      await expect(cellOf(page, me, 1)).toContainText(msg(l, 'workload.cell.count', { count: 2 }))

      // Undo: back to this week.
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).due_on).toBe(isoDay(0))
      await expect(now).toContainText(msg(l, 'workload.cell.count', { count: 1 }))

      // A refused move jumps back with an error toast (rule 6).
      await now.click()
      await refuseNext(page, 'PATCH', /\/api\/v1\/w\/[^/]+\/tasks\/[0-9A-Z]{26}$/)
      await side.getByRole('button', { name: msg(l, 'workload.side.move', { title: task.title }) }).click()
      await page.getByRole('menuitem', { name: msg(l, 'workload.side.later'), exact: true }).click()
      await expect(errorToast(page)).toBeVisible()
      await expect(now).toContainText(msg(l, 'workload.cell.count', { count: 1 }))
      expect((await getTask(page, ws.slug, task.id)).due_on).toBe(isoDay(0))
    })

    test('workload: my capacity in hours per week, kept by the server', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const me = await mySub(page, ws.slug)
      const project = await newProject(page, ws.slug, unique('Capacity'))
      await newTask(page, ws.slug, { title: unique('Hero photos'), project_id: project.id, assignee_sub: me, due_on: isoDay(0) })
      try {
        await page.goto(`/w/${ws.slug}/workload`)
        await expect(page.getByRole('heading', { level: 2, name: msg(l, 'nav.workload') })).toBeVisible()
        await page.locator(`tr[data-sub="${me}"] .wl__name--edit`).click()
        await page.getByRole('spinbutton', { name: msg(l, 'workload.capacity.label') }).fill('30')
        await page.getByRole('button', { name: msg(l, 'project.save'), exact: true }).click()
        await expect(page.locator('.vt-toast').first()).toContainText('30')
        await expect.poll(async () => (await call<{ data: { people: { sub: string; hours_per_week: number }[] } }>(page, 'GET', `/api/v1/w/${ws.slug}/workload`)).json.data.people.find((p) => p.sub === me)?.hours_per_week).toBe(30)
        // The project filter narrows the workspace's Workload.
        await page.getByRole('combobox', { name: msg(l, 'workload.projectFilter') }).selectOption(project.id)
        await expect(page.locator(`tr[data-sub="${me}"] [data-cell$=":0"]`)).toContainText(msg(l, 'workload.cell.count', { count: 1 }))
        await shot(page, 'workload-workspace', l, isMobile)
      } finally {
        await call(page, 'PUT', `/api/v1/w/${ws.slug}/capacity/${me}`, { hours_per_week: 40 })
      }
    })

    test('workload: a weekly task limit flags the week in task count (M6.13, H54 (3))', async ({ page }) => {
      const ws = await workspace(page)
      const me = await mySub(page, ws.slug)
      const project = await newProject(page, ws.slug, unique('Limit'))
      await newTask(page, ws.slug, { title: unique('Banner'), project_id: project.id, assignee_sub: me, due_on: isoDay(0) })
      await newTask(page, ws.slug, { title: unique('Footer'), project_id: project.id, assignee_sub: me, due_on: isoDay(0) })
      try {
        await page.goto(`/w/${ws.slug}/p/${project.id}/workload`)
        const cell = cellOf(page, me, 0)
        await expect(cell).toHaveAttribute('data-level', 'ok')
        await page.locator(`tr[data-sub="${me}"] .wl__name--edit`).click()
        await page.getByRole('spinbutton', { name: msg(l, 'workload.capacity.limitLabel') }).fill('1')
        await page.getByRole('button', { name: msg(l, 'project.save'), exact: true }).click()
        await expect(cell).toHaveAttribute('data-level', 'over')
        await expect(cell).toContainText(msg(l, 'workload.cell.countOf', { count: 2, limit: 1 }))
        await expect.poll(async () => (await call<{ data: { people: { sub: string; task_limit: number | null }[] } }>(page, 'GET', `/api/v1/w/${ws.slug}/workload`)).json.data.people.find((p) => p.sub === me)?.task_limit).toBe(1)
      } finally {
        await call(page, 'PUT', `/api/v1/w/${ws.slug}/capacity/${me}`, { hours_per_week: 40, task_limit: null })
      }
    })

    test('dashboard: KPIs, burn-up with its table, milestones; the workspace with a project filter', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const me = await mySub(page, ws.slug)
      const project = await newProject(page, ws.slug, unique('Dashboard'))
      const done = await newTask(page, ws.slug, { title: unique('Kick-off'), project_id: project.id, assignee_sub: me })
      await call(page, 'PATCH', `/api/v1/w/${ws.slug}/tasks/${done.id}`, { completed: true }, { 'If-Match': `"${done.version}"` })
      await newTask(page, ws.slug, { title: unique('Late copy'), project_id: project.id, assignee_sub: me, due_on: isoDay(-2), priority: 'high' })
      await newTask(page, ws.slug, { title: unique('Photos'), project_id: project.id, due_on: isoDay(1) })
      const milestone = await newTask(page, ws.slug, { title: unique('Content freeze'), type: 'milestone', project_id: project.id, due_on: isoDay(3) })

      await page.goto(`/w/${ws.slug}/p/${project.id}/dashboard`)
      await expect(page.getByTestId('tab-dashboard')).toHaveAttribute('aria-current', 'page')
      await expect(page.getByTestId('kpi-open')).toContainText('3')
      await expect(page.getByTestId('kpi-overdue')).toContainText(msg(l, 'dashboard.kpi.overdueHigh', { count: 1 }))
      // M6.4: the time card reads the time entries — none logged, no estimate.
      await expect(page.getByTestId('kpi-time')).toContainText(msg(l, 'dashboard.kpi.noEstimate'))
      await expect(page.getByTestId('dashboard')).toContainText(milestone.title)
      await expect(page.getByTestId('dashboard')).toContainText(msg(l, 'dashboard.milestone.at_risk'))
      await expect(page.getByTestId('dashboard')).toContainText(msg(l, 'dashboard.unassigned'))
      await shot(page, 'dashboard', l, isMobile)

      await page.getByTestId('burnup-table').click()
      await expect(page.getByTestId('dashboard').locator('table tbody tr')).toHaveCount(30)
      await expect(page.getByTestId('burnup-table')).toHaveText(msg(l, 'dashboard.viewAsChart'))

      // The workspace: every project I see; the filter narrows it to this one.
      await page.goto(`/w/${ws.slug}/dashboard`)
      await expect(page.getByTestId('dashboard')).toContainText(msg(l, 'dashboard.byProject'))
      await page.getByRole('combobox', { name: msg(l, 'workload.projectFilter') }).selectOption(project.id)
      await expect(page.getByTestId('kpi-open')).toContainText('3')
      await expect(page.getByTestId('dashboard')).toContainText(msg(l, 'dashboard.bySection'))
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`the Workload and the Dashboard pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(90_000)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const ws = await workspace(page)
          const me = await mySub(page, ws.slug)
          const project = await newProject(page, ws.slug, unique('Audit'))
          await newTask(page, ws.slug, { title: unique('Audit task'), project_id: project.id, assignee_sub: me, due_on: isoDay(0), priority: 'high' })
          await newTask(page, ws.slug, { title: unique('Audit milestone'), type: 'milestone', project_id: project.id, due_on: isoDay(2) })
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
          await page.goto(`/w/${ws.slug}/p/${project.id}/workload`)
          await expect(cellOf(page, me, 0)).toBeVisible()
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await cellOf(page, me, 0).click()
          await expect(page.getByTestId('workload-side')).toBeVisible()
          await check('workload')
          await page.goto(`/w/${ws.slug}/p/${project.id}/dashboard`)
          await expect(page.getByTestId('kpi-open')).toBeVisible()
          await check('dashboard')
          await page.goto(`/w/${ws.slug}/dashboard`)
          await expect(page.getByTestId('kpi-open')).toBeVisible()
          await check('dashboard-workspace')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
