import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, LOCALES, msg, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.6 part A (spec 23.6) — project Messages (Figma 144:23287) and Docs / wiki (144:23628) in en,
 * hu, de, ru and es, on a desktop (1440×900) and a phone (390×844): posting, replying, reacting,
 * pinning, deleting with Undo, a refused post jumping back; pages in a two-level tree, saving with
 * If-Match, the 409 conflict banner and compare view, the version history with restore and Undo, an
 * embedded task card; the WCAG audit on the new screens in both themes. Screenshots:
 * test-results/m6-collab/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-collab/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

const words = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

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
      await expect(page.getByText(msg(l, 'messages.empty.title'))).toBeVisible()

      const text = unique('Client sent the hero photos')
      await page.getByTestId('post-open').click()
      await page.getByRole('textbox', { name: msg(l, 'messages.composer.label') }).fill(text)
      await page.getByTestId('post-send').click()
      const post = page.getByTestId('feed-post').filter({ hasText: text })
      await expect(post).toBeVisible()
      await expect(post).not.toHaveClass(/is-pending/)

      // A reply (one level) and a reaction.
      const reply = unique('On it')
      await post.getByTestId('reply-open').click()
      await post.getByRole('textbox').fill(reply)
      await post.getByTestId('reply-send').click()
      await expect(post.getByTestId('post-reply')).toContainText(reply)
      await post.getByTitle(msg(l, 'collab.reaction.add')).click()
      await page.getByRole('button', { name: msg(l, 'collab.reaction.react', { emoji: '👍' }) }).click()
      await expect(post.getByRole('button', { name: msg(l, 'collab.reaction.toggle', { emoji: '👍', count: 1 }) })).toHaveAttribute('aria-pressed', 'true')

      // Pin (the creator is the project's admin).
      await post.getByTestId('post-menu').click()
      await page.getByRole('menuitem', { name: msg(l, 'messages.post.pin') }).click()
      await expect(post.getByTestId('post-pinned')).toHaveText(msg(l, 'messages.post.pinned'))
      await shot(page, 'messages', l, isMobile)

      // Delete → gone at once → Undo brings it back with its reply.
      await post.getByTestId('post-menu').click()
      await page.getByRole('menuitem', { name: msg(l, 'messages.post.delete') }).click()
      await expect(post).toHaveCount(0)
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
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
      await expect(page.getByText(msg(l, 'docs.empty.title'))).toBeVisible()

      // A page and a subpage through the tree.
      await page.getByTestId('doc-add').click()
      await expect(page.getByTestId('doc-node')).toHaveCount(1)
      const title = unique('Copy guidelines')
      await page.getByTestId('doc-title').fill(title)
      await page.getByRole('textbox', { name: msg(l, 'docs.page.bodyLabel') }).fill('Max 42 characters in English.')
      await page.getByTestId('doc-save').click()
      await expect(page.getByTestId('doc-meta')).toContainText('v2')
      await expect(page.getByTestId('doc-node').first()).toHaveText(title)
      await page.getByRole('button', { name: msg(l, 'docs.tree.actions', { title }) }).click()
      await page.getByRole('menuitem', { name: msg(l, 'docs.tree.addSub') }).click()
      await expect(page.getByTestId('doc-node')).toHaveCount(2)
      await expect(page.locator('.tree__item.is-child')).toHaveCount(1)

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

      // History: restore version 2, then Undo.
      await page.getByTestId('doc-history').click()
      await page.getByRole('button', { name: new RegExp(msg(l, 'docs.history.version', { version: 2 })) }).click()
      await page.getByTestId('doc-restore').click()
      await expect(page.getByTestId('doc-meta')).toContainText('v6')
      await expect(page.getByTestId('task-card')).toHaveCount(0)
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect.poll(async () => (await call<{ data: { version: number } }>(page, 'GET', `/api/v1/w/${ws.slug}/docs/${id}`)).json.data.version).toBe(7)

      // Delete the subpage from the tree, with Undo.
      const sub = page.locator('.tree__item.is-child')
      await sub.getByRole('button', { name: new RegExp(msg(l, 'docs.untitled')) }).last().focus()
      await page.getByRole('button', { name: msg(l, 'docs.tree.actions', { title: msg(l, 'docs.untitled') }) }).click()
      await page.getByRole('menuitem', { name: msg(l, 'docs.tree.delete') }).click()
      await expect(page.getByTestId('doc-node')).toHaveCount(1)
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
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
