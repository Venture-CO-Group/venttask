import { expect, test, type Browser, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, LOCALES, msg, msgIn, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.9 (ADR-0023; Figma 167:26634 + dev notes 1–5) — the read-only public board link in en, hu, de,
 * ru and es, on a desktop (1440×900) and a phone (390×844): Share… from the project ··· menu, the
 * link on, the fields chosen, the public page in a signed-out browser (no description, no private
 * task, initials only), Regenerate (the old link 404 at once, Undo) and Turn off (Undo) without a
 * confirmation; a private project says why; the workspace admin's switch; the WCAG audit on the
 * dialog, the public page and the 404 in both themes. Screenshots: test-results/m7-public-board/.
 */
test.use({ actionTimeout: 10_000 })

const bl = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('boardlink', l, key, values)
const pb = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('publicboard', l, key, values)

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m7-public-board/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

/** A signed-out browser (no session, no cookie of ours) — how a viewer of the link opens it. */
async function outsider(browser: Browser, baseURL: string | undefined, isMobile: boolean, colorScheme: 'dark' | 'light' = 'dark') {
  // The colour-scheme client hint as a browser sends it (headless Chromium reports the host's, not the emulated one).
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, colorScheme, storageState: { cookies: [], origins: [] }, extraHTTPHeaders: { 'Sec-CH-Prefers-Color-Scheme': colorScheme }, viewport: isMobile ? { width: 390, height: 844 } : { width: 1440, height: 900 } })
  return { context, page: await context.newPage() }
}

const path = (url: string) => url.replace(/^https?:\/\/[^/]+/, '')

async function openShare(page: Page, l: Locale, slug: string, projectId: string) {
  await page.goto(`/w/${slug}/p/${projectId}`)
  await page.getByTestId('project-header-menu').click()
  await page.getByRole('menuitem', { name: msg(l, 'boardlinkMenu.share') }).click()
  await expect(page.getByTestId('share-board-toggle')).toBeVisible()
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.9 public board link (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('Share… turns the link on; a signed-out browser sees the allowlisted board; regenerate and turn off with Undo', async ({ page, browser, baseURL, isMobile }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Website relaunch'))
      const sections = (await call<{ sections: { id: string; name: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/tasks`)).json.sections
      const visible = await newTask(page, ws.slug, { title: 'Translate landing to DE, RU, ES', project_id: project.id, section_id: sections[0]?.id, due_on: '2026-12-04', description: { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Inner description' }] }] } })
      await newTask(page, ws.slug, { title: 'My private task' })

      await openShare(page, l, ws.slug, project.id)
      await expect(page.getByTestId('share-board-off')).toHaveText(bl(l, 'offHint'))
      await shot(page, 'dialog-off', l, isMobile)
      await page.getByTestId('share-board-toggle').getByRole('switch').click()
      await expect(page.getByTestId('share-board-url')).toContainText('/b/')
      await expect(page.getByTestId('share-board-show_assignees').getByRole('switch')).toHaveAttribute('aria-checked', 'false')
      await page.getByTestId('share-board-show_assignees').getByRole('switch').click()
      await expect.poll(async () => (await call<{ data: { link: { options: { show_assignees: boolean } } } }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/public-link`)).json.data.link.options.show_assignees).toBe(true)
      await shot(page, 'dialog-on', l, isMobile)
      const first = (await call<{ data: { link: { url: string } } }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/public-link`)).json.data.link.url

      const viewer = await outsider(browser, baseURL, isMobile)
      try {
        const res = await viewer.page.goto(`${path(first)}?lang=${l}`)
        expect(res?.status()).toBe(200)
        expect(res?.headers()['referrer-policy']).toBe('no-referrer')
        expect(res?.headers()['x-robots-tag']).toContain('noindex')
        await expect(viewer.page.getByRole('heading', { level: 1 })).toHaveText(project.name)
        await expect(viewer.page.getByText(visible.title)).toBeVisible()
        if (!isMobile) await expect(viewer.page.locator('.pb-badge')).toHaveText(pb(l, 'readOnly'))
        await expect(viewer.page.locator('body')).not.toContainText('Inner description')
        await expect(viewer.page.locator('body')).not.toContainText('My private task')
        await expect(viewer.page.locator('.pb-card').first()).not.toHaveAttribute('href', /.*/)
        expect(await viewer.context.cookies()).toEqual([])
        await shot(viewer.page, 'public', l, isMobile)

        // Regenerate: no confirmation; the old link is the one 404 page at once; Undo brings it back.
        await page.getByTestId('share-board-regenerate').click()
        await expect(page.locator('.vt-toast').filter({ hasText: bl(l, 'regenerated') })).toBeVisible()
        expect((await viewer.page.goto(`${path(first)}?lang=${l}`))?.status()).toBe(404)
        await expect(viewer.page.getByRole('heading', { level: 1 })).toHaveText(pb(l, 'missing.title'))
        await shot(viewer.page, 'public-404', l, isMobile)
        await page.locator('.vt-toast').filter({ hasText: bl(l, 'regenerated') }).getByRole('button', { name: msg(l, 'actions.undo') }).click()
        await expect.poll(async () => (await call<{ data: { link: { url: string } } }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/public-link`)).json.data.link.url).toBe(first)
        expect((await viewer.page.goto(`${path(first)}?lang=${l}`))?.status()).toBe(200)

        // Turn off: no confirmation (rule 4), a toast with Undo.
        await page.goto(`/w/${ws.slug}/p/${project.id}`)
        await page.getByTestId('project-header-menu').click()
        await page.getByRole('menuitem', { name: msg(l, 'boardlinkMenu.share') }).click()
        await expect(page.getByTestId('share-board-url')).toContainText('/b/')
        await page.getByTestId('share-board-off-button').click()
        await expect(page.locator('.vt-toast').filter({ hasText: bl(l, 'turnedOff') })).toBeVisible()
        await expect(page.getByTestId('share-board-toggle').getByRole('switch')).toHaveAttribute('aria-checked', 'false')
        expect((await viewer.page.goto(`${path(first)}?lang=${l}`))?.status()).toBe(404)
      } finally {
        await viewer.context.close()
      }
    })

    test('a private project has no public link, and the workspace switch turns every link off', async ({ page, browser, baseURL, isMobile }) => {
      test.setTimeout(60_000)
      const ws = await workspace(page)
      const secret = (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects`, { name: unique('Board redesign'), visibility: 'private' })).json.data
      await openShare(page, l, ws.slug, secret.id)
      await expect(page.getByTestId('share-board-toggle').getByRole('switch')).toBeDisabled()
      await expect(page.getByTestId('share-board-unavailable')).toHaveText(bl(l, 'private'))
      await shot(page, 'dialog-private', l, isMobile)
      await call(page, 'DELETE', `/api/v1/w/${ws.slug}/projects/${secret.id}`)

      const project = await newProject(page, ws.slug, unique('Website relaunch'))
      const url = (await call<{ data: { link: { url: string } } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/public-link`)).json.data.link.url
      try {
        await page.goto(`/w/${ws.slug}/settings/general`)
        const toggle = page.getByTestId('public-boards-toggle').getByRole('switch')
        await expect(toggle).toHaveAttribute('aria-checked', 'true')
        await expect(page.getByTestId('public-boards-setting')).toContainText(msg(l, 'workspaceGeneral.publicBoards.body'))
        await toggle.click()
        await expect.poll(async () => (await call<{ data: { enabled: boolean } }>(page, 'GET', `/api/v1/w/${ws.slug}/public-board-settings`)).json.data.enabled).toBe(false)
        await shot(page, 'settings-off', l, isMobile)
        const viewer = await outsider(browser, baseURL, isMobile)
        expect((await viewer.page.goto(`${path(url)}?lang=${l}`))?.status()).toBe(404)
        await openShare(page, l, ws.slug, project.id)
        await expect(page.getByTestId('share-board-unavailable')).toHaveText(bl(l, 'workspaceOff'))
        await call(page, 'PATCH', `/api/v1/w/${ws.slug}/public-board-settings`, { enabled: true })
        expect((await viewer.page.goto(`${path(url)}?lang=${l}`))?.status()).toBe(200)
        await viewer.context.close()
      } finally {
        await call(page, 'PATCH', `/api/v1/w/${ws.slug}/public-board-settings`, { enabled: true })
      }
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`the Share dialog, the public board and its 404 pass the WCAG audit (${theme})`, async ({ page, browser, baseURL, isMobile }) => {
        test.setTimeout(90_000)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const ws = await workspace(page)
          const project = await newProject(page, ws.slug, unique('Audit board'))
          const sections = (await call<{ sections: { id: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/tasks`)).json.sections
          const label = (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/labels`, { name: unique('i18n').slice(0, 20), color: 'mail' })).json.data
          const task = await newTask(page, ws.slug, { title: 'Translate landing', project_id: project.id, section_id: sections[0]?.id, due_on: '2026-12-04', assignee_sub: (await call<{ data: { sub: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/members`)).json.data[0]!.sub })
          await call(page, 'PUT', `/api/v1/w/${ws.slug}/tasks/${task.id}/labels`, { label_ids: [label.id] }, { 'If-Match': `"${task.version}"` })
          const done = await newTask(page, ws.slug, { title: 'Wireframes', project_id: project.id, section_id: sections[1]?.id })
          await call(page, 'PATCH', `/api/v1/w/${ws.slug}/tasks/${done.id}`, { completed: true }, { 'If-Match': `"${done.version}"` })
          const made = (await call<{ data: { link: { url: string; version: number } } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/public-link`)).json.data.link
          await call(page, 'PATCH', `/api/v1/w/${ws.slug}/projects/${project.id}/public-link`, { show_assignees: true }, { 'If-Match': `"${made.version}"` })

          const found: string[] = []
          const check = async (p: Page, name: string) => {
            await p.mouse.move(0, 0)
            await p.waitForTimeout(400)
            for (const v of await audit(p)) {
              const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
              if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
              found.push(`${name}: [${v.rule}] ${v.target} — ${v.detail}`)
            }
            await shot(p, `audit-${name}`, l, isMobile, theme)
          }
          await openShare(page, l, ws.slug, project.id)
          await expect(page.getByTestId('share-board-url')).toContainText('/b/')
          await check(page, 'dialog')

          const viewer = await outsider(browser, baseURL, isMobile, theme)
          try {
            await viewer.page.goto(`${path(made.url)}?lang=${l}`)
            await expect(viewer.page.getByText('Translate landing')).toBeVisible()
            await check(viewer.page, 'public')
            await viewer.page.goto(`/b/${'x'.repeat(43)}?lang=${l}`)
            await check(viewer.page, 'public-404')
          } finally {
            await viewer.context.close()
          }
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
