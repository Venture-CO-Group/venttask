import { expect, test } from '@playwright/test'
import { call, LOCALES, msg, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M3.1 (spec 5.4, Figma 116:6744 / 116:7267 / 116:7630) in en, hu, de, ru and es: the members page,
 * inviting by e-mail (chips, invalid address), the pending list, revoking with Undo, the invite link.
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`members (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })

    test('invite, see it pending, revoke with Undo, turn the invite link on and off', async ({ page }) => {
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}/settings/members`)
      await expect(page.getByRole('heading', { name: msg(l, 'members.title'), level: 2 })).toBeVisible()
      await expect(page.locator('[role="row"][data-sub]').first()).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true) // no sideways scroll

      const email = `${unique('e2e').replace(/[^a-z0-9]/gi, '').toLowerCase()}@example.test`
      await page.getByRole('button', { name: msg(l, 'members.invite.open') }).click()
      const dialog = page.getByRole('dialog')
      const field = dialog.locator('#invite-emails')
      await field.fill('not-an-email')
      await field.press('Enter')
      await expect(dialog.getByRole('alert')).toHaveText(msg(l, 'members.invite.invalid', { email: 'not-an-email' }))
      await dialog.getByRole('button', { name: msg(l, 'members.invite.removeAddress', { email: 'not-an-email' }) }).click()
      await field.fill(email)
      await field.press('Enter')
      await dialog.getByRole('button', { name: msg(l, 'members.invite.send', { count: 1 }) }).click()
      await expect(dialog).toHaveCount(0)

      const row = page.locator('[role="row"]', { hasText: email })
      await expect(row).toBeVisible()
      await row.getByRole('button', { name: msg(l, 'members.invitations.revokeFor', { email }) }).click()
      await expect(row).toHaveCount(0)
      await page.locator('.vt-toast').last().getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.locator('[role="row"]', { hasText: email })).toBeVisible()
      // tidy up: revoke for good
      const id = (await page.evaluate(async (slug) => (await (await fetch(`/api/v1/w/${slug}/members/overview`)).json()).data.invitations, ws.slug) as { id: string; email: string }[]).find((i) => i.email === email)!.id
      await call(page, 'DELETE', `/api/v1/w/${ws.slug}/invitations/${id}`)

      const link = page.getByRole('checkbox', { name: msg(l, 'members.link.title') })
      if (!(await link.isChecked())) await link.check()
      await expect(page.getByRole('textbox', { name: msg(l, 'members.link.title') })).toHaveValue(/\/join\/[A-Za-z0-9]{32}$/)
      await link.uncheck()
      await expect(page.getByRole('textbox', { name: msg(l, 'members.link.title') })).toHaveCount(0)
    })
  })
}
