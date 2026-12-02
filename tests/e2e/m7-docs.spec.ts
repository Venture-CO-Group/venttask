import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, LOCALES, msg, msgIn, newProject, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.2 — doc extras (Figma 167:26654 + dev notes; 157:26454, 157:26298, 137:18054, 152:25696) in en,
 * hu, de, ru and es, on a desktop (1440×900) and a phone (390×844): "From template" on the empty
 * project (built-in templates, preview, a new page v1), Save as template (project scope), the
 * template ··· Delete with Undo, the toolbar's Image and Attach (presigned upload; ventSec is a Null
 * driver locally, so a file stays "Checking the file…" and never opens — rule 9), a blocked type's
 * 422 toast, the opened doc in My Day's Jump back in and ⌘K Recent; the WCAG audit on the new screens
 * in both themes. Screenshots: test-results/m7-docs/.
 */
test.use({ actionTimeout: 10_000 })

const md = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('msgdocs', l, key, values)
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64')

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m7-docs/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

async function choose(page: Page, button: string, file: { name: string; mimeType: string; buffer: Buffer }) {
  const chooser = page.waitForEvent('filechooser')
  await page.getByTestId(button).click()
  await (await chooser).setFiles(file)
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.2 docs (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('templates: from template, save as template, delete with Undo; images and attachments; the doc in Jump back in and ⌘K', async ({ page, isMobile }) => {
      test.setTimeout(120_000)
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Docs'))
      await page.goto(`/w/${ws.slug}/p/${project.id}/docs`)

      // Figma 157:26454 + 167:26654 dev note 1: the empty project's "From template" → the picker.
      await page.getByTestId('docs-from-template').click()
      const picker = page.getByTestId('doc-template-picker')
      await expect(picker.getByTestId('doc-template-item')).toHaveText(['meeting_notes', 'project_brief', 'retro', 'spec'].map((k) => md(l, `doctemplates.name.${k}`)))
      await expect(picker.getByTestId('doc-template-preview')).toContainText(md(l, 'doctemplates.blocks.attendees'))
      await expect(picker.getByTestId('doc-template-empty')).toContainText(md(l, 'templates.emptySaved'))
      await shot(page, 'picker', l, isMobile)
      const retro = md(l, 'doctemplates.name.retro')
      await picker.getByTestId('doc-template-item').filter({ hasText: retro }).click()
      await expect(picker.getByTestId('doc-template-preview')).toContainText(md(l, 'doctemplates.blocks.wentWell'))
      await picker.getByTestId('doc-template-use').click()
      await expect(page.getByTestId('doc-title')).toHaveValue(retro)
      await expect(page.getByRole('textbox', { name: msg(l, 'docs.page.bodyLabel') }).locator('h2').first()).toHaveText(md(l, 'doctemplates.blocks.wentWell'))

      // Dev note 2: ··· → Save as template… (the e2e account owns the workspace: both scopes open).
      await page.getByRole('button', { name: msg(l, 'docs.tree.actions', { title: retro }) }).click()
      await page.getByRole('menuitem', { name: md(l, 'templates.save') }).click()
      const dialog = page.getByTestId('doc-save-template')
      await expect(dialog).toContainText(md(l, 'templates.filesNote'))
      await expect(dialog.getByTestId('doc-save-template-workspace')).toBeEnabled()
      await dialog.locator('input#doc-template-name').fill('')
      await dialog.getByTestId('doc-save-template-submit').click()
      await expect(dialog).toContainText(md(l, 'templates.nameError'))
      await shot(page, 'save-template', l, isMobile)
      const name = unique('Kickoff').slice(0, 40)
      await dialog.locator('input#doc-template-name').fill(name)
      await dialog.getByTestId('doc-save-template-submit').click()
      await expect(page.locator('.vt-toast').filter({ hasText: md(l, 'templates.saved') })).toBeVisible()

      // "New page ▾" → New page from template: this project's group has it; ··· Delete → Undo.
      await page.getByTestId('doc-add-menu').click()
      await page.getByRole('menuitem', { name: md(l, 'templates.newFromTemplate') }).click()
      const mine = picker.getByTestId('doc-template-item').filter({ hasText: name })
      await expect(mine).toBeVisible()
      await shot(page, 'picker-saved', l, isMobile)
      await picker.locator('.tp__row').filter({ hasText: name }).getByTestId('doc-template-more').click()
      await page.getByRole('menuitem', { name: md(l, 'templates.delete') }).click()
      await expect(mine).toHaveCount(0)
      await page.locator('.vt-toast').filter({ hasText: md(l, 'templates.deleted') }).getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(mine).toBeVisible()
      await picker.getByRole('button', { name: msg(l, 'collab.comment.cancel') }).click()

      // Dev notes 3–4: Image and Attach — the node goes in at once, then waits for ventSec.
      await page.getByRole('textbox', { name: msg(l, 'docs.page.bodyLabel') }).click()
      await choose(page, 'doc-insert-image', { name: 'hero.png', mimeType: 'image/png', buffer: PNG })
      const image = page.getByTestId('doc-image').first()
      await expect(image).toHaveAttribute('data-state', 'scanning', { timeout: 20_000 })
      await expect(image).toContainText(md(l, 'docfiles.scanning'))
      await choose(page, 'doc-attach-file', { name: 'brief-v3.txt', mimeType: 'text/plain', buffer: Buffer.from('the signed brief') })
      const chip = page.getByTestId('doc-attachment').first()
      await expect(chip).toContainText('brief-v3.txt', { timeout: 20_000 })
      await expect(chip).toContainText(md(l, 'docfiles.scanning'))
      await expect(chip.getByTestId('doc-attachment-download')).toHaveCount(0) // not before clean (rule 9)
      await page.getByTestId('doc-image-alt').fill('Homepage hero')
      await page.getByTestId('doc-save').click()
      await expect(page.locator('.vt-toast').filter({ hasText: msg(l, 'docs.toast.saved') })).toBeVisible()
      await shot(page, 'files', l, isMobile)
      // A blocked type: 422, its own toast, no node.
      await choose(page, 'doc-attach-file', { name: 'setup.exe', mimeType: 'application/octet-stream', buffer: Buffer.from('MZ') })
      await expect(errorToast(page).filter({ hasText: md(l, 'docfiles.blockedType') })).toBeVisible()
      await expect(page.getByTestId('doc-attachment')).toHaveCount(1)

      // The saved page keeps only file ids; after a reload the nodes come back in their state.
      const docId = new URL(page.url()).searchParams.get('doc')!
      const saved = (await call<{ data: { body: { content: { type: string; attrs?: Record<string, string> }[] } } }>(page, 'GET', `/api/v1/w/${ws.slug}/docs/${docId}`)).json.data.body
      const files = saved.content.filter((n) => n.type === 'image' || n.type === 'fileAttachment')
      expect(files.map((n) => Object.keys(n.attrs ?? {}).sort())).toEqual([['alt', 'file'], ['file']])
      expect(JSON.stringify(saved)).not.toContain('http')
      await page.reload()
      await expect(page.getByTestId('doc-image')).toHaveAttribute('data-state', 'scanning')

      // Dev note 5: the opened doc in Jump back in and ⌘K Recent.
      await page.goto(`/w/${ws.slug}`)
      const jump = page.getByTestId('jump-back')
      await expect(jump.locator(`[data-recent="doc:${docId}"]`)).toContainText(msg(l, 'search.recent.docProject', { project: project.name }))
      if (!isMobile) {
        await page.keyboard.press('ControlOrMeta+k')
        const row = page.getByRole('option').filter({ hasText: retro }).first()
        await expect(row).toContainText(project.name)
        await shot(page, 'recent', l, isMobile)
        await row.click()
        await expect(page).toHaveURL(new RegExp(`/p/${project.id}/docs\\?doc=${docId}`))
      }
    })

    test('the new doc screens pass the WCAG audit in both themes', async ({ page, isMobile }) => {
      test.setTimeout(120_000)
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Audit'))
      const found: string[] = []
      try {
        for (const theme of ['dark', 'light'] as const) {
          expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
          const check = async (name: string) => {
            // A success toast over the page (the design package's close button) is not this screen.
            for (const close of await page.locator('.vt-toast__close').all()) await close.click().catch(() => undefined)
            await page.mouse.move(0, 0)
            await page.waitForTimeout(400)
            for (const v of await audit(page)) {
              const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
              if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
              found.push(`${theme} ${name}: [${v.rule}] ${v.target} — ${v.detail}`)
            }
            await shot(page, `audit-${name}`, l, isMobile, theme)
          }
          await page.goto(`/w/${ws.slug}/p/${project.id}/docs`)
          // The first round meets the empty project; the second, the tree's "New page ▾".
          await expect(page.getByTestId('docs-from-template').or(page.getByTestId('doc-add-menu'))).toBeVisible()
          if (theme === 'dark') await page.getByTestId('docs-from-template').click()
          else {
            // The first page opens on its own (a phone scrolls to it): only then the menu, so nothing closes it.
            await expect(page.getByTestId('doc-title')).toBeVisible()
            await page.waitForTimeout(400)
            await page.getByTestId('doc-add-menu').click()
            await page.getByRole('menuitem', { name: md(l, 'templates.newFromTemplate') }).click()
          }
          await expect(page.getByTestId('doc-template-preview')).toContainText(md(l, 'doctemplates.blocks.attendees'))
          await check('picker')
          await page.getByTestId('doc-template-use').click()
          await expect(page.getByTestId('doc-title')).toBeVisible()
          const title = await page.getByTestId('doc-title').inputValue()
          await page.getByRole('textbox', { name: msg(l, 'docs.page.bodyLabel') }).click()
          await choose(page, 'doc-attach-file', { name: 'brief.txt', mimeType: 'text/plain', buffer: Buffer.from('brief') })
          await choose(page, 'doc-insert-image', { name: 'hero.png', mimeType: 'image/png', buffer: PNG })
          await expect(page.getByTestId('doc-image')).toHaveAttribute('data-state', 'scanning', { timeout: 20_000 })
          await check('files')
          await page.getByRole('button', { name: msg(l, 'docs.tree.actions', { title }) }).first().click()
          await page.getByRole('menuitem', { name: md(l, 'templates.save') }).click()
          await expect(page.getByTestId('doc-save-template')).toBeVisible()
          await check('save-template')
          await page.keyboard.press('Escape')
        }
      } finally {
        await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
      }
      expect(found).toEqual([])
    })
  })
}
