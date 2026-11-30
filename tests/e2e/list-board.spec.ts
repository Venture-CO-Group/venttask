import { expect, test, type Page } from '@playwright/test'
import { call, cleanUp, errorToast, getTask, LOCALES, msg, mySub, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M1.2 gate (Figma 112:1146 list, 112:1356 board) in en, hu, de, ru and es, signed in through
 * ventSSO. Each flow builds its own project: To do, Doing (WIP 1), Done (the done column).
 */
type Setup = { slug: string; projectId: string; todo: string; doing: string; done: string; tasks: { id: string; title: string; version: number }[] }

async function build(page: Page, titles: string[], into: 'todo' | 'doing' = 'todo'): Promise<Setup> {
  const ws = await workspace(page)
  const project = await newProject(page, ws.slug)
  const section = async (name: string, extra: Record<string, unknown> = {}) => {
    const { status, json } = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/sections`, { name, ...extra })
    expect(status, JSON.stringify(json)).toBe(201)
    return json.data.id
  }
  const todo = await section('To do')
  const doing = await section('Doing', { wip_limit: 1 })
  const done = await section('Done', { is_done_column: true })
  const tasks = []
  for (const title of titles) tasks.push(await newTask(page, ws.slug, { title, project_id: project.id, section_id: into === 'todo' ? todo : doing }))
  return { slug: ws.slug, projectId: project.id, todo, doing, done, tasks }
}
const rowOf = (page: Page, title: string) => page.locator('.row', { has: page.locator('.row__text', { hasText: title }) })
const cardOf = (page: Page, title: string) => page.locator('.card', { hasText: title })
const column = (page: Page, id: string) => page.locator(`[data-column-id="${id}"]`)
const titlesIn = (page: Page, id: string) => column(page, id).locator('.card__title').allTextContents()

async function dragCard(page: Page, title: string, to: string, before?: string) {
  const from = await cardOf(page, title).boundingBox()
  const target = before ? await cardOf(page, before).boundingBox() : await column(page, to).locator('.column__cards').boundingBox()
  expect(from && target).toBeTruthy()
  await page.mouse.move(from!.x + from!.width / 2, from!.y + from!.height / 2)
  await page.mouse.down()
  await page.mouse.move(from!.x + from!.width / 2 + 8, from!.y + from!.height / 2 + 8, { steps: 3 })
  const y = before ? target!.y + 4 : target!.y + target!.height - 4
  await page.mouse.move(target!.x + target!.width / 2, y, { steps: 12 })
  await page.mouse.up()
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`list and board (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('list: inline edit of title and priority; a new task at a section end with Enter', async ({ page }) => {
      const s = await build(page, [unique('Alpha'), unique('Bravo')])
      await page.goto(`/w/${s.slug}/p/${s.projectId}`)
      const first = s.tasks[0]!
      await rowOf(page, first.title).focus()
      await page.keyboard.press('Enter')
      const edit = page.getByRole('textbox', { name: msg(l, 'project.rename', { title: first.title }) })
      await edit.fill(`${first.title} edited`)
      await edit.press('Enter')
      await expect.poll(async () => (await getTask(page, s.slug, first.id)).title, { intervals: [300, 700, 1000] }).toBe(`${first.title} edited`)

      await rowOf(page, s.tasks[1]!.title).locator('.prio').click()
      await page.getByRole('menuitem', { name: msg(l, 'project.priority.urgent') }).click()
      await expect.poll(async () => (await getTask(page, s.slug, s.tasks[1]!.id)).priority, { intervals: [300, 700, 1000] }).toBe('urgent')

      const added = unique('Charlie')
      // exact: M6.5's split button "… másképp / другим способом" contains the same words in hu/ru.
      await page.getByRole('button', { name: msg(l, 'project.addTask'), exact: true }).first().click()
      const input = page.getByRole('textbox', { name: msg(l, 'project.addTaskIn', { section: 'To do' }) })
      await input.fill(added)
      await input.press('Enter')
      await expect(rowOf(page, added)).toBeVisible()
      await expect(input).toBeFocused() // ready for the next one
      const order = await page.locator('.row .row__text').allTextContents()
      expect(order.indexOf(added)).toBe(2)
    })

    test('multi-select + bulk bar: assign, then delete — one toast and one Undo bring all three back', async ({ page }) => {
      const titles = [unique('One'), unique('Two'), unique('Three')]
      const s = await build(page, titles)
      const me = await mySub(page, s.slug)
      const myName = (await call<{ data: { sub: string; name: string }[] }>(page, 'GET', `/api/v1/w/${s.slug}/members`)).json.data[0]!.name
      await page.goto(`/w/${s.slug}/p/${s.projectId}`)
      // x / Space on a focused row selects it (the checkbox shows on hover).
      const selectAll = async () => {
        for (const title of titles) {
          await rowOf(page, title).focus()
          await page.keyboard.press('x')
        }
      }
      await selectAll()
      const bar = page.getByRole('toolbar', { name: msg(l, 'project.bulk.label') })
      await expect(bar).toBeVisible()

      await bar.getByRole('button', { name: msg(l, 'project.bulk.assign') }).click()
      await page.getByRole('menuitem', { name: myName }).click()
      await expect.poll(async () => (await getTask(page, s.slug, s.tasks[2]!.id)).assignee_sub, { intervals: [300, 700, 1000] }).toBe(me)

      if (!(await bar.isVisible())) await selectAll() // a bulk change ends the selection
      const deleted = page.waitForResponse((r) => r.url().endsWith('/tasks/bulk') && (r.request().postData() ?? '').includes('"delete"'))
      await bar.getByRole('button', { name: msg(l, 'project.bulk.delete') }).click()
      // At once, all three go; the one toast for the delete brings all three back.
      for (const title of titles) await expect(rowOf(page, title)).toHaveCount(0)
      await deleted
      const undo = page.locator('.vt-toast').last().getByRole('button', { name: msg(l, 'actions.undo') })
      await undo.click()
      for (const title of titles) await expect(rowOf(page, title)).toBeVisible()
    })

    test('board: drag within and between columns; into the done column completes, out of it reopens', async ({ page, isMobile }) => {
      test.skip(isMobile, 'on a phone the board moves cards from the card menu and the keyboard (UI/UX 5.4)')
      const titles = [unique('Card A'), unique('Card B')]
      const s = await build(page, titles)
      await page.goto(`/w/${s.slug}/p/${s.projectId}/board`)
      await expect(cardOf(page, titles[1]!)).toBeVisible()

      await dragCard(page, titles[1]!, s.todo, titles[0])
      await expect.poll(() => titlesIn(page, s.todo)).toEqual([titles[1], titles[0]])

      await dragCard(page, titles[0]!, s.done)
      await expect.poll(() => titlesIn(page, s.done)).toEqual([titles[0]])
      await expect.poll(async () => (await getTask(page, s.slug, s.tasks[0]!.id)).completed, { intervals: [300, 700, 1000] }).toBe(true)

      await dragCard(page, titles[0]!, s.todo)
      await expect.poll(async () => (await getTask(page, s.slug, s.tasks[0]!.id)).completed, { intervals: [300, 700, 1000] }).toBe(false)
    })

    test('keyboard moves ⌘↑↓ / ⌘←→; the screen reader hears the new place', async ({ page }) => {
      const titles = [unique('Key A'), unique('Key B')]
      const s = await build(page, titles)
      const mod = process.platform === 'darwin' ? 'Meta' : 'Control'
      await page.goto(`/w/${s.slug}/p/${s.projectId}`)
      await rowOf(page, titles[1]!).focus()
      await page.keyboard.press(`${mod}+ArrowUp`)
      await expect.poll(() => page.locator('.row .row__text').allTextContents()).toEqual([titles[1], titles[0]])
      await expect(page.locator('main [aria-live="polite"]').last()).not.toBeEmpty()

      await page.goto(`/w/${s.slug}/p/${s.projectId}/board`)
      await cardOf(page, titles[0]!).focus()
      await page.keyboard.press(`${mod}+ArrowRight`)
      await expect.poll(() => titlesIn(page, s.doing)).toEqual([titles[0]])
      await expect(page.locator('main [aria-live="polite"]').last()).toContainText('Doing')
    })

    test('WIP limit exceeded: amber badge, nothing blocked', async ({ page }) => {
      const s = await build(page, [unique('Busy 1'), unique('Busy 2')], 'doing')
      await page.goto(`/w/${s.slug}/p/${s.projectId}/board`)
      const badge = column(page, s.doing).locator('.count')
      await expect(badge).toHaveClass(/is-over/)
      // Over the limit, a third card still goes in.
      await column(page, s.doing).getByRole('button', { name: msg(l, 'project.addTaskIn', { section: 'Doing' }) }).click()
      const third = unique('Busy 3')
      const input = page.getByRole('textbox', { name: msg(l, 'project.addTaskIn', { section: 'Doing' }) })
      await input.fill(third)
      await input.press('Enter')
      await expect(cardOf(page, third)).toBeVisible()
    })

    test('filter / sort / group are remembered per person and per project', async ({ page }) => {
      const s = await build(page, [unique('Low'), unique('High')])
      const set = await call(page, 'PATCH', `/api/v1/w/${s.slug}/tasks/${s.tasks[1]!.id}`, { priority: 'high' }, { 'If-Match': `"${s.tasks[1]!.version}"` })
      expect(set.status).toBe(200)
      await page.goto(`/w/${s.slug}/p/${s.projectId}`)
      const saved = page.waitForResponse((r) => r.url().includes('/view-preferences') && r.request().method() === 'PUT')
      await page.getByRole('button', { name: msg(l, 'project.group.title'), exact: true }).click()
      await page.getByRole('menuitem', { name: msg(l, 'project.group.priority'), exact: true }).click()
      await expect(page.locator('.group__name', { hasText: msg(l, 'project.priority.high') })).toBeVisible()
      expect((await saved).status()).toBe(200) // saved after a short pause
      await page.reload()
      await expect(page.locator('.group__name', { hasText: msg(l, 'project.priority.high') })).toBeVisible()
      const other = await newProject(page, s.slug)
      await page.goto(`/w/${s.slug}/p/${other.id}`)
      await expect(page.locator('.group__name', { hasText: msg(l, 'project.priority.high') })).toHaveCount(0)
    })

    test('an optimistic change jumps back with an error toast when the server refuses', async ({ page }) => {
      const s = await build(page, [unique('Refused')])
      await page.goto(`/w/${s.slug}/p/${s.projectId}`)
      const check = page.getByRole('checkbox', { name: msg(l, 'project.complete', { title: s.tasks[0]!.title }) })
      await refuseNext(page, 'PATCH', new RegExp(`/tasks/${s.tasks[0]!.id}$`))
      await check.click()
      await expect(errorToast(page)).toBeVisible()
      await expect(check).toHaveAttribute('aria-checked', 'false')
    })
  })
}

// Needs 2 000 tasks seeded past the API rate limit (a database seeder for the e2e account) and a
// performance trace; the virtual list itself is covered by resources/js/project/TaskList.spec.ts.
test.fixme('2 000 rows scroll near 60 fps (performance trace)', async () => {})
