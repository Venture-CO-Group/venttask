import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, LOCALES, msg, msgIn, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.1 part B — the sidebar (Figma 136:17418: favourites, folders, icons, the project menu), the `?`
 * shortcut sheet (137:17730) and "Recently opened" (137:18054: ⌘K empty state, My Day's "Jump back
 * in"), in en, hu, de, ru and es, on desktop (1440×900) and on a phone (390×844). Screenshots:
 * test-results/m6-sidebar/.
 */
test.use({ actionTimeout: 10_000 })

const shot = (page: Page, name: string, locale: Locale, mobile: boolean) =>
  page.screenshot({ path: `test-results/m6-sidebar/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })

const folders: { slug: string; id: string }[] = []

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.1 sidebar (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => {
      while (folders.length > 0) {
        const { slug, id } = folders.pop()!
        await call(page, 'DELETE', `/api/v1/w/${slug}/folders/${id}`).catch(() => undefined)
      }
      await cleanUp(page)
    })

    test('favourites, folders and icons in the sidebar — through the project menu, kept per person', async ({ page, isMobile }) => {
      test.skip(isMobile, 'phones have no sidebar: the project header star is tested below')
      const ws = await workspace(page)
      const rocket = await newProject(page, ws.slug, unique('Relaunch'))
      const grant = await newProject(page, ws.slug, unique('Grant'))
      await page.goto(`/w/${ws.slug}`)
      const sidebar = page.locator('.shell__sidebar')
      const row = (id: string) => sidebar.locator(`[data-project-row="${id}"]`)

      // 1 · the star from the project menu: a "Favourites" block on top.
      await row(rocket.id).click({ button: 'right' })
      const menu = page.getByTestId('context-menu')
      for (const key of ['favorite', 'rename', 'icon', 'moveToFolder', 'copyLink', 'settings', 'archive']) {
        await expect(menu.getByRole('menuitem', { name: msg(l, `sidebar.menu.${key}`) })).toBeVisible()
      }
      await menu.getByTestId('project-menu-favorite').click()
      const favorites = page.getByTestId('sidebar-favorites')
      await expect(favorites.getByText(msg(l, 'sidebar.favorites'))).toBeVisible()
      await expect(favorites.locator(`[data-fav-row="${rocket.id}"]`)).toBeVisible()

      // 3 · M6.10 icon & colour (Figma 152:25740): an emoji replaces the colour dot; a glyph takes the colour.
      await row(rocket.id).click({ button: 'right' })
      await menu.getByTestId('project-menu-icon').click()
      const picker = page.getByTestId('floating-icon-picker')
      await expect(picker.getByRole('tab', { name: msgIn('iconpicker', l, 'tabs.emoji') })).toHaveAttribute('aria-selected', 'true')
      await picker.getByTestId('icp-search').fill(msgIn('iconpicker', l, 'emoji.rocket').split(',')[0])
      const iconSaved = page.waitForResponse((r) => r.url().endsWith(`/projects/${rocket.id}`) && r.request().method() === 'PATCH')
      await picker.getByTestId('icp-emoji-rocket').click()
      expect((await iconSaved).status()).toBe(200)
      await expect(row(rocket.id).locator('[data-mark="emoji"]')).toHaveText('🚀')
      await picker.getByRole('tab', { name: msgIn('iconpicker', l, 'tabs.icons') }).click()
      await picker.getByTestId('icp-glyph-briefcase').click()
      const colourSaved = page.waitForResponse((r) => r.url().endsWith(`/projects/${rocket.id}`) && r.request().method() === 'PATCH')
      await picker.getByRole('radio', { name: msgIn('iconpicker', l, 'colours.studio') }).click()
      expect((await colourSaved).status()).toBe(200)
      await expect(row(rocket.id).locator('[data-mark="glyph"]')).toBeVisible()
      await shot(page, 'icon-picker', l, isMobile)
      await page.keyboard.press('Escape')
      await expect(picker).toHaveCount(0)

      // 2 · a new folder from "Move to folder", the project inside it; collapsed — and still after a reload.
      await row(grant.id).click({ button: 'right' })
      await menu.getByTestId('project-menu-folder').click()
      await page.getByTestId('project-folder-new').click()
      // M6.10 (Figma 152:25801): a "New folder" dialog; a taken name is refused under the field.
      const dialog = page.getByRole('dialog', { name: msgIn('folders', l, 'new') })
      await expect(dialog.getByText(msgIn('folders', l, 'helper'))).toBeVisible()
      const folderName = unique('Clients')
      const taken = unique('Taken')
      expect((await call(page, 'POST', `/api/v1/w/${ws.slug}/folders`, { name: taken })).status).toBe(201)
      const takenId = (await call<{ data: { folders: { id: string; name: string }[] } }>(page, 'GET', `/api/v1/w/${ws.slug}/sidebar`)).json.data.folders.find((f) => f.name === taken)!.id
      folders.push({ slug: ws.slug, id: takenId })
      await page.getByTestId('folder-name').fill(taken.toUpperCase())
      await page.getByTestId('folder-save').click()
      await expect(dialog.getByText(msgIn('folders', l, 'nameTaken'))).toBeVisible()
      await shot(page, 'folder-dialog', l, isMobile)
      await page.getByTestId('folder-name').fill(folderName)
      const created = page.waitForResponse((r) => r.url().endsWith('/folders') && r.request().method() === 'POST')
      await page.getByTestId('folder-save').click()
      const folderId = ((await (await created).json()) as { data: { id: string } }).data.id
      await expect(dialog).toHaveCount(0)
      folders.push({ slug: ws.slug, id: folderId })
      const folder = sidebar.locator(`[data-folder-row="${folderId}"]`)
      await expect(folder.locator(`[data-project-row="${grant.id}"]`)).toBeVisible()
      await shot(page, 'sidebar', l, isMobile)

      const collapsedSaved = page.waitForResponse((r) => r.url().endsWith('/sidebar/preferences'))
      await folder.getByTestId('sidebar-folder').click()
      await expect(folder.getByTestId('sidebar-folder')).toHaveAttribute('aria-expanded', 'false')
      await expect(folder.locator(`[data-project-row="${grant.id}"]`)).toHaveCount(0)
      expect((await collapsedSaved).status()).toBe(200)
      await page.reload()
      await expect(folder.getByTestId('sidebar-folder')).toHaveAttribute('aria-expanded', 'false')
      const expandedSaved = page.waitForResponse((r) => r.url().endsWith('/sidebar/preferences'))
      await folder.getByTestId('sidebar-folder').click()
      await expandedSaved

      // The keyboard twin of dragging: Alt+↓ on a focused favourite / project.
      await call(page, 'PUT', `/api/v1/w/${ws.slug}/favorites/${grant.id}`)
      await page.reload()
      await expect(favorites.locator('[data-fav-row]').first()).toHaveAttribute('data-fav-row', rocket.id)
      await favorites.locator(`[data-fav-row="${rocket.id}"] a`).focus()
      const saved = page.waitForResponse((r) => r.url().endsWith('/favorites') && r.request().method() === 'PUT')
      await page.keyboard.press('Alt+ArrowDown')
      expect((await saved).status()).toBe(204)
      await page.reload()
      await expect(favorites.locator('[data-fav-row]').first()).toHaveAttribute('data-fav-row', grant.id)

      // A refused star jumps back, with an error toast (rule 6).
      await refuseNext(page, 'DELETE', /\/favorites\//)
      await row(grant.id).click({ button: 'right' })
      await menu.getByTestId('project-menu-favorite').click()
      await expect(errorToast(page)).toBeVisible()
      await expect(favorites.locator(`[data-fav-row="${grant.id}"]`)).toBeVisible()

      // The folder's ··· menu (Figma 152:25801): Rename (dialog), New project in folder, Delete folder.
      await folder.getByTestId('sidebar-folder').hover()
      await folder.getByTestId('sidebar-folder-more').click()
      for (const key of ['sidebar.menu.rename', 'sidebar.folder.newProject', 'sidebar.folder.delete']) {
        await expect(menu.getByRole('menuitem', { name: msg(l, key) })).toBeVisible()
      }
      await menu.getByTestId('folder-menu-rename').click()
      const renamed = `${folderName} 2`
      await page.getByTestId('folder-name').fill(renamed)
      await page.getByTestId('folder-save').click()
      await expect(folder.getByTestId('sidebar-folder')).toContainText(renamed)

      // Deleting the folder is undoable: its project goes to "No folder", and comes back into it.
      await folder.getByTestId('sidebar-folder').click({ button: 'right' })
      await menu.getByTestId('folder-menu-delete').click()
      await expect(folder).toHaveCount(0)
      await expect(page.getByText(msg(l, 'sidebar.folder.movedOut', { count: 1 }))).toBeVisible()
      const undone = page.waitForResponse((r) => r.url().includes('/api/v1/undo/'))
      await page.getByRole('button', { name: msg(l, 'actions.undo') }).click()
      expect((await undone).status(), await (await undone).text()).toBeLessThan(300)
      await expect(sidebar.locator(`[data-folder-row="${folderId}"] [data-project-row="${grant.id}"]`)).toBeVisible()
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`M6.10 Jump back in, the icon & colour picker and the folder dialog pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(90_000)
        const ws = await workspace(page)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const found: string[] = []
          const check = async (name: string) => {
            await page.mouse.move(0, 0)
            await page.waitForTimeout(400)
            for (const v of await audit(page)) {
              const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
              if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
              found.push(`${name}: [${v.rule}] ${v.target} — ${v.detail}`)
            }
            await page.screenshot({ path: `test-results/m6-sidebar/audit-${name}-${l}-${theme}-${isMobile ? 'mobile' : 'desktop'}.png` })
          }
          const project = await newProject(page, ws.slug, unique('Audit'))
          const opened = page.waitForResponse((r) => r.url().includes(`/recent/projects/${project.id}`))
          await page.goto(`/w/${ws.slug}/p/${project.id}`)
          await opened
          await page.goto(`/w/${ws.slug}`)
          await expect(page.getByTestId('jump-back')).toBeVisible()
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('jump-back')

          await page.goto(`/w/${ws.slug}/p/${project.id}/settings`)
          await page.getByTestId('icon-colour-button').click()
          await expect(page.getByTestId('icon-colour-picker')).toBeVisible()
          await check('icon-picker')
          await page.keyboard.press('Escape')

          if (!isMobile) {
            const folder = (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/folders`, { name: unique('Audit folder') })).json.data
            folders.push({ slug: ws.slug, id: folder.id })
            await page.goto(`/w/${ws.slug}`)
            const row = page.locator(`.shell__sidebar [data-folder-row="${folder.id}"]`)
            await row.getByTestId('sidebar-folder').hover()
            await row.getByTestId('sidebar-folder-more').click()
            await page.getByTestId('folder-menu-rename').click()
            await expect(page.getByTestId('folder-dialog')).toBeVisible()
            await check('folder-dialog')
          }
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }

    test('the star in the project header; archive from the menu is undoable', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Starred'))
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      const star = page.getByTestId('project-star')
      await expect(star).toHaveAttribute('aria-pressed', 'false')
      await expect(star).toHaveAccessibleName(msg(l, 'sidebar.menu.favorite'))
      const starred = page.waitForResponse((r) => r.url().endsWith(`/favorites/${project.id}`) && r.request().method() === 'PUT')
      await star.click()
      await expect(star).toHaveAttribute('aria-pressed', 'true')
      expect((await starred).status()).toBe(204)
      await page.reload()
      await expect(page.getByTestId('project-star')).toHaveAttribute('aria-pressed', 'true')
      if (!isMobile) await expect(page.getByTestId('sidebar-favorites').locator(`[data-fav-row="${project.id}"]`)).toBeVisible()
      await shot(page, 'project-star', l, isMobile)
      if (isMobile) return

      await page.locator(`.shell__sidebar [data-project-row="${project.id}"]`).click({ button: 'right' })
      await page.getByTestId('project-menu-archive').click()
      await expect(page.locator(`.shell__sidebar [data-project-row="${project.id}"]`)).toHaveCount(0)
      await page.getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.locator(`.shell__sidebar [data-project-row="${project.id}"]`)).toBeVisible()
    })

    test('the ? sheet lists the shortcuts from the one registry, searchable', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}`)
      if (isMobile) {
        await page.getByTestId('avatar-button').click()
        await page.getByTestId('menu-shortcuts').click()
      } else {
        await page.locator('main').click({ position: { x: 5, y: 5 } })
        await page.keyboard.press('Shift+?')
      }
      const sheet = page.getByTestId('shortcut-sheet')
      await expect(sheet).toBeVisible()
      await expect(sheet.getByRole('heading', { name: msg(l, 'shortcuts.sheet.title') })).toBeVisible()
      for (const group of ['navigation', 'tasks', 'list', 'editor']) {
        await expect(sheet.getByRole('heading', { name: msg(l, `shortcuts.group.${group}`) })).toBeVisible()
      }
      await expect(sheet.locator('[data-shortcut="help"]')).toBeVisible()
      await page.waitForTimeout(400) // the modal's fade-in, for the screenshot
      await shot(page, 'shortcuts', l, isMobile)
      await page.getByTestId('shortcut-search').fill(msg(l, 'shortcuts.goInbox'))
      await expect(sheet.locator('[data-shortcut]')).toHaveCount(1)
      await page.keyboard.press('Escape')
      await expect(sheet).toBeHidden()
    })

    test('recently opened: the empty ⌘K and My Day\'s "Jump back in"', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Recent'))
      const task = await newTask(page, ws.slug, { title: unique('Hero copy'), project_id: project.id })
      const recorded = page.waitForResponse((r) => r.url().includes(`/recent/tasks/${task.id}`))
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      expect((await recorded).status()).toBe(204)

      await page.goto(`/w/${ws.slug}`)
      const jump = page.getByTestId('jump-back')
      await expect(jump.getByRole('heading', { name: msg(l, 'myDay.jumpBack') })).toBeVisible()
      await expect(jump.getByRole('link', { name: task.title })).toBeVisible()
      await expect(jump.getByRole('link', { name: project.name })).toBeVisible()
      // M6.10 (Figma 152:25696): a 320 px card in the right column on a desktop; under the blocks on a phone.
      const card = await jump.boundingBox()
      const today = await page.locator('[data-block]').first().boundingBox()
      if (isMobile) expect(card!.y).toBeGreaterThan(today!.y)
      else {
        expect(Math.round(card!.width)).toBe(320)
        expect(card!.x).toBeGreaterThan(today!.x + today!.width)
      }

      await page.getByRole('button', { name: msg(l, 'search.button') }).click()
      await expect(page.getByRole('group', { name: msg(l, 'search.groups.recent') })).toBeVisible()
      const option = page.getByRole('option', { name: new RegExp(task.title) })
      await expect(option).toBeVisible()
      await expect(option).toContainText(project.name)
      await expect(page.getByRole('option', { name: new RegExp(msg(l, 'search.cmd.shortcuts')) })).toBeVisible()
      await shot(page, 'recent', l, isMobile)
      await page.getByRole('option', { name: new RegExp(project.name) }).filter({ hasNotText: task.title }).click()
      await expect(page).toHaveURL(new RegExp(`/p/${project.id}`))

      // Gone to the trash: dropped from the list, never greyed out (404 rule).
      await call(page, 'DELETE', `/api/v1/w/${ws.slug}/tasks/${task.id}`)
      const { json } = await call<{ data: { id: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/recent`)
      expect(json.data.map((x) => x.id)).not.toContain(task.id)
    })
  })
}
