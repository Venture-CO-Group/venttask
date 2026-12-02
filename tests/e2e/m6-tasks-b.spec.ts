import { expect, test, type Page } from '@playwright/test'
import { call, cleanUp, getTask, isoDay, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.2 part B (spec 23.2) — task links (Figma 139:20343), the task context menu (129:12777) in the
 * list, board, calendar and My Day, real task links (U3) and multi-select (U1), in en, hu, de, ru and
 * es, on desktop (1440×900) and on a phone (390×844: the ··· button stands in for the right-click).
 * Screenshots: test-results/m6-tasks-b/.
 */
test.use({ actionTimeout: 10_000 })

const panel = (page: Page) => page.locator('.panel[role="dialog"]')
async function shot(page: Page, name: string, locale: Locale, mobile: boolean) {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-tasks-b/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })
}

/** The row's menu: right-click on a desktop, the ··· button on a phone (dev note 1). */
async function openMenu(page: Page, row: ReturnType<Page['locator']>, mobile: boolean) {
  if (mobile) await row.getByTestId('task-more').click()
  else await row.click({ button: 'right', position: { x: 200, y: 10 } })
  await expect(page.getByRole('menuitem').first()).toBeVisible()
}
/** A menu row by its words — a plain item or a choice in a submenu (menuitemradio). */
const item = (page: Page, label: string) => page.getByRole('menuitem', { name: label, exact: true }).or(page.getByRole('menuitemradio', { name: label, exact: true })).first()
async function choose(page: Page, ...labels: string[]) {
  for (const label of labels) await item(page, label).click()
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.2 part B (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('# links a task: a live chip, "Restricted task" for one I may not see, the chip opens the task', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const word = unique('Blogtemplate').replace(' ', '')
      const target = await newTask(page, ws.slug, { title: `${word} build`, project_id: project.id })
      const source = await newTask(page, ws.slug, { title: unique('Review copy'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${source.id}`)
      await expect(panel(page)).toBeVisible()

      // The index is filled by a queued job: the list may need a moment (Meilisearch).
      await panel(page).getByRole('button', { name: msg(l, 'collab.description.edit') }).click()
      const editor = panel(page).locator('.desc .rte__area')
      const options = page.getByTestId('task-ref-list').getByRole('option', { name: new RegExp(word) })
      await editor.pressSequentially(`#${word.slice(0, 10)}`, { delay: 20 })
      // The index is filled by a queued job: if the task is not found yet, type the query again.
      for (let attempt = 0; attempt < 6 && (await options.count()) === 0; attempt++) {
        await page.waitForTimeout(1500)
        if ((await options.count()) > 0) break
        for (let i = 0; i < 11; i++) await editor.press('Backspace')
        await editor.pressSequentially(`#${word.slice(0, 10)}`, { delay: 20 })
      }
      await expect(options.first()).toBeVisible()
      await shot(page, 'link-a-task', l, isMobile)
      await page.keyboard.press('Enter')
      await expect(editor.getByTestId('task-ref')).toContainText(target.title)
      await panel(page).locator('.desc__head').click() // leave the editor: it saves
      await expect.poll(async () => JSON.stringify((await getTask(page, ws.slug, source.id)).description), { intervals: [300, 700, 1000] }).toContain(target.id)

      // A link to a task this viewer cannot see (or that never existed) is the same restricted chip.
      const desc = (await getTask(page, ws.slug, source.id)).description as { content: { content: unknown[] }[] }
      const wsId = (JSON.stringify(desc).match(/"workspace":"([0-9A-Z]{26})"/) ?? [])[1]
      desc.content[0]!.content.push({ type: 'text', text: ' and ' }, { type: 'taskRef', attrs: { id: '01JZZZZZZZZZZZZZZZZZZZZZZZ', workspace: wsId } })
      const fresh = await getTask(page, ws.slug, source.id)
      expect((await call(page, 'PATCH', `/api/v1/w/${ws.slug}/tasks/${source.id}`, { description: desc }, { 'If-Match': `"${fresh.version}"`, 'If-Match-Description': `"${fresh.description_version ?? 1}"` })).status).toBe(200)
      await page.reload()
      const chips = panel(page).locator('.desc [data-testid="task-ref"]')
      await expect(chips.nth(0)).toHaveAttribute('data-state', 'visible')
      await expect(chips.nth(0)).toContainText(target.title)
      await expect(chips.nth(1)).toHaveAttribute('data-state', 'restricted')
      await expect(chips.nth(1)).toHaveText(msg(l, 'richtext.taskRef.restricted'))
      await shot(page, 'task-ref-chips', l, isMobile)

      // The chip is a real link; a plain click opens the linked task in the panel.
      await expect(chips.nth(0)).toHaveAttribute('href', `/w/${ws.slug}?task=${target.id}`)
      await chips.nth(0).click()
      await expect(panel(page).locator('.panel__titleinput')).toHaveValue(target.title)
      // …and its timeline says where it was mentioned (only to those who may see the source).
      await expect(panel(page).getByText(source.title).first()).toBeVisible()
    })

    test('the list row menu: priority, convert, delete with Undo — and a section menu', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Design pricing page'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      const row = page.locator('.row', { hasText: task.title })

      await openMenu(page, row, isMobile)
      for (const key of ['project.contextMenu.open', 'taskMenu.openNewTab', 'project.panel.copyLink', 'taskMenu.convert', 'taskMenu.remind', 'project.bulk.delete']) {
        await expect(page.getByRole('menuitem', { name: msg(l, key), exact: true })).toBeVisible()
      }
      await expect(row).toHaveClass(/is-context/)
      await item(page, msg(l, 'taskMenu.convert')).click()
      await expect(item(page, msg(l, 'taskMenu.type.milestone'))).toBeVisible()
      await shot(page, 'row-menu', l, isMobile)
      await choose(page, msg(l, 'taskMenu.type.milestone'))
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).type, { intervals: [300, 700, 1000] }).toBe('milestone')

      await openMenu(page, row, isMobile)
      await choose(page, msg(l, 'taskMenu.priority'), msg(l, 'project.priority.high'))
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).priority, { intervals: [300, 700, 1000] }).toBe('high')

      await openMenu(page, row, isMobile)
      await choose(page, msg(l, 'project.bulk.delete'))
      await expect(row).toHaveCount(0)
      await page.locator('.vt-toast', { hasText: msg(l, 'toast.taskDeleted') }).getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.locator('.row', { hasText: task.title })).toHaveCount(1)

      if (!isMobile) {
        // The section's ··· items on a right-click of its header (dev note 4).
        const name = unique('Section')
        expect((await call(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/sections`, { name })).status).toBe(201)
        await page.reload()
        await page.locator('.group', { hasText: name }).click({ button: 'right' })
        await expect(page.getByRole('menuitem', { name: msg(l, 'project.columnMenu.rename'), exact: true })).toBeVisible()
        await page.keyboard.press('Escape')
      }
    })

    test('real links and multi-select: ⌘-click a title opens a new tab, ⌘-click rows selects, the menu acts on all', async ({ page, context, isMobile }) => {
      test.skip(isMobile, 'a phone has no ⌘-click or right-click; the ··· path is covered above')
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const a = await newTask(page, ws.slug, { title: unique('Alpha'), project_id: project.id })
      const b = await newTask(page, ws.slug, { title: unique('Bravo'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/p/${project.id}`)

      const link = page.locator('.row', { hasText: a.title }).getByTestId('task-link')
      await expect(link).toHaveAttribute('href', `/w/${ws.slug}/p/${project.id}?task=${a.id}`)
      const [tab] = await Promise.all([context.waitForEvent('page'), link.click({ modifiers: ['ControlOrMeta'] })])
      await tab.waitForLoadState()
      expect(tab.url()).toContain(`?task=${a.id}`)
      await expect(tab.locator('.panel[role="dialog"]')).toBeVisible()
      await tab.close()
      await expect(panel(page)).toHaveCount(0) // the plain page did not open it

      await page.locator('.row', { hasText: a.title }).click({ modifiers: ['ControlOrMeta'], position: { x: 600, y: 10 } })
      await page.locator('.row', { hasText: b.title }).click({ modifiers: ['ControlOrMeta'], position: { x: 600, y: 10 } })
      await expect(page.locator('.bulk__count')).toHaveText(msg(l, 'project.bulk.selected', { count: 2 }))
      await page.locator('.row', { hasText: b.title }).click({ button: 'right', position: { x: 600, y: 10 } })
      await shot(page, 'bulk-menu', l, false)
      await choose(page, msg(l, 'taskMenu.bulk.complete', { count: 2 }))
      await expect.poll(async () => [(await getTask(page, ws.slug, a.id)).completed, (await getTask(page, ws.slug, b.id)).completed], { intervals: [300, 700, 1000] }).toEqual([true, true])

      // Shift-click selects a range; Esc clears it.
      await page.locator('.row', { hasText: a.title }).click({ modifiers: ['ControlOrMeta'], position: { x: 600, y: 10 } })
      await page.locator('.row', { hasText: b.title }).click({ modifiers: ['Shift'], position: { x: 600, y: 10 } })
      await expect(page.locator('.bulk__count')).toBeVisible()
      await page.keyboard.press('Escape')
      await expect(page.locator('.bulk__count')).toHaveCount(0)
    })

    test('the board card and the calendar pill have the same menu; the card title is a link', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const task = await newTask(page, ws.slug, { title: unique('Card'), project_id: project.id, due_on: isoDay(0) })
      await page.goto(`/w/${ws.slug}/p/${project.id}/board`)
      const card = page.locator('.card', { hasText: task.title })
      await expect(card.getByTestId('task-link')).toHaveAttribute('href', `/w/${ws.slug}/p/${project.id}/board?task=${task.id}`)
      if (isMobile) await card.getByTestId('task-more').click()
      else await card.click({ button: 'right' })
      await choose(page, msg(l, 'taskMenu.due'))
      await choose(page, msg(l, 'taskMenu.dueOption.tomorrow'))
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).due_on, { intervals: [300, 700, 1000] }).toBe(isoDay(1))
      await shot(page, 'board-menu', l, isMobile)

      if (!isMobile) {
        await page.goto(`/w/${ws.slug}/p/${project.id}/calendar`)
        const pill = page.locator('[data-cal-task]', { hasText: task.title }).first()
        await expect(pill).toHaveAttribute('href', /\?task=/)
        await pill.click({ button: 'right' })
        await expect(page.getByRole('menuitem', { name: msg(l, 'project.contextMenu.open'), exact: true })).toBeVisible()
        await choose(page, msg(l, 'project.contextMenu.open'))
        await expect(panel(page)).toBeVisible()
      }
    })

    test('My Day rows: a real link, the ··· menu', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const me = (await call<{ data: { sub: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/members`)).json.data[0]!.sub
      const task = await newTask(page, ws.slug, { title: unique('Today thing'), project_id: project.id, assignee_sub: me, due_on: isoDay(0) })
      await page.goto(`/w/${ws.slug}`)
      const row = page.locator('.row', { hasText: task.title }).first()
      await expect(row.getByTestId('task-link')).toHaveAttribute('href', `/w/${ws.slug}?task=${task.id}`)
      if (isMobile) await row.getByTestId('task-more').click()
      else await row.click({ button: 'right', position: { x: 300, y: 10 } })
      await choose(page, msg(l, 'taskMenu.priority'))
      await choose(page, msg(l, 'project.priority.urgent'))
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).priority, { intervals: [300, 700, 1000] }).toBe('urgent')
      await shot(page, 'myday-menu', l, isMobile)
    })
  })
}

