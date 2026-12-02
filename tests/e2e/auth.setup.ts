import { existsSync, readFileSync } from 'node:fs'
import { expect, test as setup, type Page } from '@playwright/test'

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

/** Neutral values for the profile fields ventSSO may ask for, matched by the field's label. */
const DETAILS: [RegExp, string][] = [
  [/time ?zone|időzóna|zeitzone|часовой|zona horaria/i, 'Europe/Budapest'],
  [/display name|megjelenített|anzeigename|отображаемое|nombre visible/i, 'E2E Tester'],
  [/job title|beosztás|position|jobtitel|должность|cargo/i, 'QA'],
  [/department|részleg|abteilung|отдел|departamento/i, 'Testing'],
]

/**
 * ventSSO v1.12's "A few more details" step (sso.ventureco.app/authorize/complete): fills the empty
 * fields with neutral test values and continues. False when the step is not on screen (the usual case
 * once the account has them).
 */
async function completeProfile(page: Page): Promise<boolean> {
  if (!/sso\.ventureco\.app\/authorize\/complete/.test(page.url())) return false
  const form = page.locator('form').filter({ has: page.locator('input') }).first()
  if (!(await form.isVisible().catch(() => false))) return false
  await page.getByRole('button', { name: /reject all|mindet elutasítom|alle ablehnen/i }).click({ timeout: 1000 }).catch(() => undefined)
  for (const box of await form.getByRole('textbox').all()) {
    if (!(await box.isVisible()) || (await box.inputValue()) !== '') continue
    const label = (await box.evaluate((el) => (el as HTMLInputElement).labels?.[0]?.textContent ?? el.getAttribute('aria-label') ?? el.getAttribute('name') ?? '')).trim()
    await box.fill(DETAILS.find(([pattern]) => pattern.test(label))?.[1] ?? 'E2E')
  }
  await form.getByRole('button').last().click()
  await page.waitForLoadState('load').catch(() => undefined)

  return true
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
  let detailsSent = false
  for (let waited = 0; !page.url().startsWith(app); waited += 500) {
    if (waited > 30_000) throw new Error(`Sign-in did not come back to ventTask (stuck at ${new URL(page.url()).pathname}).`)
    // ventSSO v1.12: "A few more details" the client asks for (time zone, display name, job title,
    // department) — once, and only when the step is shown: empty fields get neutral test values.
    if (!detailsSent && (await completeProfile(page))) detailsSent = true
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
