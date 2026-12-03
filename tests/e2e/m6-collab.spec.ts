import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, LOCALES, msg, msgIn, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.6 part A (spec 23.6) — project Messages (Figma 144:23287) and Docs / wiki (144:23628) in en,
 * hu, de, ru and es, on a desktop (1440×900) and a phone (390×844): posting, replying, reacting,
 * pinning, deleting with Undo, a refused post jumping back; pages in a two-level tree, saving with
 * If-Match, the 409 conflict banner and compare view, the version history with restore and Undo, an
 * embedded task card; the WCAG audit on the new screens in both themes. Screenshots:
 * test-results/m6-collab/.
 * M6.10 part 5 (Figma 157:26107): the empty feed's "Write first message", files on a post (presigned
 * upload, chip, remove with Undo), the post's edit state ("editing", Esc, "(edited)"), the ··· menus
 * of posts and replies (Copy link), the eight-emoji picker; the doc toolbar and "/" menu, the tree's
 * ··· (Rename, Duplicate, Move to…, Delete with confirm), the history dialog with Compare → Restore,
 * the empty docs state.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-collab/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

const words = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })
const md = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('msgdocs', l, key, values)

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.6 part A (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('messages: post, reply, react, pin, delete with Undo; a refused post jumps back', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Messages'))
      await page.goto(`/w/${ws.slug}/p/${project.id}/messages`)
      await expect(page.getByTestId('tab-messages')).toHaveAttribute('aria-current', 'page')
      await expect(page.getByTestId('messages-empty')).toContainText(msg(l, 'messages.empty.title'))
      await expect(page.getByTestId('messages-empty')).toContainText(md(l, 'empty.messages'))
      await shot(page, 'messages-empty', l, isMobile)
      await page.getByTestId('messages-write-first').click()

      // Figma 157:26224: a file picked in the composer shows as a chip, uploads after Post, and lands on the post.
      const text = unique('Client sent the hero photos')
      await page.getByRole('textbox', { name: msg(l, 'messages.composer.label') }).fill(text)
      const file = `${unique('brief')}.txt`
      await page.getByTestId('post-file-input').setInputFiles({ name: file, mimeType: 'text/plain', buffer: Buffer.from('the signed brief') })
      await expect(page.getByTestId('post-composer').getByTestId('post-file')).toContainText(file)
      await page.getByTestId('post-send').click()
      const post = page.getByTestId('feed-post').filter({ hasText: text })
      await expect(post).toBeVisible()
      await expect(post).not.toHaveClass(/is-pending/)
      const chip = post.getByTestId('post-file').filter({ hasText: file })
      await expect(chip).toBeVisible()
      // ventSec is a Null driver locally (H7): the chip says "not scanned yet" and does not open (rule 9).
      await expect(chip).toContainText(md(l, 'files.notScanned', { size: '' }).replace(/^\s*·\s*/, '').trim(), { timeout: 20_000 })
      await expect(chip.getByRole('button').first()).toBeDisabled()
      await shot(page, 'messages-files', l, isMobile)
      await chip.getByTestId('post-file-remove').click()
      await expect(chip).toHaveCount(0)
      await page.locator('.vt-toast').filter({ hasText: msg(l, 'files.toast.removed', { name: file }) }).getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(post.getByTestId('post-file').filter({ hasText: file })).toBeVisible()

      // Figma 157:26112: edit in place — "editing", the hint, Esc cancels; saving marks it "(edited)".
      await post.getByTestId('post-menu').click()
      await expect(page.getByRole('menuitem')).toHaveText([msg(l, 'messages.post.edit'), md(l, 'menu.copyLink'), msg(l, 'messages.post.pin'), msg(l, 'messages.post.delete')])
      await page.getByRole('menuitem', { name: msg(l, 'messages.post.edit') }).click()
      await expect(post.getByTestId('post-editing')).toHaveText(md(l, 'post.editing'))
      await expect(post).toContainText(md(l, 'post.editHint'))
      await shot(page, 'messages-edit', l, isMobile)
      await page.keyboard.press('Escape')
      await expect(post.getByTestId('post-editing')).toHaveCount(0)
      await post.getByTestId('post-menu').click()
      await page.getByRole('menuitem', { name: msg(l, 'messages.post.edit') }).click()
      await post.getByRole('textbox').press('End')
      await page.keyboard.type(' Go-live moves to Dec 19.')
      await post.getByTestId('post-edit-save').click()
      await expect(post.getByTestId('post-edited')).toHaveText(md(l, 'post.edited'))

      // A reply (one level) and a reaction.
      const reply = unique('On it')
      await post.getByTestId('reply-open').click()
      await post.getByRole('textbox').fill(reply)
      await post.getByTestId('reply-send').click()
      await expect(post.getByTestId('post-reply')).toContainText(reply)
      await post.getByTestId('reaction-add').click()
      await expect(page.getByTestId('reaction-picker').getByRole('button')).toHaveCount(8)
      await shot(page, 'messages-picker', l, isMobile)
      await page.getByRole('button', { name: msg(l, 'collab.reaction.react', { emoji: '🔥' }) }).click()
      await expect(post.getByRole('button', { name: msg(l, 'collab.reaction.toggle', { emoji: '🔥', count: 1 }) })).toHaveAttribute('aria-pressed', 'true')
      // The reply's ··· — my own: Edit, Copy link, Delete.
      await post.getByTestId('reply-menu').click()
      await expect(page.getByRole('menuitem')).toHaveText([msg(l, 'messages.post.edit'), md(l, 'menu.copyLink'), msg(l, 'messages.post.delete')])
      await page.keyboard.press('Escape')

      // Pin (the creator is the project's admin).
      await post.getByTestId('post-menu').click()
      await page.getByRole('menuitem', { name: msg(l, 'messages.post.pin') }).click()
      await expect(post.getByTestId('post-pinned')).toHaveText(msg(l, 'messages.post.pinned'))
      await expect(post.getByTestId('post-menu')).toBeVisible()
      await shot(page, 'messages', l, isMobile)

      // Delete → gone at once → Undo brings it back with its reply.
      await post.getByTestId('post-menu').click()
      await page.getByRole('menuitem', { name: msg(l, 'messages.post.delete') }).click()
      await expect(post).toHaveCount(0)
      await page.locator('.vt-toast').filter({ hasText: msg(l, 'messages.toast.deleted') }).getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(post).toBeVisible()
      await expect(post.getByTestId('post-reply')).toContainText(reply)

      // A refused post jumps back with an error toast; what was typed stays (rule 6).
      await refuseNext(page, 'POST', /\/api\/v1\/w\/[^/]+\/projects\/[0-9A-Z]{26}\/posts$/)
      const lost = unique('Refused')
      await page.getByTestId('post-open').click()
      await page.getByRole('textbox', { name: msg(l, 'messages.composer.label') }).fill(lost)
      await page.getByTestId('post-send').click()
      await expect(errorToast(page)).toBeVisible()
      await expect(page.getByTestId('feed-post').filter({ hasText: lost })).toHaveCount(0)
      await expect(page.getByRole('textbox', { name: msg(l, 'messages.composer.label') })).toContainText(lost)
    })

    test('docs: a two-level tree, save with If-Match, the 409 compare view, history with restore and Undo, a task card', async ({ page, isMobile }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Docs'))
      const task = await newTask(page, ws.slug, { title: unique('Check DE / RU length'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/p/${project.id}/docs`)
      // Figma 157:26454: no docs yet — "New page".
      await expect(page.getByTestId('docs-empty')).toContainText(md(l, 'empty.docsTitle'))
      await shot(page, 'docs-empty', l, isMobile)

      // A page and a subpage through the tree.
      await page.getByTestId('docs-new-page').click()
      await expect(page.getByTestId('doc-node')).toHaveCount(1)
      const title = unique('Copy guidelines')
      await page.getByTestId('doc-title').fill(title)
      await page.getByRole('textbox', { name: msg(l, 'docs.page.bodyLabel') }).fill('Max 42 characters in English.')
      await page.getByTestId('doc-save').click()
      await expect(page.getByTestId('doc-meta')).toContainText('v2')
      await expect(page.getByTestId('doc-node').first()).toHaveText(title)
      await page.getByRole('button', { name: msg(l, 'docs.tree.actions', { title }) }).click()
      await expect(page.getByRole('menuitem')).toHaveText([md(l, 'tree.addSub'), md(l, 'tree.rename'), md(l, 'tree.duplicate'), md(l, 'templates.save'), md(l, 'menu.copyLink'), md(l, 'tree.moveTo'), md(l, 'tree.delete')])
      await shot(page, 'docs-tree-menu', l, isMobile)
      await page.getByRole('menuitem', { name: md(l, 'tree.addSub') }).click()
      await expect(page.getByTestId('doc-node')).toHaveCount(2)
      await expect(page.locator('.tree__item.is-child')).toHaveCount(1)

      // Figma 157:26298: the sticky toolbar; "/" on an empty line opens the same blocks.
      await expect(page.getByTestId('doc-toolbar')).toBeVisible()
      await page.getByRole('textbox', { name: msg(l, 'docs.page.bodyLabel') }).click()
      await page.keyboard.type('/')
      await expect(page.getByTestId('doc-slash-menu')).toBeVisible()
      await shot(page, 'docs-slash', l, isMobile)
      await page.getByTestId('doc-slash-menu').getByRole('option', { name: md(l, 'blocks.heading2') }).click()
      await page.keyboard.type('Tone')
      await expect(page.getByRole('textbox', { name: msg(l, 'docs.page.bodyLabel') }).locator('h2')).toHaveText('Tone')
      await expect(page.getByTestId('doc-block-menu')).toContainText(md(l, 'blocks.heading2'))
      await page.getByTestId('doc-save').click()
      await expect(page.getByTestId('doc-meta')).toContainText('v2')

      // Rename the subpage in place, duplicate it, move the copy to the top level (Undo-able toast).
      const sub = unique('DE copy')
      await page.locator('.tree__item.is-child').getByTestId('doc-node-menu').click()
      await page.getByRole('menuitem', { name: md(l, 'tree.rename') }).click()
      await page.getByTestId('doc-rename-input').fill(sub)
      await page.getByTestId('doc-rename-input').press('Enter')
      await expect(page.locator('.tree__item.is-child').getByTestId('doc-node')).toHaveText(sub)
      await page.locator('.tree__item.is-child').getByTestId('doc-node-menu').click()
      await page.getByRole('menuitem', { name: md(l, 'tree.duplicate') }).click()
      const copy = md(l, 'tree.copyOf', { title: sub })
      await expect(page.locator('.tree__item.is-child').getByTestId('doc-node')).toHaveText([sub, copy])
      await page.locator('.tree__item.is-child').filter({ hasText: copy }).getByTestId('doc-node-menu').click()
      await page.getByRole('menuitem', { name: md(l, 'tree.moveTo') }).click()
      await expect(page.getByTestId('doc-move-dialog')).toContainText(md(l, 'move.topLevel'))
      await shot(page, 'docs-move', l, isMobile)
      await page.getByTestId('doc-move-dialog').getByLabel(md(l, 'move.topLevel')).check()
      await page.getByTestId('doc-move-confirm').click()
      await expect(page.locator('.tree__item:not(.is-child)').getByTestId('doc-node').filter({ hasText: copy })).toHaveCount(1)
      await page.locator('.tree__item').filter({ hasText: copy }).getByTestId('doc-node-menu').click()
      await page.getByRole('menuitem', { name: md(l, 'tree.delete') }).click()
      await expect(page.getByTestId('doc-node').filter({ hasText: copy })).toHaveCount(0)

      // Back to the first page; an embedded task card (saved through the API) shows live.
      await page.getByTestId('doc-node').first().click()
      await expect(page.getByTestId('doc-title')).toHaveValue(title)
      const id = new URL(page.url()).searchParams.get('doc')!
      const body = { type: 'doc', content: [{ type: 'heading', attrs: { level: 2 }, content: [{ type: 'text', text: 'Headlines' }] }, words('Max 42 characters in English.').content[0], { type: 'taskCard', attrs: { id: task.id, workspace: (await call<{ workspaces: { id: string; slug: string }[] }>(page, 'GET', '/me/workspaces')).json.workspaces.find((w) => w.slug === ws.slug)!.id } }] }
      expect((await call(page, 'PATCH', `/api/v1/w/${ws.slug}/docs/${id}`, { body }, { 'If-Match': '"2"' })).status).toBe(200)
      await page.reload()
      await expect(page.getByTestId('task-card')).toContainText(task.title)
      await shot(page, 'docs', l, isMobile)

      // Someone else saves meanwhile (v4); my save is 409 → the banner, the compare view, keep mine.
      expect((await call(page, 'PATCH', `/api/v1/w/${ws.slug}/docs/${id}`, { title: `${title} (theirs)` }, { 'If-Match': '"3"' })).status).toBe(200)
      await page.getByRole('textbox', { name: msg(l, 'docs.page.bodyLabel') }).press('End')
      await page.keyboard.type(' Mine.')
      await page.getByTestId('doc-save').click()
      await expect(page.getByTestId('doc-conflict')).toBeVisible()
      await page.getByTestId('doc-compare').click()
      await expect(page.getByTestId('doc-compare-view')).toContainText(`${title} (theirs)`)
      await shot(page, 'docs-compare', l, isMobile)
      await page.getByTestId('doc-keep-mine').click()
      await expect(page.getByTestId('doc-conflict')).toHaveCount(0)
      await expect(page.getByTestId('doc-meta')).toContainText('v5')

      // History (Figma 157:26411): pick version 2 → Compare (157:26481) → Restore it as a new version, then Undo.
      await page.getByTestId('doc-history').click()
      await expect(page.getByTestId('doc-versions')).toBeVisible()
      await page.getByTestId('doc-versions').locator('.history__item').nth(-2).click()
      await shot(page, 'docs-history', l, isMobile)
      await page.getByTestId('doc-version-compare').click()
      await expect(page.getByTestId('doc-compare-view').locator('.cmp__line.is-removed, .cmp__line.is-added').first()).toBeVisible()
      await shot(page, 'docs-version-compare', l, isMobile)
      await page.getByTestId('doc-compare-restore').click()
      await expect(page.getByTestId('doc-meta')).toContainText('v6')
      await expect(page.getByTestId('task-card')).toHaveCount(0)
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect.poll(async () => (await call<{ data: { version: number } }>(page, 'GET', `/api/v1/w/${ws.slug}/docs/${id}`)).json.data.version).toBe(7)

      // Delete the top page: its sub-page goes too, so a confirm comes first; then Undo brings both back.
      await page.getByRole('button', { name: msg(l, 'docs.tree.actions', { title }) }).click()
      await page.getByRole('menuitem', { name: md(l, 'tree.delete') }).click()
      await expect(page.getByTestId('doc-delete-confirm')).toHaveText(md(l, 'delete.body', { count: 1 }))
      await shot(page, 'docs-delete-confirm', l, isMobile)
      await page.getByTestId('doc-delete-confirm-yes').click()
      await expect(page.getByTestId('doc-node')).toHaveCount(0)
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.getByTestId('doc-node')).toHaveCount(2)
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`messages and docs pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(90_000)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const ws = await workspace(page)
          const project = await newProject(page, ws.slug, unique('Audit'))
          await call(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/status-updates`, { status: 'on_track', body: words('Design done.') })
          const post = (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/posts`, { body: words(unique('Hero photos')) })).json.data.id
          await call(page, 'POST', `/api/v1/w/${ws.slug}/posts/${post}/replies`, { body: words('On it.') })
          await call(page, 'PUT', `/api/v1/w/${ws.slug}/posts/${post}/reactions`, { emoji: '🎉' })
          const doc = (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/docs`, { title: 'Copy guidelines' })).json.data.id
          await call(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/docs`, { title: 'Tone of voice', parent_id: doc })
          await call(page, 'PATCH', `/api/v1/w/${ws.slug}/docs/${doc}`, { body: words('Sentence case.') }, { 'If-Match': '"1"' })
          const found: string[] = []
          const check = async (name: string) => {
            await page.mouse.move(0, 0) // not the hover state of the button just pressed
            await page.waitForTimeout(400)
            for (const v of await audit(page)) {
              const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
              if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
              found.push(`${name}: [${v.rule}] ${v.target} — ${v.detail}`)
            }
            await shot(page, `audit-${name}`, l, isMobile, theme)
          }
          await page.goto(`/w/${ws.slug}/p/${project.id}/messages`)
          await expect(page.getByTestId('feed-post')).toBeVisible()
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('messages')
          // M6.10: the composer with a file chip, then the post with it; the reaction picker; the edit state.
          await page.getByTestId('post-open').click()
          await page.getByRole('textbox', { name: msg(l, 'messages.composer.label') }).fill(unique('Moodboard attached'))
          await page.getByTestId('post-file-input').setInputFiles({ name: 'brief-signed.txt', mimeType: 'text/plain', buffer: Buffer.from('the signed brief') })
          await expect(page.getByTestId('post-composer').getByTestId('post-file')).toBeVisible()
          await check('messages-composer')
          await page.getByTestId('post-send').click()
          await expect(page.getByTestId('feed-post').first().getByTestId('post-file')).toBeVisible()
          await expect(page.getByTestId('feed-post').first().getByTestId('post-file')).not.toHaveClass(/is-uploading/)
          await check('messages-files')
          await page.getByTestId('reaction-add').first().click()
          await expect(page.getByTestId('reaction-picker')).toBeVisible()
          await check('messages-picker')
          await page.keyboard.press('Escape')
          await page.getByTestId('post-menu').first().click()
          await page.getByRole('menuitem', { name: msg(l, 'messages.post.edit') }).click()
          await expect(page.getByTestId('post-editing')).toBeVisible()
          await check('messages-edit')
          await page.getByTestId('post-edit-cancel').click()
          await page.goto(`/w/${ws.slug}/p/${project.id}/docs`)
          await expect(page.getByTestId('doc-title')).toBeVisible()
          await check('docs')
          // The conflict banner and the compare view.
          await call(page, 'PATCH', `/api/v1/w/${ws.slug}/docs/${doc}`, { title: 'Copy guidelines v3' }, { 'If-Match': '"2"' })
          await page.getByRole('textbox', { name: msg(l, 'docs.page.bodyLabel') }).press('End')
          await page.keyboard.type(' Mine.')
          await page.getByTestId('doc-save').click()
          await expect(page.getByTestId('doc-conflict')).toBeVisible()
          await check('docs-conflict')
          await page.getByTestId('doc-compare').click()
          await expect(page.getByTestId('doc-compare-view')).toBeVisible()
          await check('docs-compare')
          await page.keyboard.press('Escape')
          await page.getByTestId('doc-history').click()
          await expect(page.getByTestId('doc-versions')).toBeVisible()
          await page.getByTestId('doc-versions').getByRole('button').first().click()
          await check('docs-history')
          await page.getByTestId('doc-versions').locator('.history__item').last().click()
          await page.getByTestId('doc-version-compare').click()
          await expect(page.getByTestId('doc-compare-view')).toBeVisible()
          await check('docs-version-compare')
          await page.keyboard.press('Escape')
          // The tree's ···, the toolbar's block menu, Move to… and the empty project.
          await page.getByTestId('doc-node-menu').first().click()
          await check('docs-tree-menu')
          await page.keyboard.press('Escape')
          await page.getByTestId('doc-node-menu').last().click()
          await page.getByRole('menuitem', { name: md(l, 'tree.moveTo') }).click()
          await expect(page.getByTestId('doc-move-dialog')).toBeVisible()
          await check('docs-move')
          await page.keyboard.press('Escape')
          const empty = await newProject(page, ws.slug, unique('Audit empty'))
          await page.goto(`/w/${ws.slug}/p/${empty.id}/docs`)
          await expect(page.getByTestId('docs-empty')).toBeVisible()
          await check('docs-empty')
          await page.goto(`/w/${ws.slug}/p/${empty.id}/messages`)
          await expect(page.getByTestId('messages-empty')).toBeVisible()
          await check('messages-empty')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
