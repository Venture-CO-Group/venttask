import { expect, test, type Page } from '@playwright/test'
import { call, cleanUp, LOCALES, msg, newProject, newTask, track, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M5.4 (Figma 122:11405–122:12114) on a 390×844 phone, in en, hu, de, ru and es: every tab leads
 * somewhere, + is quick add in a bottom sheet, a long press lifts a board card (the edge of the
 * screen changes column). Installing as an app: pwa.spec.ts.
 */
/**
 * A finger on the card: the phone project runs WebKit, whose Playwright has no touch-move API, so
 * the pointer events a touch screen sends are dispatched as the browser would (pointerType touch).
 */
async function touchDrag(page: Page, cardId: string, to: { x: number; y: number }, holdMs: number) {
  await page.evaluate(
    async ([id, x, y, hold]) => {
      const card = document.querySelector<HTMLElement>(`[data-card-id="${id}"]`)!
      const r = card.getBoundingClientRect()
      const from = { x: r.left + r.width / 2, y: r.top + r.height / 2 }
      const at = (p: { x: number; y: number }) => ({ bubbles: true, cancelable: true, pointerType: 'touch', isPrimary: true, button: 0, clientX: p.x, clientY: p.y })
      const wait = (ms: number) => new Promise((done) => setTimeout(done, ms))
      card.dispatchEvent(new PointerEvent('pointerdown', at(from)))
      await wait(550) // the long press
      for (let i = 1; i <= 10; i++) window.dispatchEvent(new PointerEvent('pointermove', at({ x: from.x + ((x - from.x) * i) / 10, y: from.y + ((y - from.y) * i) / 10 })))
      await wait(hold) // held at the edge: the columns scroll under the card
      window.dispatchEvent(new PointerEvent('pointermove', at({ x, y })))
      window.dispatchEvent(new PointerEvent('pointerup', at({ x, y })))
    },
    [cardId, to.x, to.y, holdMs] as const,
  )
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`mobile and PWA (${locale})`, () => {
    test.beforeEach(async ({ page, isMobile }) => {
      test.skip(!isMobile, 'phone layout')
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('the Projects tab lists my projects and opens one', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      await page.goto(`/w/${ws.slug}`)
      await page.getByRole('navigation', { name: msg(l, 'shell.nav.tabs') }).getByRole('link', { name: msg(l, 'nav.projects') }).click()
      await expect(page).toHaveURL(new RegExp(`/w/${ws.slug}/projects$`))
      await expect(page.getByRole('heading', { name: msg(l, 'nav.projects') })).toBeVisible()
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      await page.getByRole('link', { name: new RegExp(project.name) }).click()
      await expect(page).toHaveURL(new RegExp(`/p/${project.id}`))
      await expect(page.locator('.shell__tabbar a[aria-current="page"]')).toHaveText(msg(l, 'nav.projects'))
    })

    test('+ opens quick add as a bottom sheet and adds the task', async ({ page }) => {
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}`)
      await page.getByTestId('tab-add').click()
      const sheet = page.locator('[role="dialog"][data-side="bottom"]')
      await expect(sheet).toBeVisible()
      const title = unique('Phone task')
      await sheet.locator('.quick__input').fill(title)
      const created = page.waitForResponse((r) => r.request().method() === 'POST' && /\/api\/v1\/w\/[^/]+\/quick-add$/.test(new URL(r.url()).pathname))
      await sheet.locator('.quick__input').press('Enter')
      const response = await created
      expect(response.status()).toBe(201)
      const id = ((await response.json()) as { data: { id: string; title: string } }).data
      track(ws.slug, id.id)
      expect(id.title).toBe(title)
    })

    test('a long press lifts a card; held at the edge of the screen it moves to the next column', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const section = async (name: string) => (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/sections`, { name })).json.data.id
      const todo = await section('To do')
      const doing = await section('Doing')
      const task = await newTask(page, ws.slug, { title: unique('Swipe'), project_id: project.id, section_id: todo })

      await page.goto(`/w/${ws.slug}/p/${project.id}/board`)
      await expect(page.getByText(msg(l, 'project.board.touchHint'))).toBeVisible()
      const card = await page.locator(`[data-card-id="${task.id}"]`).boundingBox()
      expect(card).toBeTruthy()
      const width = page.viewportSize()!.width
      await touchDrag(page, task.id, { x: width - 8, y: card!.y + card!.height / 2 }, 1200)

      const moved = page.locator(`[data-column-id="${doing}"] [data-card-id="${task.id}"]`)
      await expect(moved).toBeAttached()
      await page.waitForLoadState('networkidle')
      await page.reload() // saved, not only shown
      await expect(moved).toBeAttached()
    })
  })
}
