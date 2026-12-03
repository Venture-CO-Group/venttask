import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, LOCALES, msg, msgIn, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.8 part B — G1 Google Drive (spec 23.8; Figma 146:24278, 146:24601, 136:17085 + dev notes) in en,
 * hu, de, ru and es, on a desktop (1440×900) and a phone (390×844):
 *  - the workspace's Settings · Integrations: Drive on/off and allowed domains, saved at once and
 *    jumping back on a refusal, "Waiting for Google credentials" under the Null driver (no credentials
 *    exist, H38) — against the real server;
 *  - the task panel: "Attach files ▾" → "Link from Google Drive", the Google Picker MOCKED in the page
 *    (no Google script is loaded) and the Drive endpoints mocked at the network edge (the server's Null
 *    driver cannot link) — rows open on Google in a new tab, Remove offers Undo; the first-use connect
 *    round trip goes through the real server and comes back with "not set up";
 *  - my Google account card (Null driver: waiting);
 *  - the WCAG audit on both themes. The server rules (PKCE, scope, domain, RLS…) are in Pest.
 * Screenshots: test-results/m6-drive/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-drive/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

const ig = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('integrations', l, key, values)
const adminUrl = (slug: string) => `/w/${slug}/settings/workspace-integrations`
const setDrive = (page: Page, slug: string, body: Record<string, unknown>) => call(page, 'PATCH', `/api/v1/w/${slug}/workspace-integrations/google_drive`, body)

interface Link {
  id: string
  provider: 'google'
  kind: 'file' | 'folder'
  name: string
  mime: string
  web_view_link: string
  linked_by: { sub: string; name: string }
  created_at: string
  can: { remove: boolean }
}
const LINKS: Link[] = [
  { id: '01JDRIVELINK0000000000000A', provider: 'google', kind: 'folder', name: 'Website relaunch / Hero photos', mime: 'application/vnd.google-apps.folder', web_view_link: 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOp', linked_by: { sub: 'x', name: 'Tamás' }, created_at: '2026-11-30T10:00:00Z', can: { remove: true } },
  { id: '01JDRIVELINK0000000000000B', provider: 'google', kind: 'file', name: 'Copy deck v4', mime: 'application/vnd.google-apps.document', web_view_link: 'https://docs.google.com/document/d/1DocDocDocDocDoc0/edit', linked_by: { sub: 'y', name: 'Anna' }, created_at: '2026-11-30T10:01:00Z', can: { remove: true } },
]

/**
 * Google, mocked: the Picker answers with two picked ids; the Drive endpoints answer as the live driver
 * would (the files list carries the links once linked; the picker token; linking; removing with Undo).
 */
async function mockDrive(page: Page, slug: string, taskId: string, opts: { connected: boolean }) {
  const state = { linked: [] as Link[], picked: [] as string[] }
  await page.addInitScript(() => {
    class Builder {
      private cb: ((d: unknown) => void) | null = null
      addView() { return this }
      enableFeature() { return this }
      setMaxItems() { return this }
      setOAuthToken() { return this }
      setDeveloperKey() { return this }
      setAppId() { return this }
      setLocale() { return this }
      setCallback(cb: (d: unknown) => void) { this.cb = cb; return this }
      build() { return { setVisible: () => setTimeout(() => this.cb?.({ action: 'picked', docs: [{ id: '1AbCdEfGhIjKlMnOp' }, { id: '1DocDocDocDocDoc0' }] }), 50) } }
    }
    ;(window as unknown as { google: unknown }).google = { picker: { Action: { PICKED: 'picked', CANCEL: 'cancel' }, Feature: { MULTISELECT_ENABLED: 'm' }, ViewId: { DOCS: 'd' }, DocsView: class { setIncludeFolders() { return this } setSelectFolderEnabled() { return this } }, PickerBuilder: Builder } }
  })
  await page.route(new RegExp(`/api/v1/w/${slug}/tasks/${taskId}/files$`), async (route) => {
    if (route.request().method() !== 'GET') return route.fallback()
    const real = await route.fetch()
    const json = await real.json()
    await route.fulfill({ response: real, json: { ...json, drive_links: state.linked, meta: { ...json.meta, drive: { enabled: true, available: true, connected: opts.connected } } } })
  })
  await page.route(new RegExp(`/api/v1/w/${slug}/me/drive/picker$`), (route) =>
    opts.connected
      ? route.fulfill({ json: { data: { access_token: 'ya29.mock', expires_at: new Date(Date.now() + 3600_000).toISOString(), client_id: 'mock.apps.googleusercontent.com', api_key: 'mock-key', app_id: '123456789', max_items: 20 } } })
      : route.fallback(), // the real server: not connected (409) → off to Google
  )
  await page.route(new RegExp(`/api/v1/w/${slug}/tasks/${taskId}/drive-links$`), async (route) => {
    state.picked = (route.request().postDataJSON() as { ids: string[] }).ids
    state.linked = LINKS
    await route.fulfill({ status: 201, json: { data: state.linked } })
  })
  await page.route(new RegExp(`/api/v1/w/${slug}/drive-links/[0-9A-Z]{26}$`), async (route) => {
    const id = route.request().url().split('/').pop()
    state.linked = state.linked.filter((l) => l.id !== id)
    await route.fulfill({ json: { undo_token: 'mock-undo', undo_expires_at: new Date(Date.now() + 60_000).toISOString() } })
  })
  return state
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.8 Google Drive (${locale})`, () => {
    let slug = ''
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
      slug = (await workspace(page)).slug
      await setDrive(page, slug, { enabled: false, allowed_domains: [] })
    })
    test.afterEach(async ({ page }) => {
      await setDrive(page, slug, { enabled: false, allowed_domains: [] })
      await cleanUp(page)
    })

    test('workspace settings (Figma 161:26595 / 161:26638): domain checked inline, Connect → waiting for the Google admin, Cancel; on for any account with domains; a refusal jumps back', async ({ page, isMobile }) => {
      await page.goto(adminUrl(slug))
      const card = page.locator('[data-integration="google_drive"]')
      const state = async () => (await call<{ data: { google_drive: { enabled: boolean; status: string; allowed_domains: string[] } } }>(page, 'GET', `/api/v1/w/${slug}/workspace-integrations`)).json.data.google_drive
      await expect(card.getByRole('heading', { name: ig(l, 'admin.google.title') })).toBeVisible()
      await expect(page.getByTestId('wi-drive-waiting')).toHaveText(ig(l, 'admin.drive.waiting')) // the Null driver (H38)
      await expect(page.getByTestId('wi-google-badge')).toHaveText(ig(l, 'admin.google.off'))
      // E-mail to task is switched off (venttask.features.mail_in, backlog M7): no card on the dev stack.
      await expect(page.locator('[data-integration="calendar"]')).toBeVisible()
      await expect(page.locator('[data-integration="email"]')).toHaveCount(0)
      await expect(page.locator('[data-integration="ai"]')).toHaveCount(0) // moved to Settings → AI

      await page.getByTestId('wi-domain-input').fill('https://ventureco.hu')
      await page.getByTestId('wi-google-connect').click()
      await expect(page.getByTestId('wi-domain-error')).toHaveText(ig(l, 'admin.google.domainInvalid'))
      await shot(page, 'admin-error', l, isMobile)
      await page.getByTestId('wi-domain-input').fill('VentureCo.hu')
      await page.getByTestId('wi-google-connect').click()
      await expect(page.getByTestId('wi-google-badge')).toHaveText(ig(l, 'admin.google.pending'))
      await expect(page.getByTestId('wi-google-pending')).toContainText(ig(l, 'admin.google.pendingText'))
      await expect.poll(async () => (await state()).status).toBe('pending')
      await page.getByTestId('wi-google-check').click()
      await expect(page.locator('.vt-toast').getByText(ig(l, 'admin.google.stillWaiting'))).toBeVisible()
      await shot(page, 'admin-pending', l, isMobile)
      await page.getByTestId('wi-google-cancel').click()
      await expect(page.getByTestId('wi-google-badge')).toHaveText(ig(l, 'admin.google.off'))

      // Any Google account: on at once; domains are edited on the card.
      await page.getByTestId('wi-domain-input').fill('')
      await page.getByTestId('wi-google-connect').click()
      await expect(page.getByTestId('wi-google-badge')).toHaveText(ig(l, 'admin.google.on'))
      await page.getByTestId('wi-domain-add').click()
      await page.getByTestId('wi-domain-add-input').fill('not a domain')
      await page.getByTestId('wi-domain-save').click()
      await expect(page.getByRole('alert')).toHaveText(ig(l, 'admin.google.domainInvalid'))
      await page.getByTestId('wi-domain-add-input').fill('@VentureCo.Group')
      await page.getByTestId('wi-domain-save').click()
      await expect(page.getByTestId('wi-domain')).toHaveText('@ventureco.group')
      await expect.poll(async () => (await state()).allowed_domains).toEqual(['ventureco.group'])
      await shot(page, 'admin', l, isMobile)
      await page.getByTestId('wi-domain').click() // the chip removes it
      await expect(page.getByTestId('wi-domain')).toHaveCount(0)

      await refuseNext(page, 'PATCH', /\/workspace-integrations\/google_drive$/)
      await page.getByTestId('wi-google-off').click()
      await expect(errorToast(page)).toBeVisible()
      await expect(page.getByTestId('wi-google-badge')).toHaveText(ig(l, 'admin.google.on'))
    })

    test('task panel: Attach files ▾ → Link from Google Drive (Picker mocked), rows open on Google, Remove with Undo', async ({ page, isMobile }) => {
      const project = await newProject(page, slug)
      const task = await newTask(page, slug, { title: unique('Hero copy'), project_id: project.id })
      const state = await mockDrive(page, slug, task.id, { connected: true })
      await page.goto(`/w/${slug}/p/${project.id}?task=${task.id}`)
      const panel = page.locator('.panel[role="dialog"]')
      await expect(panel).toBeVisible()

      // The panel may still be wiring its menu right after it opens: retry the click until the menu shows.
      await expect(async () => {
        await panel.getByTestId('attach-files').click()
        await expect(page.getByTestId('attach-upload')).toHaveText(ig(l, 'drive.menu.upload'), { timeout: 1500 })
      }).toPass({ timeout: 10_000 })
      await page.getByTestId('attach-drive').click()
      const rows = panel.getByTestId('drive-link')
      await expect(rows).toHaveCount(2)
      expect(state.picked).toEqual(['1AbCdEfGhIjKlMnOp', '1DocDocDocDocDoc0']) // only ids leave the page
      await expect(page.locator('.vt-toast').getByText(ig(l, 'drive.linked', { count: 2 }))).toBeVisible()
      await expect(rows.first()).toContainText(ig(l, 'drive.folder', { name: 'Tamás' }))
      await expect(rows.nth(1)).toContainText(ig(l, 'drive.file', { type: ig(l, 'drive.type.document'), name: 'Anna' }))
      const open = rows.first().getByRole('link', { name: ig(l, 'drive.open', { name: LINKS[0].name }) })
      await expect(open).toHaveAttribute('href', LINKS[0].web_view_link)
      await expect(open).toHaveAttribute('target', '_blank')
      await expect(open).toHaveAttribute('rel', /noopener/)
      // Nothing from Google was loaded into the page (the Picker is mocked; icons are local glyphs).
      expect(await page.evaluate(() => [...document.scripts].some((s) => s.src.includes('google')) || [...document.images].some((i) => i.src.includes('google')))).toBe(false)
      await shot(page, 'panel', l, isMobile)

      await rows.nth(1).getByTestId('drive-link-menu').click()
      await page.getByTestId('drive-remove').click()
      await expect(rows).toHaveCount(1)
      await expect(page.locator('.vt-toast').getByText(ig(l, 'drive.removed', { name: 'Copy deck v4' }))).toBeVisible()
      await expect(page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') })).toBeVisible()
    })

    test('Drive turned off by an admin: the links degrade to plain links (Figma 161:26568)', async ({ page, isMobile }) => {
      const project = await newProject(page, slug)
      const task = await newTask(page, slug, { title: unique('Plain'), project_id: project.id })
      await page.route(new RegExp(`/api/v1/w/${slug}/tasks/${task.id}/files$`), async (route) => {
        if (route.request().method() !== 'GET') return route.fallback()
        const real = await route.fetch()
        const json = await real.json()
        await route.fulfill({ response: real, json: { ...json, drive_links: LINKS, meta: { ...json.meta, drive: { enabled: false, available: true, connected: true } } } })
      })
      await page.goto(`/w/${slug}/p/${project.id}?task=${task.id}`)
      const rows = page.locator('.panel[role="dialog"]').getByTestId('drive-link')
      await expect(rows).toHaveCount(2)
      await expect(rows.first()).toContainText('drive.google.com/drive/folders/')
      await expect(rows.first()).toContainText(ig(l, 'drive.plain'))
      await expect(rows.first()).not.toContainText('Hero photos')
      await expect(page.getByTestId('drive-link-menu')).toHaveCount(0)
      await rows.first().scrollIntoViewIfNeeded()
      await shot(page, 'plain', l, isMobile)
    })

    test('first use: off to connect the Google account and back — this server says Drive is not set up', async ({ page }) => {
      await setDrive(page, slug, { enabled: true })
      const project = await newProject(page, slug)
      const task = await newTask(page, slug, { title: unique('Connect'), project_id: project.id })
      await mockDrive(page, slug, task.id, { connected: false })
      await page.goto(`/w/${slug}/p/${project.id}?task=${task.id}`)
      const panel = page.locator('.panel[role="dialog"]')
      // The panel may still be wiring its menu right after it opens: retry the click until the menu shows.
      await expect(async () => {
        await panel.getByTestId('attach-files').click()
        await expect(page.getByTestId('attach-drive')).toBeVisible({ timeout: 1500 })
      }).toPass({ timeout: 10_000 })
      await page.getByTestId('attach-drive').click()
      // The real server: not connected (409) → /integrations/google/connect → the Null driver sends it back.
      await expect(errorToast(page).getByText(ig(l, 'drive.error.drive_unavailable'))).toBeVisible()
      await expect(page).toHaveURL(new RegExp(`/w/${slug}/p/${project.id}\\?task=${task.id}$`)) // the marker is gone, the panel open
      await expect(panel).toBeVisible()
    })

    test('my Google account card: waiting for Google while the driver is Null', async ({ page, isMobile }) => {
      await page.goto(`/w/${slug}/settings/integrations`)
      const card = page.locator('[data-integration="google"]')
      await expect(card.getByRole('heading', { name: ig(l, 'google.title') })).toBeVisible()
      await expect(card.getByTestId('google-waiting')).toHaveText(ig(l, 'google.waiting'))
      await shot(page, 'account', l, isMobile)
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`Drive screens pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(120_000)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const found: string[] = []
          const check = async (name: string) => {
            await page.mouse.move(0, 0)
            await page.waitForTimeout(400)
            for (const v of await audit(page)) {
              const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
              if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
              found.push(`${name}: [${v.rule}] ${v.target} — ${v.detail}`)
            }
            await shot(page, `audit-${name}`, l, isMobile, theme)
          }
          // Waiting for the Google admin (161:26638), then on with two domains.
          await setDrive(page, slug, { enabled: true, allowed_domains: ['ventureco.group'] })
          await page.goto(adminUrl(slug))
          await expect(page.getByTestId('wi-google-pending')).toBeVisible()
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('admin-pending')
          await setDrive(page, slug, { enabled: false })
          await page.reload()
          await page.getByTestId('wi-domain-input').fill('https://x')
          await page.getByTestId('wi-google-connect').click()
          await expect(page.getByTestId('wi-domain-error')).toBeVisible()
          await check('admin-off')
          await setDrive(page, slug, { enabled: true, allowed_domains: [] })
          await setDrive(page, slug, { allowed_domains: ['ventureco.group', 'civilut.hu'] })
          await page.goto(adminUrl(slug))
          await expect(page.getByTestId('wi-domain')).toHaveCount(2)
          await check('admin')

          const project = await newProject(page, slug)
          const task = await newTask(page, slug, { title: unique('Audit'), project_id: project.id })
          await mockDrive(page, slug, task.id, { connected: true })
          await page.goto(`/w/${slug}/p/${project.id}?task=${task.id}`)
          const panel = page.locator('.panel[role="dialog"]')
          await panel.getByTestId('attach-files').click()
          await page.getByTestId('attach-drive').click()
          await expect(panel.getByTestId('drive-link')).toHaveCount(2)
          await page.waitForTimeout(4500) // the toast fades before the audit
          await check('panel')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
