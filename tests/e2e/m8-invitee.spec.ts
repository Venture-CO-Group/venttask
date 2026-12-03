import { expect, test } from '@playwright/test'
import { call, LOCALES, msg, useLocale, workspace, type Locale } from './support/app'

/**
 * M8.0 (invited onboarding) in en, hu, de, ru and es: a signed-out invitee opens the invite link and
 * sees the workspace and one button to sign in (or sign up) — it leads to /auth/redirect, and from
 * there to ventSSO with the hint (login_hint, prompt) the app passes on. A link that does not work
 * tells nothing. The token of an e-mail invitation never leaves the e-mail, so the hinted button is
 * covered by Pest (InviteeOnboardingTest); here the hint is checked on /auth/redirect itself.
 * Real ventSSO is not driven past its authorize address.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`invited onboarding (${locale})`, () => {
    test('signed out: the invite page, its sign-in button, and the hint on the way to ventSSO', async ({ page, browser, baseURL }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
      const ws = await workspace(page)
      const link = await call<{ data: { url: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/invite-link`, { allowed_domain: null })
      expect(link.status, JSON.stringify(link.json)).toBeLessThan(400)
      const path = new URL(link.json.data.url).pathname

      const guest = await browser.newContext({ storageState: { cookies: [], origins: [] }, locale: l, ignoreHTTPSErrors: true, baseURL })
      try {
        const visitor = await guest.newPage()
        const response = await visitor.goto(path)
        expect(response?.headers()['x-robots-tag']).toContain('noindex')
        await expect(visitor.getByRole('heading', { name: msg(l, 'invite.join', { workspace: ws.name }) })).toBeVisible()
        const button = visitor.getByTestId('invite-sign-in')
        await expect(button).toHaveText(msg(l, 'invite.public.signIn'))
        expect(await button.getAttribute('href')).toBe('/auth/redirect')
        expect(await visitor.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

        // A link that does not work: no workspace, no address, just "sign in".
        await visitor.goto(`/invite/${'Z'.repeat(48)}`)
        await expect(visitor.getByRole('heading', { name: msg(l, 'invite.public.invalidTitle') })).toBeVisible()
        await expect(visitor.getByText(ws.name)).toHaveCount(0)

        // /auth/redirect passes a valid hint on to ventSSO's authorize address.
        const redirect = await guest.request.get('/auth/redirect?login_hint=invitee%40example.test&prompt=select_account', { maxRedirects: 0 })
        expect(redirect.status()).toBe(302)
        const authorize = new URL(redirect.headers()['location'] ?? '')
        expect(authorize.pathname).toBe('/oauth/authorize')
        expect(authorize.searchParams.get('login_hint')).toBe('invitee@example.test')
        expect(authorize.searchParams.get('prompt')).toBe('select_account')
      } finally {
        await guest.close()
        await call(page, 'DELETE', `/api/v1/w/${ws.slug}/invite-link`)
      }
    })
  })
}
