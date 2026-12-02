import { expect, request, test } from '@playwright/test'
import { audit } from './support/a11y'
import { call, errorToast, LOCALES, msg, msgIn, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.6 (ADR-0020; Figma 167:26622 + dev notes 1–5) in en, hu, de, ru and es, desktop and phone: Settings →
 * API keys — create a read key through the dialog, the one-time reveal (closing without copying asks
 * first), the key works from a clean client with no cookie (Bearer only) and reads only, revoke (no confirm
 * dialog, a 10 s Undo toast) → the key answers 401 at once; a refused revoke jumps back with an error toast;
 * the page and the dialog pass the WCAG audit and never scroll sideways.
 */
const k = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('apikeys', l, key, values)

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`API keys (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/me/workspaces')
      await useLocale(page, l)
    })

    test('create a read key, see it once, use it with Bearer only, revoke it → 401', async ({ page, baseURL }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}/settings/api-keys`)
      await expect(page.getByRole('heading', { name: msg(l, 'settings.nav.apiKeys'), level: 2 })).toBeVisible()
      await expect(page.getByTestId('api-keys-loading')).toHaveCount(0)
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

      const name = unique('E2E key')
      await page.getByTestId('api-key-new').first().click()
      const create = page.getByRole('dialog', { name: k(l, 'dialog.title') })
      await expect(create).toContainText(k(l, 'dialog.expiresHint'))
      await create.getByTestId('api-key-submit').click()
      await expect(create).toContainText(k(l, 'dialog.nameError')) // inline, nothing sent
      await create.getByRole('textbox').first().fill(name)
      await create.getByTestId('api-key-scope-read').click()
      await create.getByTestId('api-key-submit').click()

      const reveal = page.getByRole('dialog', { name: k(l, 'reveal.title') })
      await expect(reveal).toContainText(k(l, 'reveal.warning'))
      const secret = (await reveal.getByTestId('api-key-secret').textContent())?.trim() ?? ''
      expect(secret).toMatch(/^vtk_[0-9A-Za-z]{49}$/)
      await expect(reveal.getByTestId('api-key-usage')).toContainText('Authorization: Bearer vtk_…')
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      await reveal.getByTestId('api-key-done').click()
      await expect(page.getByTestId('api-key-close-confirm')).toContainText(k(l, 'reveal.confirmBody'))
      await page.getByTestId('api-key-close-anyway').click()
      await expect(page.getByText(secret)).toHaveCount(0) // gone with the dialog

      const row = page.getByTestId('api-key-row').filter({ hasText: name })
      await expect(row).toContainText(secret.slice(0, 8))
      await expect(row).toContainText(k(l, 'scope.read'))

      // A clean client — no cookie, no CSRF token: the key alone.
      const api = await request.newContext({ baseURL, ignoreHTTPSErrors: true })
      try {
        const auth = { Authorization: `Bearer ${secret}` }
        expect((await api.get(`/api/v1/w/${ws.slug}/projects`, { headers: auth })).status()).toBe(200)
        const write = await api.post(`/api/v1/w/${ws.slug}/tasks`, { headers: { ...auth, 'Idempotency-Key': crypto.randomUUID() }, data: { title: 'No' } })
        expect(write.status()).toBe(403)
        expect((await write.json()).code).toBe('api_token_read_only')
        expect((await api.get(`/api/v1/w/${ws.slug}/api-tokens`, { headers: auth })).status()).toBe(404) // never key management

        // The usage example's own call: the workspace's task list, with the key alone.
        const tasks = await api.get(`/api/v1/w/${ws.slug}/tasks?limit=5`, { headers: auth })
        expect(tasks.status()).toBe(200)
        expect(Array.isArray((await tasks.json()).data)).toBe(true)

        // Revoke: at once, no confirm dialog (rule 4), a 10 s Undo toast.
        await row.getByTestId('api-key-revoke').click()
        await expect(page.getByRole('dialog')).toHaveCount(0)
        await expect(row).toHaveAttribute('data-status', 'revoked')
        await expect(page.locator('.vt-toast').filter({ hasText: k(l, 'revoked.title') })).toBeVisible()
        const gone = await api.get(`/api/v1/w/${ws.slug}/projects`, { headers: auth })
        expect(gone.status()).toBe(401)
        expect((await gone.json()).code).toBe('api_token_invalid')
      } finally {
        await api.dispose()
      }
    })

    test('a refused revoke jumps back with an error toast; the page and the create dialog pass the WCAG audit', async ({ page }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      const made = await call<{ data: { id: string; name: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/api-tokens`, { name: unique('E2E refused'), scope: 'read' })
      expect(made.status).toBe(201)
      await page.goto(`/w/${ws.slug}/settings/api-keys`)
      const row = page.getByTestId('api-key-row').filter({ hasText: made.json.data.name })
      await expect(row).toHaveAttribute('data-status', 'active')

      const found: string[] = []
      const check = async (name: string) => {
        await page.mouse.move(0, 0)
        await page.waitForTimeout(300)
        for (const v of await audit(page)) {
          // H34: the design package's own pairs (white on accent; text/tertiary inside its components).
          const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
          if (v.rule === 'color-contrast' && designPair) continue
          found.push(`${name}: [${v.rule}] ${v.target} — ${v.detail}`)
        }
      }
      await check('list')

      await refuseNext(page, 'DELETE', /\/api-tokens\//)
      await row.getByTestId('api-key-revoke').click()
      await expect(errorToast(page)).toContainText(k(l, 'revokeFailed'))
      await expect(row).toHaveAttribute('data-status', 'active')

      await page.getByTestId('api-key-new').first().click()
      await expect(page.getByRole('dialog', { name: k(l, 'dialog.title') })).toBeVisible()
      await check('create')
      await page.keyboard.press('Escape')

      // Clean up: the key made for this flow is revoked (it stays listed, dimmed, for 30 days).
      expect((await call(page, 'DELETE', `/api/v1/w/${ws.slug}/api-tokens/${made.json.data.id}`)).status).toBe(200)
      expect(found).toEqual([])
    })
  })
}
