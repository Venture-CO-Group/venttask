import { existsSync, readFileSync } from 'node:fs'
import { expect, test as setup } from '@playwright/test'

/**
 * Signs the end-to-end account in through ventSSO once and saves the session for the other
 * projects (HUMAN-QUEUE H2a). The account and its password live in .env.e2e (not in git) or in
 * E2E_SSO_EMAIL / E2E_SSO_PASSWORD. First sign-in: ventCookie banner, then ventSSO's documents.
 */
export const STORAGE = 'tests/e2e/.auth/user.json'

function credentials(): { email: string; password: string } {
  const file = existsSync('.env.e2e') ? readFileSync('.env.e2e', 'utf8') : ''
  const read = (key: string) =>
    process.env[key] ?? file.split('\n').find((line) => line.startsWith(`${key}=`))?.slice(key.length + 1)
  const email = read('E2E_SSO_EMAIL')
  const password = read('E2E_SSO_PASSWORD')
  if (!email || !password) throw new Error('E2E_SSO_EMAIL / E2E_SSO_PASSWORD are not set (.env.e2e).')
  return { email, password }
}

setup('sign in through ventSSO', async ({ page }) => {
  const { email, password } = credentials()
  await page.goto('/auth/redirect')
  await expect(page).toHaveURL(/sso\.ventureco\.app\/login/)

  // ventCookie banner: decline everything optional (its labels follow the visitor's language).
  await page.getByRole('button', { name: /reject all|mindet elutasítom|alle ablehnen/i }).click({ timeout: 5000 }).catch(() => undefined)
  await page.locator('#email').fill(email)
  await page.locator('#password').fill(password)
  await page.getByRole('button', { name: 'Continue' }).click()

  // Updated legal documents: tick each, then accept.
  if (page.url().includes('/privacy')) {
    for (const box of await page.locator('input[type="checkbox"][name^="accept["]').all()) await box.check()
    await page.getByRole('button', { name: 'I accept' }).click()
  }
  // Consent to share the profile with ventTask (first time only): Allow, then back to the app.
  const allow = page.getByRole('button', { name: 'Allow', exact: true })
  const app = process.env.E2E_BASE_URL ?? 'https://localhost:8443'
  for (let waited = 0; !page.url().startsWith(app); waited += 500) {
    if (waited > 30_000) throw new Error(`Sign-in did not come back to ventTask (stuck at ${new URL(page.url()).pathname}).`)
    // Once: a second click would post a used authorization request (ventSSO answers 403).
    if (await allow.isVisible().catch(() => false)) {
      await allow.click()
      await page.waitForURL((url) => url.href.startsWith(app), { timeout: 30_000 }).catch(() => undefined)
    }
    await page.waitForTimeout(500)
  }
  await page.waitForLoadState('networkidle')
  await expect(page).not.toHaveURL(/\/auth\//)
  await page.context().storageState({ path: STORAGE })
})
