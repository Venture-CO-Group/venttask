import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { cleanUp, getTask, LOCALES, msg, msgIn, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.4 (Figma 167:26614 + Dev notes 1–5) — the Table view in en, hu, de, ru and es, on a desktop
 * (1440×900) and a phone (390×844): the columns with a pinned Title, inline title edit from the
 * keyboard (If-Match), a refused write that jumps back with a Retry toast, a 409 that keeps the newer
 * value with an info toast, the header menu's sort and then-by, the column picker (saved per person),
 * Shift+Space selection with the BulkBar, the phone's sideways scroll with the Title pinned, a WCAG
 * audit. The server's rules are Pest's (TableViewTest). Screenshots: test-results/m7-table/.
 */
test.use({ actionTimeout: 10_000 })

const tx = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('table', l, key, values)
async function shot(page: Page, name: string, locale: Locale, mobile: boolean) {
  await page.waitForTimeout(300)
  await page.screenshot({ path: `test-results/m7-table/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })
}
const row = (page: Page, id: string) => page.locator(`.tr[data-task-id="${id}"]`)
const cell = (page: Page, id: string, column: string) => row(page, id).locator(`[data-column="${column}"]`)

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.4 table view (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('columns, inline edit, failed save, 409, sort, column picker, selection, phone scroll', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Table'))
      const a = await newTask(page, ws.slug, { title: unique('Alpha'), project_id: project.id, due_on: '2026-12-20', priority: 'low' })
      const b = await newTask(page, ws.slug, { title: unique('Bravo'), project_id: project.id, due_on: '2026-12-10', priority: 'urgent' })

      // 1. The tab and the grid: Title pinned first, then the default columns; headers never truncated.
      await page.goto(`/w/${ws.slug}/p/${project.id}/table`)
      await expect(page.getByTestId('tab-table')).toHaveAttribute('aria-current', 'page')
      const grid = page.getByTestId('task-table')
      await expect(grid).toBeVisible()
      await expect(row(page, a.id)).toBeVisible()
      await expect(page.getByTestId('col-title')).toHaveText(tx(l, 'column.title'))
      await expect(page.getByTestId('col-due')).toContainText(tx(l, 'column.due'))
      for (const name of await page.locator('.th__name').all()) {
        expect(await name.evaluate((el) => el.scrollWidth <= el.clientWidth + 1)).toBe(true)
      }
      await shot(page, 'grid', l, isMobile)

      // 2. Keyboard: Enter edits the title in place, Enter saves (PATCH with If-Match).
      const title = cell(page, a.id, 'title')
      await title.focus()
      await page.keyboard.press('Enter')
      const input = page.getByTestId('cell-input')
      await expect(input).toBeFocused()
      const renamed = unique('Renamed')
      await input.fill(renamed)
      const patched = page.waitForRequest((r) => r.url().endsWith(`/tasks/${a.id}`) && r.method() === 'PATCH')
      await page.keyboard.press('Enter')
      expect((await patched).headers()['if-match']).toBe(`"${a.version}"`)
      await expect(title).toContainText(renamed)
      await expect(title).toBeFocused()

      // 3. A refused write jumps back with a danger toast and Retry (dev note 2).
      await refuseNext(page, 'PATCH', new RegExp(`/tasks/${b.id}$`))
      await cell(page, b.id, 'priority').getByRole('button').click()
      await page.getByRole('menuitem', { name: msg(l, 'project.priority.medium') }).click()
      const failed = page.locator('.vt-toast--error', { hasText: tx(l, 'toast.failed', { column: tx(l, 'column.priority') }) })
      await expect(failed).toBeVisible()
      await expect(failed.getByRole('button', { name: tx(l, 'toast.retry') })).toBeVisible()
      await expect(cell(page, b.id, 'priority')).toContainText(msg(l, 'project.priority.urgent'))
      await shot(page, 'failed', l, isMobile)
      await failed.getByRole('button', { name: tx(l, 'toast.retry') }).click()
      await expect(cell(page, b.id, 'priority')).toContainText(msg(l, 'project.priority.medium'))
      await expect.poll(async () => (await getTask(page, ws.slug, b.id)).priority).toBe('medium')

      // 4. Someone else changed it: 409 keeps the newer value and an info toast says so.
      const now = await getTask(page, ws.slug, b.id)
      const current = { ...now, priority: 'high', version: Number(now.version) + 1 }
      await page.route(new RegExp(`/tasks/${b.id}$`), async (route) => {
        if (route.request().method() !== 'PATCH') return route.fallback()
        await route.fulfill({ status: 409, json: { message: 'conflict', code: 'version_conflict', errors: {}, current } })
      }, { times: 1 })
      await cell(page, b.id, 'priority').getByRole('button').click()
      await page.getByRole('menuitem', { name: msg(l, 'project.priority.low') }).click()
      await expect(page.locator('.vt-toast--info').last()).toBeVisible()
      await expect(cell(page, b.id, 'priority')).toContainText(msg(l, 'project.priority.high'))
      await shot(page, 'conflict', l, isMobile)

      // 5. The header menu: sort by due date descending, then by priority (then-by level 2).
      await page.getByTestId('col-due').click()
      await page.getByTestId('col-sort-desc').click()
      await expect(page.locator('.tr').first()).toHaveAttribute('data-task-id', a.id)
      await page.getByTestId('col-priority').click()
      await page.getByTestId('col-sort-then').click()
      await expect(page.getByTestId('col-priority').locator('.th__level')).toHaveText('2')
      await expect(page.getByTestId('table-sort')).toContainText(tx(l, 'column.due'))

      // 6. The column picker: show Start date; the layout is saved for this person (reload keeps it).
      await page.getByTestId('table-columns').click()
      await expect(page.getByTestId('column-picker')).toBeVisible()
      await shot(page, 'picker', l, isMobile)
      const saved = page.waitForResponse((r) => r.url().endsWith(`/projects/${project.id}/view-preferences`) && r.request().method() === 'PUT' && ((r.request().postDataJSON() as { columns?: string[] }).columns ?? []).includes('start'))
      await page.getByTestId('column-toggle-start').check()
      expect((await saved).status()).toBe(200)
      await expect(page.getByTestId('col-start')).toBeVisible()
      await page.keyboard.press('Escape')
      await page.reload()
      await expect(page.getByTestId('col-start')).toBeVisible()
      await expect(page.getByTestId('col-priority').locator('.th__level')).toHaveText('2')

      // 7. Shift+Space selects the row; the existing BulkBar shows.
      // (The page may still re-read the rows after the reload — a quiet refresh after realtime connects.)
      await page.waitForLoadState('networkidle')
      await expect(async () => {
        await cell(page, a.id, 'due').focus()
        await expect(cell(page, a.id, 'due')).toBeFocused()
        await page.keyboard.press('Shift+Space')
        await expect(page.getByRole('toolbar', { name: msg(l, 'project.bulk.label') })).toBeVisible({ timeout: 1000 })
      }).toPass({ timeout: 10_000 })
      await shot(page, 'selected', l, isMobile)
      await page.keyboard.press('Escape')

      // 8. Phone: the grid scrolls sideways, the Title column stays pinned.
      if (isMobile) {
        await expect(page.getByText(tx(l, 'phoneHint'))).toBeVisible()
        const before = await title.boundingBox()
        await grid.locator('.tt__scroll').evaluate((el) => (el.scrollLeft = 400))
        await page.waitForTimeout(200)
        expect(await grid.locator('.tt__scroll').evaluate((el) => el.scrollLeft)).toBeGreaterThan(0)
        const after = await title.boundingBox()
        expect(Math.round(after!.x)).toBe(Math.round(before!.x))
        await shot(page, 'phone-scrolled', l, isMobile)
      }

      // 9. WCAG audit of the table (the design library's own parts are audited there).
      const found = (await audit(page)).filter((v) => !(v.rule === 'color-contrast' && /\.vt-|shell__badge|tabbar__badge/.test(v.target)))
      expect(found.map((v) => `[${v.rule}] ${v.target} — ${v.detail}`)).toEqual([])
    })
  })
}
