import { expect, test, type Page } from '@playwright/test'
import { call, cleanUp, track, isoDay, LOCALES, msg, newProject, unique, workspace, useLocale, word, type Locale } from './support/app'

/**
 * M1.4 gate (Figma 112:736, 112:1686, 112:1916) in en, hu, de, ru and es, signed in through ventSSO
 * (tests/e2e/auth.setup.ts). Each flow works in a workspace of its own.
 */
const today = (page: Page) => page.locator('[data-block="today"]')
const rowTitles = (page: Page, block: string) => page.locator(`[data-block="${block}"] .row__title`)

async function quickAdd(page: Page, slug: string, text: string) {
  const { status, json } = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${slug}/quick-add`, { text, literal: [] })
  expect(status).toBe(201)
  track(slug, json.data.id)
}
/** Tasks added through the page itself: tracked from the quick-add response. */
function trackQuickAdds(page: Page, slug: string) {
  page.on('response', async (r) => {
    if (r.request().method() === 'POST' && r.url().endsWith(`/w/${slug}/quick-add`) && r.status() === 201) track(slug, ((await r.json()) as { data: { id: string } }).data.id)
  })
}

for (const locale of LOCALES) {
  test.describe(`my day and quick add (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, locale as Locale)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('Q → title → Enter in ≤ 10 s; the task shows up in Today', async ({ page }) => {
      const ws = await workspace(page)
      await newProject(page, ws.slug)
      trackQuickAdds(page, ws.slug)
      await page.goto(`/w/${ws.slug}`)
      const title = unique('Call')
      const started = Date.now()
      await page.locator('body').click({ position: { x: 1, y: 1 } })
      await page.keyboard.press('q')
      // On My Day, Q jumps to the page's own quick add line (elsewhere it opens it in a dialog).
      const input = page.getByRole('textbox', { name: msg(locale as Locale, 'myDay.quickAdd.label') })
      await expect(input).toBeFocused()
      await input.fill(title)
      await input.press('Enter')
      await expect(rowTitles(page, 'today').filter({ hasText: title })).toBeVisible()
      expect(Date.now() - started).toBeLessThan(10_000)
    })

    test('typed date / #project / @name / !! turn into chips; Backspace turns one back into text', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const members = await call<{ data: { name: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/members`)
      const person = members.json.data[0]!.name.split(/\s+/)[0]!
      trackQuickAdds(page, ws.slug)
      await page.goto(`/w/${ws.slug}`)
      const input = page.getByRole('textbox', { name: msg(locale as Locale, 'myDay.quickAdd.label') })
      const name = unique('Ship')
      const text = `${name} ${word(locale as Locale, 'tomorrow')} #${project.name.split(' ')[1]} @${person} !!`
      await input.fill(text)
      const chips = page.locator('.quick__chips .chip')
      await expect(chips).toHaveCount(4)
      await expect(page.locator('.quick__chips .chip[data-type="priority"]')).toBeVisible()
      await input.press('End')
      await input.press('Backspace')
      await expect(chips).toHaveCount(3)
      await expect(input).toHaveValue(text)
      await input.press('Enter')
      await expect(input).toHaveValue('')
      // Tomorrow lands in "Next 7 days": due tomorrow, in the project, the priority kept as text.
      const day = await call<{ blocks: { next: { title: string; due_date: string; priority: string; project: { id: string } | null }[] } }>(page, 'GET', `/api/v1/me/day?workspace=all`)
      const added = day.json.blocks.next.find((x) => x.title.startsWith(name))
      expect(added).toMatchObject({ due_date: isoDay(1), priority: 'none', project: { id: project.id } })
      expect(added!.title).toBe(`${name} !!`)
    })

    test('All workspaces shows every membership with workspace tags; one workspace narrows it', async ({ page, isMobile }) => {
      const a = await workspace(page, 0)
      const b = await workspace(page, 1)
      await newProject(page, a.slug)
      await newProject(page, b.slug)
      const inA = unique('Alpha task')
      const inB = unique('Bravo task')
      await quickAdd(page, a.slug, inA)
      await quickAdd(page, b.slug, inB)

      await page.goto(`/w/${a.slug}`)
      await expect(rowTitles(page, 'today').filter({ hasText: inA })).toBeVisible()
      await expect(rowTitles(page, 'today').filter({ hasText: inB })).toBeVisible()
      // Phones hide the workspace tag (UI/UX 5.1 mobile); the filter still narrows.
      if (!isMobile) await expect(today(page).locator('.row', { hasText: inB }).locator('.tag', { hasText: b.name })).toBeVisible()

      await page.locator('.day__head .tool').click()
      await page.getByRole('menuitem', { name: a.name }).click()
      await expect(rowTitles(page, 'today').filter({ hasText: inA })).toBeVisible()
      await expect(rowTitles(page, 'today').filter({ hasText: inB })).toHaveCount(0)
    })

    test('"Do today" keeps the due date; a plan from yesterday is marked as carried', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const due = isoDay(20)
      const title = unique('Report')
      const me = (await call<{ data: { sub: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/members`)).json.data[0]!.sub
      const created = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/tasks`, { title, project_id: project.id, due_on: due, assignee_sub: me })
      expect(created.status).toBe(201)
      const carried = unique('Carried')
      const old = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/tasks`, { title: carried, project_id: project.id })
      expect((await call(page, 'PUT', `/api/v1/w/${ws.slug}/tasks/${old.json.data.id}/my-day`, { date: isoDay(-1) })).status).toBe(200)

      await page.goto(`/w/${ws.slug}`)
      await expect(today(page).locator('.row', { hasText: carried }).locator('.tag--carried')).toBeVisible()
      const later = page.locator('[data-block="later"]')
      if ((await later.locator('.row').count()) === 0) await later.locator('.block__toggle').click()
      await later.locator('.row', { hasText: title }).getByRole('button', { name: msg(locale as Locale, 'myDay.doTodayTask', { title }) }).click()
      await expect(rowTitles(page, 'today').filter({ hasText: title })).toBeVisible()
      const task = await call<{ data: { due_on: string } }>(page, 'GET', `/api/v1/w/${ws.slug}/tasks/${created.json.data.id}`)
      expect(task.json.data.due_on).toBe(due)
    })

    test('a ticked task slides into the done group; the momentum line follows (3 of 8, then 8 of 8)', async ({ page }) => {
      const ws = await workspace(page)
      await newProject(page, ws.slug)
      const narrow = async () => {
        if (await page.locator('.day__head .tool').isVisible()) {
          await page.locator('.day__head .tool').click()
          await page.getByRole('menuitem', { name: ws.name }).click()
        }
      }
      // The workspace is reused run after run: the line moves by what this flow adds and ticks
      // (0/0, 3/8 and 8/8 as absolute states: resources/js/components/MomentumLine.spec.ts).
      const bar = page.getByRole('progressbar')
      const read = async () => [Number(await bar.getAttribute('aria-valuenow')), Number(await bar.getAttribute('aria-valuemax'))]
      await page.goto(`/w/${ws.slug}`)
      await narrow()
      await expect(bar).toBeAttached()
      const titles = Array.from({ length: 8 }, (_, i) => unique(`Step ${i + 1}`))
      for (const t of titles) await quickAdd(page, ws.slug, t)
      await page.reload()
      await narrow()
      await expect(rowTitles(page, 'today').filter({ hasText: titles[7]! })).toBeVisible()
      const [done0, total0] = await read()
      for (const t of titles.slice(0, 3)) {
        await today(page).locator('.row:not(.is-done)', { hasText: t }).getByRole('checkbox').click()
        await expect(page.locator('.row.is-done', { hasText: t })).toBeVisible()
      }
      await expect(bar).toHaveAttribute('aria-valuenow', String(done0! + 3))
      await expect(bar).toHaveAttribute('aria-valuemax', String(total0))
      for (const t of titles.slice(3)) {
        await today(page).locator('.row:not(.is-done)', { hasText: t }).getByRole('checkbox').click()
        await expect(page.locator('.row.is-done', { hasText: t })).toBeVisible()
      }
      await expect(bar).toHaveAttribute('aria-valuenow', String(done0! + 8))
    })
  })
}
