import { expect, test } from '@playwright/test'
import { call, LOCALES, msg, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.12 (spec 5.1, 18; Figma 116:8766 Danger zone) in en, hu, de, ru and es: the owner deletes the
 * workspace through the confirmation dialog (typing its name), lands on Deleted workspaces, where
 * the workspace can be exported or restored for 30 days — and restores it, so the reused workspace
 * is back for the other flows. An admin does not see the Danger zone at all (the server refuses
 * them too: RoleMatrixTest / WorkspaceDeletionTest).
 */
for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`workspace delete (${locale})`, () => {
    let deleted: string | null = null
    test.beforeEach(async ({ page }) => {
      await page.goto('/me/workspaces')
      await useLocale(page, l)
    })
    // Whatever happened, the shared e2e workspace comes back.
    test.afterEach(async ({ page }) => {
      if (deleted) await call(page, 'POST', `/api/v1/me/deleted-workspaces/${deleted}/restore`).catch(() => undefined)
      deleted = null
    })

    test('the owner deletes it through the dialog, then restores it from Deleted workspaces', async ({ page }) => {
      const ws = await workspace(page)
      const { json } = await call<{ workspaces: { id: string; slug: string }[] }>(page, 'GET', '/me/workspaces')
      const id = json.workspaces.find((w) => w.slug === ws.slug)!.id

      await page.goto(`/w/${ws.slug}/settings/general`)
      const zone = page.getByTestId('danger-zone')
      await expect(zone).toContainText(msg(l, 'workspaceGeneral.danger.text', { days: 30 }))
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true) // no sideways scroll
      await zone.getByRole('button', { name: msg(l, 'workspaceGeneral.danger.delete') }).click()

      const dialog = page.getByRole('dialog', { name: msg(l, 'workspaceGeneral.dialog.title', { name: ws.name }) })
      await expect(dialog).toContainText(msg(l, 'workspaceGeneral.dialog.access'))
      await expect(dialog).toContainText(msg(l, 'workspaceGeneral.dialog.erase', { days: 30 }))
      const submit = dialog.getByRole('button', { name: msg(l, 'workspaceGeneral.dialog.submit') })
      await expect(submit).toBeDisabled()
      const name = dialog.getByRole('textbox', { name: msg(l, 'workspaceGeneral.dialog.input') })
      await name.fill(`${ws.name}?`)
      await expect(submit).toBeDisabled()
      await name.fill(ws.name)
      deleted = id
      await submit.click()

      await expect(page).toHaveURL(/\/me\/deleted-workspaces$/)
      const row = page.getByTestId('deleted-workspace').filter({ hasText: ws.name })
      await expect(row).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      // Gone for everyone, the owner too: 404 on its pages and API, out of the switcher's list.
      expect((await call(page, 'GET', `/api/v1/w/${ws.slug}/projects`)).status).toBe(404)
      expect((await call<{ workspaces: { slug: string }[] }>(page, 'GET', '/me/workspaces')).json.workspaces.map((w) => w.slug)).not.toContain(ws.slug)

      await row.getByRole('button', { name: msg(l, 'deletedWorkspaces.restore') }).click()
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}`))
      deleted = null
      expect((await call(page, 'GET', `/api/v1/w/${ws.slug}/projects`)).status).toBe(200)
    })

    test('an admin does not see the Danger zone', async ({ page }) => {
      const ws = await workspace(page)
      // The page as an admin gets it (the role arrives with the page; the server refuses an admin's delete).
      await page.route(`**/w/${ws.slug}/settings/general`, async (route) => {
        const response = await route.fetch()
        const body = (await response.text()).replace(/(&quot;|")role(&quot;|"):(&quot;|")owner/g, '$1role$2:$3admin')
        await route.fulfill({ response, body })
      })
      await page.goto(`/w/${ws.slug}/settings/general`)
      await expect(page.getByRole('heading', { name: msg(l, 'workspaceGeneral.title') })).toBeVisible()
      await expect(page.getByText(msg(l, 'workspaceGeneral.subtitle', { name: ws.name }))).toBeVisible()
      await expect(page.getByTestId('danger-zone')).toHaveCount(0)
      await expect(page.getByRole('button', { name: msg(l, 'workspaceGeneral.danger.delete') })).toHaveCount(0)
    })
  })
}
