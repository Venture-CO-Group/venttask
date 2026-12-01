import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, getTask, LOCALES, msg, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.3 part A (spec 23.3) — swimlanes on the board (Figma 140:20912), the card appearance popover
 * (139:19947) and the project status with its updates (140:21393), in en, hu, de, ru and es, on a
 * desktop (1440×900: dragging across lanes) and a phone (390×844: the card menu's "Move to lane"),
 * the WCAG audit on the new screens in both themes. Screenshots: test-results/m6-views/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-views/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png` })
}

async function boardProject(page: Page) {
  const ws = await workspace(page)
  const project = await newProject(page, ws.slug, unique('Lanes'))
  const section = async (name: string) => (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/sections`, { name })).json.data.id
  const todo = await section('To do')
  const doing = await section('Doing')
  return { ws, project, todo, doing }
}

const lane = (page: Page, key: string) => page.locator(`.lane[data-lane="${key}"]`)

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.3 part A (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('swimlanes by priority: move across lanes (If-Match), Undo, collapse — kept per person', async ({ page, isMobile }) => {
      const { ws, project, todo, doing } = await boardProject(page)
      const hot = await newTask(page, ws.slug, { title: unique('Hero copy'), project_id: project.id, section_id: todo, priority: 'high' })
      await newTask(page, ws.slug, { title: unique('Logo variants'), project_id: project.id, section_id: todo })
      await page.goto(`/w/${ws.slug}/p/${project.id}/board`)

      await page.getByTestId('swimlanes').click()
      await page.getByRole('menuitem', { name: msg(l, 'lanes.by.priority'), exact: true }).click()
      await expect(page.getByTestId('swimlanes')).toContainText(msg(l, 'lanes.button', { by: msg(l, 'lanes.by.priority') }))
      await expect(lane(page, 'high')).toContainText(hot.title)
      await expect(lane(page, 'none').locator('.lane__name')).toHaveText(msg(l, 'project.priority.none'))
      await shot(page, 'swimlanes', l, isMobile)

      const card = page.locator(`[data-card-id="${hot.id}"]`)
      if (isMobile) {
        // Phone (dev note 2): the card menu's "Move to lane" — the keyboard's and the touch way across lanes.
        await card.getByTestId('task-more').click()
        await page.getByRole('menuitem', { name: msg(l, 'taskMenu.moveToLane'), exact: true }).click()
        await page.getByRole('menuitemradio', { name: msg(l, 'project.priority.low'), exact: true }).click()
      } else {
        const target = page.locator(`[data-lane-id="low"][data-column-id="${doing}"]`)
        const from = (await card.boundingBox())!
        const to = (await target.boundingBox())!
        await page.mouse.move(from.x + 40, from.y + 12)
        await page.mouse.down()
        await page.mouse.move(from.x + 60, from.y + 30, { steps: 4 })
        await page.mouse.move(to.x + to.width / 2, to.y + to.height / 2, { steps: 12 })
        await expect(target).toHaveClass(/is-target/)
        await page.mouse.up()
      }
      await expect(lane(page, 'low')).toContainText(hot.title)
      await expect.poll(async () => (await getTask(page, ws.slug, hot.id)).priority).toBe('low')
      if (!isMobile) await expect.poll(async () => ((await getTask(page, ws.slug, hot.id)).projects as { section_id: string }[])[0]!.section_id).toBe(doing)

      // Undo (dev note 2): back to its lane.
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect.poll(async () => (await getTask(page, ws.slug, hot.id)).priority).toBe('high')
      await expect(lane(page, 'high')).toContainText(hot.title)

      // A refused write jumps back with an error toast (rule 6).
      await refuseNext(page, 'PATCH', /\/api\/v1\/w\/[^/]+\/tasks\/[0-9A-Z]{26}$/)
      await card.getByTestId('task-more').click()
      await page.getByRole('menuitem', { name: msg(l, 'taskMenu.moveToLane'), exact: true }).click()
      await page.getByRole('menuitemradio', { name: msg(l, 'project.priority.urgent'), exact: true }).click()
      await expect(errorToast(page)).toBeVisible()
      await expect(lane(page, 'high')).toContainText(hot.title)

      // Collapse a lane: one line with its count; kept after a reload.
      await lane(page, 'none').locator('.lane__head').click()
      await expect(lane(page, 'none')).toHaveClass(/is-collapsed/)
      await page.waitForTimeout(800) // the view preference is saved after a short pause
      await page.reload()
      await expect(lane(page, 'none')).toHaveClass(/is-collapsed/)
      await expect(lane(page, 'none').locator('.lane__head')).toHaveAttribute('aria-expanded', 'false')
      await shot(page, 'swimlanes-collapsed', l, isMobile)
    })

    test('card appearance: my switches over the project default, back to it, set it for everyone', async ({ page, isMobile }) => {
      const { ws, project, todo } = await boardProject(page)
      const task = await newTask(page, ws.slug, { title: unique('Pricing page'), project_id: project.id, section_id: todo, priority: 'urgent' })
      await page.goto(`/w/${ws.slug}/p/${project.id}/board`)
      const card = page.locator(`[data-card-id="${task.id}"]`)
      const priority = card.locator('.card__meta').getByRole('button', { name: new RegExp(task.title) })
      await expect(card).toBeVisible()
      const before = await priority.count()
      expect(before).toBeGreaterThan(0)

      await page.getByTestId('card-appearance').click()
      const popover = page.locator('.ca')
      await expect(popover).toContainText(msg(l, 'card.fromDefault'))
      await shot(page, 'card-appearance', l, isMobile)
      await popover.locator('[data-switch="priority"]').getByRole('switch').click()
      await expect(popover).toContainText(msg(l, 'card.overridden'))
      await expect(priority).toHaveCount(before - 1)
      await page.waitForTimeout(800)
      await page.reload()
      await expect(card.locator('.card__meta').getByRole('button', { name: new RegExp(task.title) })).toHaveCount(before - 1)

      // The project admin (the e2e account made the project) makes it everyone's default.
      await page.getByTestId('card-appearance').click()
      await page.getByTestId('card-set-default').click()
      await expect.poll(async () => (await call<{ data: { card_defaults: { priority?: boolean } | null } }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}`)).json.data.card_defaults?.priority).toBe(false)
      await expect(page.locator('.ca')).toContainText(msg(l, 'card.fromDefault'))
    })

    test('project status: post with the template, the pill and the dots, history, delete with Undo', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Relaunch'))
      await page.goto(`/w/${ws.slug}/p/${project.id}`)

      await page.getByTestId('status-pill').click()
      const dialog = page.getByTestId('status-dialog')
      await expect(dialog).toBeVisible()
      await expect(dialog).toContainText(msg(l, 'status.dialog.empty'))
      await dialog.getByRole('radio', { name: msg(l, 'status.value.at_risk') }).click()
      await dialog.getByTestId('status-template').click()
      await expect(dialog.locator('.rte__area')).toContainText(msg(l, 'status.template.risks'))
      await dialog.locator('.rte__area').click()
      await page.keyboard.press('ControlOrMeta+End')
      await page.keyboard.type('Hero photos are late.')
      await shot(page, 'status-dialog', l, isMobile)

      // A refused post takes everything back (rule 6).
      await refuseNext(page, 'POST', /\/status-updates$/)
      await dialog.getByTestId('status-post').click()
      await expect(errorToast(page)).toBeVisible()
      await expect(page.getByTestId('status-pill')).toContainText(msg(l, 'status.set'))

      await dialog.getByTestId('status-post').click()
      await expect(dialog).toBeHidden()
      await expect(page.getByTestId('status-pill')).toContainText(msg(l, 'status.value.at_risk'))
      if (!isMobile) await expect(page.locator(`.sb a[href="/w/${ws.slug}/p/${project.id}"] [data-status="at_risk"]`).first()).toBeVisible()
      await page.goto(`/w/${ws.slug}/projects`)
      await expect(page.locator(`main a[href="/w/${ws.slug}/p/${project.id}"] [data-status="at_risk"]`).first()).toBeVisible()

      // The history (newest first); the author deletes with Undo.
      await page.goto(`/w/${ws.slug}/p/${project.id}?status=1`)
      await expect(dialog.locator('.sd__item')).toHaveCount(1)
      await expect(dialog.locator('.sd__item').first()).toContainText('Hero photos are late.')
      await shot(page, 'status-history', l, isMobile)
      // Figma 154:25838: Edit / Delete sit in the item's ··· menu.
      await dialog.getByTestId('status-item-menu').first().click()
      await page.getByRole('menuitem', { name: msg(l, 'status.dialog.delete') }).click()
      await expect(dialog).toContainText(msg(l, 'status.dialog.empty'))
      await expect(page.getByTestId('status-pill')).toContainText(msg(l, 'status.set'))
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.getByTestId('status-pill')).toContainText(msg(l, 'status.value.at_risk'))
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`the new screens pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(90_000)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const { ws, project, todo } = await boardProject(page)
          await newTask(page, ws.slug, { title: unique('Audit card'), project_id: project.id, section_id: todo, priority: 'high' })
          await call(page, 'PUT', `/api/v1/w/${ws.slug}/projects/${project.id}/view-preferences`, { lanes: { by: 'priority', collapsed: ['urgent'] } })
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
          await page.goto(`/w/${ws.slug}/p/${project.id}/board`)
          await page.waitForLoadState('networkidle')
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('swimlanes')
          await page.getByTestId('card-appearance').click()
          await check('card-appearance')
          await page.keyboard.press('Escape')
          await page.goto(`/w/${ws.slug}/p/${project.id}?status=1`)
          await expect(page.getByTestId('status-dialog')).toBeVisible()
          await check('status-dialog')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
