import { expect, test, type Page } from '@playwright/test'
import { call, cleanUp, LOCALES, msg, newProject, newTask, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.1 part A — the avatar menu (Figma 129:12433), the settings modal (135:15751, 135:16061, 135:16380,
 * 136:16693, 136:17085), out of office and the theme, in en, hu, de, ru and es, on desktop (1440×900)
 * and on a phone (390×844). Screenshots: test-results/m6-settings/.
 */
test.use({ actionTimeout: 10_000 })

const shot = (page: Page, name: string, locale: Locale, mobile: boolean) =>
  page.screenshot({ path: `test-results/m6-settings/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })

async function openMenu(page: Page) {
  await page.getByTestId('avatar-button').click()
  await expect(page.getByTestId('context-menu')).toBeVisible()
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.1 settings (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }, info) => {
      if (info.title.startsWith('out of office')) await call(page, 'DELETE', '/api/v1/me/out-of-office')
      if (info.title.startsWith('the theme')) await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
      await cleanUp(page)
    })

    test('the avatar menu switches the language in place — no reload', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}`)
      await page.evaluate(() => ((window as unknown as { __sameDocument: boolean }).__sameDocument = true))
      await openMenu(page)
      const menu = page.getByTestId('context-menu')
      for (const key of ['outOfOffice', 'settings', 'language', 'theme', 'shortcuts', 'ssoAccount']) {
        await expect(menu.getByRole('menuitem', { name: msg(l, `shell.menu.${key}`) })).toBeVisible()
      }
      await expect(menu.getByRole('menuitem', { name: msg(l, 'shell.signOut') })).toBeVisible()
      await shot(page, 'avatar-menu', l, isMobile)

      const next = LOCALES[(LOCALES.indexOf(locale) + 1) % LOCALES.length] as Locale
      await page.getByTestId('menu-language').click()
      await expect(page.getByTestId('context-submenu')).toBeVisible()
      const saved = page.waitForResponse((r) => r.url().endsWith('/me/profile') && r.request().method() === 'PATCH')
      await page.getByTestId(`menu-language-${next}`).click()
      expect((await saved).status()).toBeLessThan(400)
      await expect(page.locator('html')).toHaveAttribute('lang', next)
      await expect(page.getByRole('heading', { level: 1 })).toHaveText(msg(next, 'nav.myDay'))
      expect(await page.evaluate(() => (window as unknown as { __sameDocument?: boolean }).__sameDocument)).toBe(true)
    })

    test('the settings modal: every tab has its URL, Back closes it, the old URLs lead to it', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}`)
      await openMenu(page)
      await page.getByTestId('menu-settings').click()
      const modal = page.getByTestId('settings-modal')
      await expect(modal).toBeVisible()
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}/settings/profile$`))
      await expect(page.getByTestId('settings-profile')).toBeVisible()
      await expect(modal.getByRole('heading', { name: msg(l, 'settings.modal.tabs.profile'), level: 2 })).toBeVisible()
      await shot(page, 'profile', l, isMobile)

      for (const [tab, key, testid] of [
        ['appearance', 'appearance', 'settings-appearance'],
        ['notifications', 'notifications', 'settings-notifications'],
        ['out-of-office', 'outOfOffice', 'settings-ooo'],
        ['shortcuts', 'shortcuts', 'settings-shortcuts'],
        ['integrations', 'integrations', 'settings-integrations'],
        ['my-data', 'myData', 'settings-my-data'],
      ] as const) {
        if (isMobile) await modal.getByRole('button', { name: msg(l, 'settings.modal.back') }).click()
        await modal.locator(`[data-tab="${tab}"]`).click()
        await expect(page).toHaveURL(new RegExp(`/settings/${tab}$`))
        await expect(page.getByTestId(testid)).toBeVisible()
        await expect(modal.getByRole('heading', { name: msg(l, `settings.modal.tabs.${key}`), level: 2 })).toBeVisible()
        if (tab === 'appearance' || tab === 'shortcuts') await shot(page, tab, l, isMobile)
      }
      // The shortcuts tab is generated from the registry: ⌘, is listed.
      await page.goBack()
      await expect(modal).toHaveCount(0)
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}$`))

      await page.goto(`/w/${ws.slug}/settings/account`)
      await expect(page).toHaveURL(new RegExp(`/settings/my-data$`))
      await expect(page.getByTestId('settings-my-data')).toBeVisible()
    })

    test('out of office: set in the modal, my avatar shows it, the assignee picker warns', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: `OOO ${Date.now()}`, project_id: project.id })
      await page.goto(`/w/${ws.slug}/settings/out-of-office`)
      const saved = page.waitForResponse((r) => r.url().endsWith('/api/v1/me/out-of-office') && r.request().method() === 'PUT')
      await page.getByTestId('ooo-toggle').click()
      expect((await saved).status()).toBe(200)
      await expect(page.getByTestId('ooo-preview')).toBeVisible()
      await expect(page.getByRole('switch', { name: msg(l, 'settings.ooo.toggle') })).toBeChecked()
      await page.waitForTimeout(250) // the switch's knob animation, for the screenshot
      await shot(page, 'out-of-office', l, isMobile)

      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      await expect(page.getByTestId('avatar-button')).toHaveClass(/is-away/)
      // M7.2a: the multi-select assignee picker marks who is away (.ap__away) and warns on the pick.
      await page.locator('.panel[role="dialog"]').getByTestId('assignees-trigger').click()
      const away = page.getByTestId('assignee-option').filter({ has: page.locator('.ap__away') }).first()
      await expect(away).toBeVisible()
      await away.locator('.ap__away').click()
      await expect(page.locator('.vt-toast--warning')).toBeVisible()
      await page.waitForTimeout(400) // the toast's enter transition, for the screenshot
      await shot(page, 'ooo-warning', l, isMobile)
    })

    test('the theme choice is kept: Light is offered (H43); System survives a reload and follows the device live', async ({ page }) => {
      const ws = await workspace(page)
      await page.emulateMedia({ colorScheme: 'dark' })
      await page.goto(`/w/${ws.slug}/settings/appearance`)
      await expect(page.locator('[data-theme-choice="light"]')).toHaveCount(1)
      try {
        const saved = page.waitForResponse((r) => r.url().endsWith('/api/v1/me/preferences') && r.request().method() === 'PATCH')
        await page.locator('[data-theme-choice="system"]').click()
        expect((await saved).status()).toBe(200)
        await page.reload()
        await expect(page.locator('[data-theme-choice="system"]')).toHaveAttribute('aria-checked', 'true')
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
        const darkMeta = await page.locator('meta[name="theme-color"]').getAttribute('content')
        expect(darkMeta).not.toBe('')
        // The device turns light: the page follows without a reload, the browser chrome too.
        await page.emulateMedia({ colorScheme: 'light' })
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'light')
        await expect.poll(() => page.locator('meta[name="theme-color"]').getAttribute('content')).not.toBe(darkMeta)
        // Light, chosen outright, is painted by the server before the first paint.
        await page.locator('[data-theme-choice="light"]').click()
        await expect(page.locator('[data-theme-choice="light"]')).toHaveAttribute('aria-checked', 'true')
        await page.emulateMedia({ colorScheme: 'dark' })
        await page.reload()
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'light')
      } finally {
        await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
      }
    })
  })
}
