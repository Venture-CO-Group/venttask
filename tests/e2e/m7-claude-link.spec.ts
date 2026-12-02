import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, LOCALES, msg, msgIn, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.14 — a Claude project linked to a project and a task (Figma 167:26650 + dev notes 1–4; owner
 * decision: link only) in en, hu, de, ru and es, on a desktop (1440×900) and a phone (390×844),
 * against the real server:
 *  - the project header: ··· → "Link Claude project…", the dialog (a wrong address keeps "Link
 *    project" disabled with the inline message), the chip and its menu (Open in Claude in a new tab,
 *    Copy ventTask link, Edit link…, Unlink with Undo — no confirmation);
 *  - the task panel: the ghost "Link Claude project" button, a refused save steps back with Retry,
 *    and the read-only view (the chip is a plain new-tab link with the lock note, no menu);
 *  - nothing is ever requested from claude.ai (every request there is recorded and aborted);
 *  - the WCAG audit on both themes. The server rules (URL, RLS, roles, Undo, erasure) are Pest's.
 * Screenshots: test-results/m7-claude-link/.
 */
test.use({ actionTimeout: 10_000 })

const URL_A = 'https://claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10'
const URL_B = 'https://claude.ai/project/11111111-2222-4333-8444-555555555555'
const cl = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('claudelink', l, key, values)

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(300)
  await page.screenshot({ path: `test-results/m7-claude-link/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png` })
}

/** Records (and aborts) anything bound for Claude: the feature must never reach out. */
async function watchClaude(page: Page): Promise<string[]> {
  const seen: string[] = []
  await page.route(/^https?:\/\/([^/]*\.)?claude\.ai\//, async (route) => {
    seen.push(route.request().url())
    await route.abort()
  })
  return seen
}

async function fillDialog(page: Page, l: Locale, url: string, label: string) {
  const dialog = page.getByTestId('claude-link-dialog')
  await expect(dialog).toBeVisible()
  const input = page.getByTestId('claude-link-url').locator('input').or(page.locator('input[data-testid="claude-link-url"]')).first()
  await input.fill('https://example.com/project/123')
  await expect(page.getByText(cl(l, 'dialog.invalid'))).toBeVisible()
  await expect(page.getByTestId('claude-link-save')).toBeDisabled()
  await input.fill(url)
  await expect(page.getByTestId('claude-link-save')).toBeEnabled()
  const labelInput = page.getByTestId('claude-link-label').locator('input').or(page.locator('input[data-testid="claude-link-label"]')).first()
  await labelInput.fill(label)
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.14 Claude project link (${locale})`, () => {
    let slug = ''
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
      slug = (await workspace(page)).slug
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('project header: link from ···, the chip menu, edit, unlink with Undo — no call to Claude', async ({ page, isMobile }) => {
      const seen = await watchClaude(page)
      const project = await newProject(page, slug, unique('Relaunch'))
      const loaded = page.waitForResponse((r) => r.url().endsWith(`/projects/${project.id}/claude-link`) && r.request().method() === 'GET')
      await page.goto(`/w/${slug}/p/${project.id}`)
      await loaded

      await page.getByTestId('project-header-menu').click()
      await page.getByTestId('header-menu-claude').click()
      await fillDialog(page, l, URL_A, 'Launch research')
      await shot(page, 'dialog', l, isMobile)
      await page.getByTestId('claude-link-save').click()

      const chip = page.getByTestId('claude-link-chip')
      await expect(chip).toHaveText(cl(l, 'chip', { label: 'Launch research' }))
      await expect.poll(async () => (await call<{ data: { url: string } | null }>(page, 'GET', `/api/v1/w/${slug}/projects/${project.id}/claude-link`)).json.data?.url).toBe(URL_A)
      await shot(page, 'header-chip', l, isMobile)

      // The menu: Open in Claude opens a new tab without the opener; nothing is fetched by us.
      await chip.click()
      await expect(page.getByTestId('claude-link-open')).toBeVisible()
      await expect(page.getByTestId('claude-link-copy-menu')).toBeVisible()
      await expect(page.getByTestId('claude-link-edit')).toBeVisible()
      await expect(page.getByTestId('claude-link-unlink')).toBeVisible()
      await shot(page, 'header-menu', l, isMobile)
      // window.open is recorded here (no real tab to claude.ai from a test run).
      await page.evaluate(() => {
        const w = window as unknown as { __opened: unknown[][]; open: (...args: unknown[]) => null }
        w.__opened = []
        w.open = (...args: unknown[]) => (w.__opened.push(args), null)
      })
      await page.getByTestId('claude-link-open').click()
      expect(await page.evaluate(() => (window as unknown as { __opened: unknown[][] }).__opened)).toEqual([[URL_A, '_blank', 'noopener,noreferrer']])

      // Edit link…: the dialog comes back with the address; a new label is saved in place.
      await chip.click()
      await page.getByTestId('claude-link-edit').click()
      const labelInput = page.getByTestId('claude-link-label').locator('input').or(page.locator('input[data-testid="claude-link-label"]')).first()
      await labelInput.fill('Research v2')
      await page.getByTestId('claude-link-save').click()
      await expect(chip).toHaveText(cl(l, 'chip', { label: 'Research v2' }))

      // Unlink: at once, Undo in the toast (rule 4: no confirmation), Undo brings it back.
      await chip.click()
      await page.getByTestId('claude-link-unlink').click()
      await expect(page.getByTestId('claude-link-chip')).toHaveCount(0)
      const toast = page.locator('.vt-toast').filter({ hasText: cl(l, 'unlinked') })
      await expect(toast).toContainText(cl(l, 'unlinkedProject', { label: 'Research v2' }))
      await shot(page, 'unlink-undo', l, isMobile)
      await toast.getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.getByTestId('claude-link-chip')).toHaveText(cl(l, 'chip', { label: 'Research v2' }))

      expect(seen).toEqual([])
    })

    test('task panel: the ghost button, a refused save steps back with Retry, the read-only chip', async ({ page, isMobile }) => {
      const seen = await watchClaude(page)
      const project = await newProject(page, slug, unique('Landing'))
      const task = await newTask(page, slug, { title: unique('Translate landing'), project_id: project.id })
      await page.goto(`/w/${slug}/p/${project.id}?task=${task.id}`)
      const panel = page.locator('.panel[role="dialog"]')
      await expect(panel).toBeVisible()

      await expect(panel.getByTestId('claude-link-add')).toHaveText(cl(l, 'link'))
      await shot(page, 'panel-empty', l, isMobile)

      // A refused save: the chip shows at once, then steps back with "Couldn't save the link" + Retry.
      await refuseNext(page, 'PUT', /\/claude-link$/)
      await panel.getByTestId('claude-link-add').click()
      await fillDialog(page, l, URL_B, 'DE copy prompts')
      await page.getByTestId('claude-link-save').click()
      await expect(errorToast(page)).toContainText(cl(l, 'saveFailed'))
      await expect(panel.getByTestId('claude-link-chip')).toHaveCount(0)
      await shot(page, 'panel-save-failed', l, isMobile)
      await errorToast(page).getByRole('button', { name: msg(l, 'actions.retry') }).click()
      await expect(panel.getByTestId('claude-link-chip')).toHaveText(cl(l, 'chip', { label: 'DE copy prompts' }))
      await expect.poll(async () => (await call<{ data: { label: string } | null }>(page, 'GET', `/api/v1/w/${slug}/tasks/${task.id}/claude-link`)).json.data?.label).toBe('DE copy prompts')
      await shot(page, 'panel-chip', l, isMobile)

      // A read-only member (the server's answer, as a viewer gets it): a plain new-tab link, the lock note, no menu.
      await page.route(new RegExp(`/api/v1/w/${slug}/tasks/${task.id}/claude-link$`), async (route) => {
        if (route.request().method() !== 'GET') return route.fallback()
        const real = await route.fetch()
        const json = (await real.json()) as Record<string, unknown>
        await route.fulfill({ response: real, json: { ...json, meta: { can_edit: false } } })
      })
      await page.reload()
      const link = page.locator('.panel[role="dialog"]').locator('a[data-testid="claude-link-chip"]')
      await expect(link).toHaveAttribute('href', URL_B)
      await expect(link).toHaveAttribute('target', '_blank')
      await expect(link).toHaveAttribute('rel', 'noopener noreferrer')
      await expect(page.getByTestId('claude-link-readonly')).toHaveText(cl(l, 'readOnly'))
      await expect(page.getByTestId('claude-link-add')).toHaveCount(0)
      await shot(page, 'panel-readonly', l, isMobile)

      expect(seen).toEqual([])
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`Claude link screens pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(120_000)
        await watchClaude(page)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const found: string[] = []
          const check = async (name: string) => {
            await page.mouse.move(0, 0)
            await page.waitForTimeout(400)
            for (const v of await audit(page)) {
              const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
              if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
              // Not this package's: the assignee field's empty "Unassigned" (M7.2a) — reported, out of scope here.
              if (v.rule === 'color-contrast' && v.target.startsWith('span.af__summary.is-empty')) continue
              found.push(`${name}: [${v.rule}] ${v.target} — ${v.detail}`)
            }
            await shot(page, `audit-${name}`, l, isMobile, theme)
          }
          // The header chip (the panel closed: the non-modal panel overlays the title row, whatever is under it).
          const linked = await newProject(page, slug, unique('Audit'))
          expect((await call(page, 'PUT', `/api/v1/w/${slug}/projects/${linked.id}/claude-link`, { url: URL_A, label: 'Launch research' })).status).toBe(201)
          await page.goto(`/w/${slug}/p/${linked.id}`)
          await expect(page.getByTestId('claude-link-chip')).toBeVisible()
          await check('header-chip')
          // The panel's chip and its empty entry.
          const project = await newProject(page, slug, unique('Audit'))
          const task = await newTask(page, slug, { title: unique('Audit task'), project_id: project.id })
          const other = await newTask(page, slug, { title: unique('Audit linked'), project_id: project.id })
          expect((await call(page, 'PUT', `/api/v1/w/${slug}/tasks/${other.id}/claude-link`, { url: URL_B, label: 'DE copy prompts' })).status).toBe(201)
          await page.goto(`/w/${slug}/p/${project.id}?task=${other.id}`)
          await expect(page.locator('.panel[role="dialog"]').getByTestId('claude-link-chip')).toBeVisible()
          await check('panel-chip')
          await page.goto(`/w/${slug}/p/${project.id}?task=${task.id}`)
          await expect(page.locator('.panel[role="dialog"]').getByTestId('claude-link-add')).toBeVisible()
          await check('panel-empty')
          await page.locator('.panel[role="dialog"]').getByTestId('claude-link-add').click()
          await fillDialog(page, l, URL_B, 'Prompts')
          await page.getByTestId('claude-link-url').locator('input').or(page.locator('input[data-testid="claude-link-url"]')).first().fill('https://example.com/x')
          await check('dialog-invalid')
          expect(found).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
