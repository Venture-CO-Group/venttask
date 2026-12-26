import { expect, test, type Page } from '@playwright/test'
import { cleanUp, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.0 — the owner's production bugs B1–B13 (Figma rows 13–14: 129:12433 … 134:15766), in en, hu, de,
 * ru and es, on desktop (1440×900) and on a phone (390×844). Screenshots: test-results/m6-fixes/.
 */

// An action that cannot happen says which one (instead of the whole test timing out).
test.use({ actionTimeout: 10_000 })

/** The body token's first family (the browser's serif must never show up in a teleported surface). */
const bodyFamily = (page: Page) =>
  page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--vt-font-body').split(',')[0]!.trim().replace(/["']/g, ''))
const familyOf = (page: Page, selector: string) =>
  page.locator(selector).first().evaluate((el) => getComputedStyle(el).fontFamily.split(',')[0]!.trim().replace(/["']/g, ''))

/** Native prompt / alert / confirm never appear (B4): any dialog fails the flow. */
function noNativeDialogs(page: Page) {
  page.on('dialog', async (dialog) => {
    await dialog.dismiss()
    throw new Error(`native ${dialog.type()} dialog: ${dialog.message()}`)
  })
}

test.describe('favicon and icons (B1)', () => {
  test('every public and app page links a 200 icon', async ({ page, request }) => {
    for (const [path, type] of [['/favicon.ico', 'image/vnd.microsoft.icon'], ['/favicon.svg', 'image/svg+xml'], ['/icons/icon-32.png', 'image/png']] as const) {
      const res = await request.get(path)
      expect(res.status(), path).toBe(200)
      expect(res.headers()['content-type'], path).toContain(type)
      expect((await res.body()).length, path).toBeGreaterThan(0)
    }
    const ws = await workspace(page)
    for (const path of ['/legal/terms/en', '/legal/privacy/hu', '/signed-out', '/offline', `/w/${ws.slug}`, `/w/${ws.slug}/p/01ARZ3NDEKTSV4RRFFQ69G5FAV`]) {
      await page.goto(path)
      const hrefs = await page.locator('link[rel="icon"]').evaluateAll((links) => links.map((l) => l.getAttribute('href')))
      expect(hrefs, path).toEqual(['/favicon.ico', '/favicon.svg'])
    }
  })
})

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.0 fixes (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      noNativeDialogs(page)
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('menus, the context menu and the @ list use the body font; links use the inline popover (B2 B3 B4 B9)', async ({ page, isMobile }, info) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Menus'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      const family = await bodyFamily(page)
      expect(await page.evaluate(() => getComputedStyle(document.body).fontFamily)).toContain(family)

      // B2: the Sort menu is teleported to body and typed with the body font.
      await page.getByRole('button', { name: msg(l, 'project.sort.title'), exact: true }).click()
      await expect(page.locator('body > .vt-dropdown__panel[role="menu"]:visible')).toBeVisible()
      expect(await familyOf(page, 'body > .vt-dropdown__panel[role="menu"]:visible [role="menuitem"]')).toBe(family)
      await page.keyboard.press('Escape')

      // B9: right-click / Shift+F10 on a row opens the app's menu at the pointer, not the browser's.
      // (A phone has no right click: ··· and long-press come with M6.2.)
      if (isMobile) {
        await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      } else {
        const row = page.locator('.row', { hasText: task.title })
        await row.click({ button: 'right' })
        const menu = page.getByTestId('context-menu')
        await expect(menu).toBeVisible()
        expect(await familyOf(page, '[data-testid="context-menu"] [role="menuitem"]')).toBe(family)
        await expect(menu.getByRole('menuitem', { name: msg(l, 'project.contextMenu.markComplete') })).toBeVisible()
        await page.keyboard.press('Escape')
        await expect(menu).toHaveCount(0)
        await row.focus()
        await page.keyboard.press('Shift+F10')
        await expect(menu).toBeVisible()
        await menu.getByRole('menuitem', { name: msg(l, 'project.contextMenu.open'), exact: true }).click()
      }
      const panel = page.locator('.panel[role="dialog"]')
      await expect(panel).toBeVisible()

      // B3: the @ list on the menu surface, body font, above or below the caret — inside the viewport.
      const composer = panel.locator('.tl__composer .rte__area')
      await composer.click()
      await page.keyboard.type('Please read the brief @')
      const mentions = page.locator('.mentions[role="listbox"]')
      await expect(mentions).toBeVisible()
      expect(await familyOf(page, '.mentions [role="option"]')).toBe(family)
      const box = (await mentions.boundingBox())!
      const view = page.viewportSize()!
      expect(box.y).toBeGreaterThanOrEqual(0)
      expect(box.y + box.height).toBeLessThanOrEqual(view.height)
      await page.keyboard.press('Escape')
      await page.keyboard.press('Backspace') // the @
      await page.keyboard.press('Backspace') // the space before it

      // B4: link the last word with the inline popover (⌘/Ctrl+K), never window.prompt.
      for (let i = 0; i < 'brief'.length; i++) await page.keyboard.press('Shift+ArrowLeft')
      await page.keyboard.press('ControlOrMeta+k')
      const pop = page.getByTestId('link-popover')
      await expect(pop).toBeVisible()
      await expect(page.locator('.vt-command-palette, [role="dialog"][aria-modal="true"]').filter({ hasText: msg(l, 'search.button') })).toHaveCount(0)
      const url = pop.getByRole('textbox')
      await expect(url).toBeFocused()
      await url.fill('javascript:alert(1)')
      await expect(pop.getByRole('alert')).toHaveText(msg(l, 'collab.editor.linkInvalid'))
      await expect(pop.getByTestId('link-apply')).toBeDisabled()
      await url.fill('https://ventureco.group/brief')
      await url.press('Enter')
      await expect(pop).toHaveCount(0)
      await expect(composer.locator('a[href="https://ventureco.group/brief"]')).toHaveText('brief')
      await page.screenshot({ path: `test-results/m6-fixes/${info.project.name}-${l}-menus.png` })
    })

    test('New task opens the panel with the title selected, also without sections (B5)', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      await page.getByTestId('project-new-task').click()
      const title = page.locator('.panel .panel__titleinput')
      await expect(title).toBeFocused()
      await expect(title).toHaveValue(msg(l, 'project.untitledTask'))
      expect(await title.evaluate((el: HTMLInputElement) => [el.selectionStart, el.selectionEnd])).toEqual([0, msg(l, 'project.untitledTask').length])
      const name = unique('Fresh')
      await page.keyboard.type(name)
      await page.keyboard.press('Enter')
      await expect(page.locator('.row__text', { hasText: name })).toBeVisible()
      // It went to the "No section" group, and stays there after a reload.
      await page.reload()
      await expect(page.locator('.row__text', { hasText: name })).toBeVisible()
    })

    test('the task panel fields line up on one grid (B6)', async ({ page }, info) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Grid'), project_id: project.id, priority: 'high' })
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      const fields = page.locator('.panel .fields')
      await expect(fields.locator('dd').nth(4)).toBeVisible()
      const lefts = await fields.locator(':scope > dd').evaluateAll((cells) => cells.map((c) => c.getBoundingClientRect().left))
      expect(lefts.length).toBeGreaterThanOrEqual(5)
      for (const left of lefts) expect(Math.abs(left - lefts[0]!)).toBeLessThanOrEqual(0.5)
      // No label pushes its value: every label fits its column.
      const overflow = await fields.locator(':scope > dt').evaluateAll((cells) => cells.filter((c) => c.scrollWidth > c.clientWidth + 1).length)
      expect(overflow).toBe(0)
      await page.locator('.panel').screenshot({ path: `test-results/m6-fixes/${info.project.name}-${l}-panel-grid.png` })
    })

    test('attachments: storage not set up, a failed upload with Retry (B10)', async ({ page }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Files'), project_id: project.id })

      // State 4: the connection drops on the presigned PUT — a row in error and a danger toast, both with Retry.
      let dropped = false
      await page.route((url) => url.pathname.startsWith('/venttask-dev/'), async (route) => {
        if (!dropped && route.request().method() === 'PUT') {
          dropped = true
          return route.abort('connectionreset')
        }
        return route.fallback()
      })
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      const att = page.locator('.panel .att')
      await expect(att.locator('.att__zone')).toContainText(msg(l, 'files.zone.title'))
      const name = `${unique('hero')}.txt`
      await att.locator('input[type="file"]').setInputFiles({ name, mimeType: 'text/plain', buffer: Buffer.from('hero copy') })
      const failed = att.locator('.file.is-failed', { hasText: name })
      await expect(failed).toContainText(msg(l, 'files.failed.network'))
      await expect(page.locator('.vt-toast--error', { hasText: msg(l, 'files.toast.notAttached', { name }) })).toBeVisible()
      await failed.getByTestId('upload-retry').click()
      await expect(page.locator('.vt-toast', { hasText: msg(l, 'files.toast.attached', { name }) })).toBeVisible()
      await expect(att.locator('.file:not(.is-failed)', { hasText: name })).toBeVisible()

      // State 3: no file store on the server — said before anyone tries; a drop explains.
      await page.route(/\/files$/, async (route) => {
        if (route.request().method() !== 'GET') return route.fallback()
        const response = await route.fetch()
        const body = await response.json()
        await route.fulfill({ response, json: { ...body, meta: { uploads_available: false } } })
      })
      await page.reload()
      const status = page.locator('.panel .att [role="status"]')
      await expect(status).toContainText(msg(l, 'files.unavailable.title'))
      await expect(status).toContainText(msg(l, 'files.unavailable.body'))
      await expect(page.locator('.panel [data-testid="attach-files"]')).toHaveAttribute('aria-disabled', 'true')
      await page.locator('.panel [data-testid="attach-files"]').click({ force: true }) // aria-disabled: Playwright would wait for it to be enabled
      await expect(page.locator('.vt-toast', { hasText: msg(l, 'files.unavailable.body') })).toBeVisible()
    })

    test('sidebar: real workspace links, logo link, collapsible rail, switcher above the content, avatar (B7 B8 B11 B12 B13)', async ({ page, isMobile }, info) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      await page.goto(`/w/${ws.slug}/p/${project.id}`)

      // B13: the avatar button sits right of search in the topbar (both layouts).
      const avatar = page.getByTestId('avatar-button')
      await expect(avatar).toBeVisible()
      const search = (await page.locator('.shell__search').boundingBox())!
      expect((await avatar.boundingBox())!.x).toBeGreaterThan(search.x)
      if (isMobile) return // the phone has the tab bar instead of the sidebar (M5.4)

      const sidebar = page.locator('.shell__sidebar')
      // B7: Members, Import and Settings lead to their pages, marked current there.
      for (const [key, path] of [['members', '/settings/members'], ['import', '/import'], ['settings', '/settings/general']] as const) {
        await sidebar.getByRole('link', { name: msg(l, `nav.${key}`), exact: true }).click()
        await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}${path}$`))
        await expect(sidebar.locator('[aria-current="page"]')).toContainText(msg(l, `nav.${key}`))
      }
      // B11: the mark and the name lead to My Day.
      await sidebar.locator('a.shell__app').click()
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}$`))

      // B8: the switcher opens above the content; every row is the top element at its centre.
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      await page.getByTestId('switcher-trigger').click()
      const panel = page.getByTestId('switcher-panel')
      await expect(panel).toBeVisible()
      const covered = await panel.locator('[data-switcher-item]').evaluateAll((rows) =>
        rows.filter((row) => {
          const r = row.getBoundingClientRect()
          const top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2)
          return !top || !row.contains(top)
        }).length)
      expect(covered).toBe(0)
      expect((await panel.boundingBox())!.width).toBeCloseTo(320, 0)
      await page.screenshot({ path: `test-results/m6-fixes/${info.project.name}-${l}-switcher.png` })
      await page.keyboard.press('Escape')

      // B12: the toggle and [ collapse to the 72 px rail; the choice survives a reload on this device.
      await page.getByTestId('sidebar-toggle').click()
      await expect(page.locator('.shell')).toHaveClass(/is-rail/)
      expect(Math.round((await sidebar.boundingBox())!.width)).toBe(72)
      const projectDot = sidebar.locator('[data-project-row] a').first()
      await projectDot.hover()
      await expect(page.getByRole('tooltip')).toBeVisible()
      await page.screenshot({ path: `test-results/m6-fixes/${info.project.name}-${l}-rail.png` })
      await page.reload()
      await expect(page.locator('.shell')).toHaveClass(/is-rail/)
      await page.keyboard.press('[')
      await expect(page.locator('.shell')).not.toHaveClass(/is-rail/)
      expect(Math.round((await sidebar.boundingBox())!.width)).toBe(248)
    })
  })
}
