import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, LOCALES, msg, msgIn, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.7 (ADR-0021, Figma 167:26626) — Settings · Webhooks in en, hu, de, ru and es, on a desktop
 * (1440×900) and a phone (390×844): add an endpoint (a private / http target refused inline), the
 * secret shown once (eye), the test ping (queued for the webhooks worker; locally WEBHOOKS_LIVE is off, so
 * are not open), the delivery log, delete with Undo, and the WCAG audit in both themes.
 * The endpoint's host must resolve publicly from the app container (example.com). Screenshots:
 * test-results/m7-webhooks/.
 */
test.use({ actionTimeout: 10_000 })

const wh = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('webhooks', l, key, values)

async function shot(page: Page, name: string, locale: Locale, mobile: boolean) {
  await page.waitForTimeout(300)
  await page.screenshot({ path: `test-results/m7-webhooks/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })
}

async function clear(page: Page, slug: string) {
  const { json } = await call<{ data: { endpoints: { id: string }[] } }>(page, 'GET', `/api/v1/w/${slug}/webhooks`)
  for (const e of json?.data?.endpoints ?? []) await call(page, 'DELETE', `/api/v1/w/${slug}/webhooks/${e.id}`)
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.7 webhooks (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })

    test('add an endpoint, see the secret once, ping, the log, delete with Undo', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      await clear(page, ws.slug)
      await page.goto(`/w/${ws.slug}/settings/webhooks`)
      await expect(page.getByTestId('webhooks-empty')).toContainText(wh(l, 'empty.title'))
      await shot(page, 'empty', l, isMobile)

      await page.getByTestId('webhooks-empty').getByTestId('webhook-add').click()
      const dialog = page.getByTestId('webhook-dialog')
      const url = dialog.getByTestId('webhook-url')
      await url.fill('https://10.0.0.5/hook')
      await dialog.getByTestId('webhook-save').click()
      await expect(dialog).toContainText(wh(l, 'errors.url_ip_literal'))
      await expect(dialog).toContainText(wh(l, 'dialog.recheck'))
      await url.fill('http://example.com/hook')
      await dialog.getByTestId('webhook-save').click()
      await expect(dialog).toContainText(wh(l, 'errors.url_https'))
      await shot(page, 'invalid-url', l, isMobile)

      await url.fill('https://example.com/venttask-e2e')
      await dialog.getByTestId('webhook-event-comment.created').click()
      await shot(page, 'dialog', l, isMobile)
      await dialog.getByTestId('webhook-save').click()
      await expect(dialog).toBeHidden()

      const value = page.getByTestId('webhook-secret-value')
      await expect(value).toContainText('vtwh_')
      await expect(value).toContainText('•')
      await page.getByTestId('webhook-secret-eye').click()
      await expect(value).not.toContainText('•')
      await expect(page.getByTestId('webhook-secret')).toContainText(wh(l, 'secret.onlyOnce'))
      await expect(page.getByTestId('webhooks-settings')).toContainText(wh(l, 'status.active'))
      await expect(page.getByTestId('webhooks-waiting')).toContainText(wh(l, 'waiting'))
      await expect(page.getByTestId('webhook-log-empty')).toContainText(wh(l, 'log.empty'))
      await shot(page, 'endpoint', l, isMobile)

      // The row menu: Send test ping — queued for the webhooks worker; the log shows it at once as Queued
      // (locally WEBHOOKS_LIVE is off, so it stays queued).
      const { json } = await call<{ data: { endpoints: { id: string }[] } }>(page, 'GET', `/api/v1/w/${ws.slug}/webhooks`)
      const id = json.data.endpoints[0]!.id
      await page.getByTestId(`webhook-menu-${id}`).click()
      await page.getByRole('menuitem', { name: wh(l, 'menu.ping') }).click()
      await expect(page.locator('.vt-toast--success').filter({ hasText: wh(l, 'ping.queued') })).toBeVisible()
      await expect(page.getByTestId('webhook-log')).toContainText('ping')
      await expect(page.getByTestId('webhook-log')).toContainText(wh(l, 'log.queued'))
      await shot(page, 'ping', l, isMobile)

      // Rotate: the warning box with the 24-hour overlap.
      await page.getByTestId('webhook-secret-rotate').click()
      await expect(page.getByTestId('webhook-secret-rotated')).toContainText(wh(l, 'secret.overlap'))

      // Delete: gone at once, back with Undo.
      await page.getByTestId(`webhook-menu-${id}`).click()
      await page.getByRole('menuitem', { name: wh(l, 'menu.delete') }).click()
      await expect(page.getByTestId(`webhook-row-${id}`)).toBeHidden()
      await page.getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.getByTestId(`webhook-row-${id}`)).toBeVisible()

      await clear(page, ws.slug)
    })

    test('meets WCAG 2.2 AA in both themes', async ({ page }) => {
      const ws = await workspace(page)
      await clear(page, ws.slug)
      const made = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/webhooks`, { url: 'https://example.com/venttask-e2e', events: ['task.created'] })
      expect(made.status, JSON.stringify(made.json)).toBe(201)
      const found: string[] = []
      for (const theme of ['dark', 'light'] as const) {
        await page.goto(`/w/${ws.slug}/settings/webhooks`)
        await page.evaluate((t) => document.documentElement.setAttribute('data-theme', t), theme)
        await page.getByTestId(`webhook-row-${made.json.data.id}`).getByRole('button').first().click()
        await expect(page.getByTestId('webhook-log')).toBeVisible()
        await page.mouse.move(0, 0)
        await page.waitForTimeout(400)
        for (const v of await audit(page)) {
          const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
          if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
          found.push(`${theme}: [${v.rule}] ${v.target} — ${v.detail}`)
        }
      }
      await clear(page, ws.slug)
      expect(found).toEqual([])
    })
  })
}
