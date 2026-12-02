import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, LOCALES, msg, mySub, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.3 (Figma 167:26610 + Dev notes 1–5) — saved views in en, hu, de, ru and es, on a desktop
 * (1440×900) and a phone (390×844): save the current view as a shared one, reopen it from its
 * ?view= link (the same filtered list), the Modified badge with Update (If-Match) and Reset, a 409
 * answered with a danger toast and Reload, rename and delete with Undo in Manage views, and a view
 * that cannot be opened (warning banner, default view). The server's rules are Pest's.
 * Screenshots: test-results/m7-saved-views/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean) {
  await page.waitForTimeout(300)
  await page.screenshot({ path: `test-results/m7-saved-views/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })
}

const pill = (page: Page) => page.getByTestId('saved-views-pill')
const menu = (page: Page) => page.getByTestId('saved-views-menu')
const chip = (page: Page, l: Locale, key: string) => page.locator('.tools .vt-chip', { hasText: msg(l, key) })
const rows = (page: Page) => page.locator('[data-task-id]')

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.3 saved views (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('save, reopen by link, modify, update, reset, conflict, rename, delete with Undo', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const me = await mySub(page, ws.slug)
      const project = await newProject(page, ws.slug, unique('Views'))
      const mine = await newTask(page, ws.slug, { title: unique('Mine'), project_id: project.id, assignee_sub: me })
      await newTask(page, ws.slug, { title: unique('Theirs'), project_id: project.id })

      // 1. Empty menu → "Save current view" with "Only mine" on.
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      await expect(rows(page)).toHaveCount(2)
      await chip(page, l, 'project.chips.mine').click()
      await expect(rows(page)).toHaveCount(1)
      await expect(pill(page)).toHaveText(msg(l, 'savedViews.pill.default'))
      await pill(page).click()
      await expect(page.getByTestId('saved-views-empty')).toContainText(msg(l, 'savedViews.empty.title'))
      await shot(page, 'empty', l, isMobile)
      await page.getByTestId('saved-views-save-current').click()

      // 2. The dialog: name required (inline error), counter, who can see it, what it saves.
      const dialog = page.getByTestId('save-view-dialog')
      await expect(dialog).toBeVisible()
      await page.getByTestId('save-view-name').fill('')
      await page.getByTestId('save-view-name').blur()
      await expect(page.getByTestId('save-view-error')).toHaveText(msg(l, 'savedViews.save.nameError'))
      const name = `Sprint ${Date.now().toString(36)}`
      await page.getByTestId('save-view-name').fill(name)
      await expect(dialog).toContainText(msg(l, 'savedViews.save.counter', { count: [...name].length, max: 60 }))
      await expect(page.getByTestId('save-view-summary')).toContainText(msg(l, 'savedViews.summary.filters', { count: 1 }))
      await page.getByTestId('save-view-shared').click()
      await shot(page, 'save-dialog', l, isMobile)
      const created = page.waitForResponse((r) => r.url().endsWith(`/projects/${project.id}/saved-views`) && r.request().method() === 'POST')
      await page.getByTestId('save-view-submit').click()
      const view = ((await (await created).json()) as { data: { id: string; shared: boolean } }).data
      expect(view.shared).toBe(true)
      await expect(pill(page)).toHaveText(name)
      await expect(page).toHaveURL(new RegExp(`\\?view=${view.id}`))

      // 3. Reopened from its link: the same filtered list (acceptance 1), on a fresh page.
      await page.goto(`/w/${ws.slug}/p/${project.id}?view=${view.id}`)
      await expect(pill(page)).toHaveText(name)
      await expect(rows(page)).toHaveCount(1)
      await expect(page.locator(`[data-task-id="${mine.id}"]`)).toBeVisible()

      // 4. Modified → Update view (If-Match) → clean again; Modified → Reset.
      await chip(page, l, 'project.chips.overdue').click()
      await expect(page.getByTestId('saved-view-modified')).toHaveText(msg(l, 'savedViews.modified'))
      await shot(page, 'modified', l, isMobile)
      const patched = page.waitForRequest((r) => r.url().endsWith(`/saved-views/${view.id}`) && r.method() === 'PATCH')
      await page.getByTestId('saved-view-update').click()
      expect((await patched).headers()['if-match']).toBe('"1"')
      await expect(page.getByTestId('saved-view-modified')).toHaveCount(0)
      await chip(page, l, 'project.chips.week').click()
      await expect(page.getByTestId('saved-view-modified')).toBeVisible()
      await page.getByTestId('saved-view-reset').click()
      await expect(page.getByTestId('saved-view-modified')).toHaveCount(0)
      expect((await call<{ data: { config: { filter: Record<string, boolean> } } }>(page, 'GET', `/api/v1/w/${ws.slug}/saved-views/${view.id}`)).json.data.config.filter).toEqual({ mine: true, overdue: true })

      // 5. Someone else changed it: 409 → danger toast with Reload, the change is not lost silently.
      await chip(page, l, 'project.chips.week').click()
      await page.route(new RegExp(`/saved-views/${view.id}$`), async (route) => {
        if (route.request().method() !== 'PATCH') return route.fallback()
        await route.fulfill({ status: 409, json: { message: 'conflict', code: 'version_conflict', errors: {}, current: {} } })
      }, { times: 1 })
      await page.getByTestId('saved-view-update').click()
      const toast = page.locator('.vt-toast--error')
      await expect(toast).toContainText(msg(l, 'savedViews.toast.conflict'))
      await expect(toast.getByRole('button', { name: msg(l, 'actions.reload') })).toBeVisible()
      await expect(page.getByTestId('saved-view-modified')).toBeVisible()
      await toast.getByRole('button', { name: msg(l, 'actions.reload') }).click()
      await expect(page.getByTestId('saved-view-modified')).toHaveCount(0)

      // 6. The menu: the view checked under SHARED; WCAG audit with the menu open.
      await pill(page).click()
      await expect(menu(page).locator('[aria-current="true"]')).toHaveText(name)
      await shot(page, 'menu', l, isMobile)
      const found = (await audit(page)).filter((v) => !(v.rule === 'color-contrast' && /\.vt-|shell__badge|tabbar__badge/.test(v.target)))
      expect(found.map((v) => `[${v.rule}] ${v.target} — ${v.detail}`)).toEqual([])

      // 7. Manage views: rename on Enter, delete → Undo brings it back.
      await page.getByTestId('saved-views-manage').click()
      await expect(page.getByTestId('manage-views-dialog')).toBeVisible()
      await page.getByTestId('manage-view-rename').first().click()
      const renamed = `${name} v2`
      await page.getByTestId('manage-view-input').fill(renamed)
      await page.getByTestId('manage-view-input').press('Enter')
      await expect(page.getByTestId('manage-view-row').first()).toContainText(renamed)
      await shot(page, 'manage', l, isMobile)
      await page.getByTestId('manage-view-delete').first().click()
      await expect(page.getByTestId('manage-view-row')).toHaveCount(0)
      const undo = page.locator('.vt-toast', { hasText: msg(l, 'savedViews.toast.deleted') })
      await expect(undo).toContainText(msg(l, 'savedViews.toast.deletedText', { name: renamed }))
      await undo.getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.getByTestId('manage-view-row')).toHaveCount(1)
      await expect(pill(page)).toHaveText(renamed)
    })

    test('a view that cannot be opened: warning banner and the default view', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Views'))
      await newTask(page, ws.slug, { title: unique('Any'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/p/${project.id}?view=01J0000000000000000000000A`)
      const banner = page.getByTestId('saved-view-unavailable')
      await expect(banner).toContainText(msg(l, 'savedViews.unavailable.title'))
      await expect(pill(page)).toHaveText(msg(l, 'savedViews.pill.default'))
      await expect(rows(page)).toHaveCount(1)
      await expect(page).not.toHaveURL(/view=/)
      await shot(page, 'unavailable', l, isMobile)
    })
  })
}
