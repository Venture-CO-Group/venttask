import { expect, test, type Page, type Route } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, getTask, LOCALES, msg, mySub, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.2a (ADR-0027, Figma 182:28544) — several assignees on a task, in en, hu, de, ru and es, on a
 * desktop (1440×900: the picker in a popover) and a phone (390×844: the bottom sheet).
 *
 * The e2e account is the only real member of its workspace: assigning myself goes to the real
 * backend (PUT …/assignees with If-Match); the two extra people (Bence, Kata) are added to the
 * member list by routing, and the writes that name them are answered here — the screen's behaviour
 * (order, primary, stacks, keyboard reorder) is what this flow checks; the server's rules are Pest's.
 * Screenshots: test-results/m7-assignees/.
 */
test.use({ actionTimeout: 10_000 })

const PEOPLE = [
  { sub: 'e2e-bence', name: 'Bence Szabó', role: 'member', away: null },
  { sub: 'e2e-kata', name: 'Kata Tóth', role: 'member', away: null },
]

async function shot(page: Page, name: string, locale: Locale, mobile: boolean) {
  await page.waitForTimeout(300)
  await page.screenshot({ path: `test-results/m7-assignees/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })
}

/** The task as this flow knows it: the real one, with the list the routed writes gave it. */
interface Known {
  id: string
  assignees: string[]
  version: number
}

/** Two more people in the workspace, and the writes and reads that name them answered here. */
async function withTwoMorePeople(page: Page, known: Known, puts: string[][]) {
  await page.route(/\/api\/v1\/w\/[^/]+\/members$/, async (route) => {
    const response = await route.fetch()
    const json = (await response.json()) as { data: unknown[] }
    await route.fulfill({ response, json: { ...json, data: [...json.data, ...PEOPLE] } })
  })
  const patch = (task: Record<string, unknown>) => ({ ...task, assignees: known.assignees, assignee_sub: known.assignees[0] ?? null, version: known.version })
  await page.route(new RegExp(`/api/v1/w/[^/]+/tasks/${known.id}/assignees$`), async (route: Route) => {
    const list = (route.request().postDataJSON() as { assignees: string[] }).assignees
    puts.push(list)
    expect(route.request().headers()['if-match']).toBe(`"${known.version}"`)
    const real = await route.fetch({ method: 'GET', url: route.request().url().replace(/\/assignees$/, '') })
    known.assignees = list
    known.version += 1
    await route.fulfill({ status: 200, json: { data: patch(((await real.json()) as { data: Record<string, unknown> }).data) }, headers: { ETag: `"${known.version}"` } })
  })
  await page.route(new RegExp(`/api/v1/w/[^/]+/tasks/${known.id}$`), async (route) => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    const json = (await response.json()) as { data: Record<string, unknown> }
    await route.fulfill({ response, json: { ...json, data: patch(json.data) } })
  })
  await page.route(/\/api\/v1\/w\/[^/]+\/projects\/[0-9A-Z]{26}\/tasks(\?.*)?$/, async (route) => {
    const response = await route.fetch()
    const json = (await response.json()) as { data: Record<string, unknown>[] }
    await route.fulfill({ response, json: { ...json, data: json.data.map((t) => (t.id === known.id ? patch(t) : t)) } })
  })
}

const rowOf = (page: Page, id: string) => page.locator(`[data-task-id="${id}"]`)
const picker = (page: Page) => page.getByTestId('assignees-picker')
const selectedOrder = (page: Page) => picker(page).getByTestId('assignee-row').evaluateAll((rows) => rows.map((r) => (r as HTMLElement).dataset.assigneeRow))

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.2a multiple assignees (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('assign two people, reorder them from the keyboard, the stack on the list and the board', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const me = await mySub(page, ws.slug)
      const myName = (await call<{ data: { sub: string; name: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/members`)).json.data.find((m) => m.sub === me)!.name
      const project = await newProject(page, ws.slug, unique('Assignees'))
      const task = await newTask(page, ws.slug, { title: unique('Translate landing'), project_id: project.id })

      // 1. The real backend: I assign myself from the list row (PUT …/assignees, If-Match).
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      const row = rowOf(page, task.id)
      await row.getByTestId('assignees-trigger').click()
      await expect(picker(page)).toBeVisible()
      const saved = page.waitForResponse((r) => r.url().endsWith(`/tasks/${task.id}/assignees`) && r.request().method() === 'PUT')
      if (isMobile) await picker(page).locator(`[data-testid="assignee-option"][data-sub="${me}"] label.vt-check`).click()
      else await picker(page).getByTestId('assign-me').click()
      expect((await saved).status()).toBe(200)
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).assignees).toEqual([me])
      await expect(picker(page).getByTestId('assignee-primary')).toHaveText(msg(l, 'project.assignees.primary'))

      // 2. Two more people: ticking adds each at the end, the first stays primary.
      const fresh = await getTask(page, ws.slug, task.id)
      const known: Known = { id: task.id, assignees: [me], version: fresh.version as number }
      const puts: string[][] = []
      await withTwoMorePeople(page, known, puts)
      await page.reload()
      await row.getByTestId('assignees-trigger').click()
      await picker(page).locator('[data-testid="assignee-option"][data-sub="e2e-bence"] label.vt-check').click()
      await expect.poll(() => selectedOrder(page)).toEqual([me, 'e2e-bence'])
      await picker(page).locator('[data-testid="assignee-option"][data-sub="e2e-kata"] label.vt-check').click()
      await expect.poll(() => selectedOrder(page)).toEqual([me, 'e2e-bence', 'e2e-kata'])
      await shot(page, 'picker', l, isMobile)

      // 3. Reorder from the keyboard: Kata's handle, ↑ twice → Kata is the primary (every drag has a key).
      const kata = picker(page).locator('[data-assignee-handle="e2e-kata"]')
      await kata.focus()
      await page.keyboard.press('ArrowUp')
      await expect.poll(() => selectedOrder(page)).toEqual([me, 'e2e-kata', 'e2e-bence'])
      await page.keyboard.press('ArrowUp')
      await expect.poll(() => selectedOrder(page)).toEqual(['e2e-kata', me, 'e2e-bence'])
      await expect(picker(page).getByTestId('assignee-row').first()).toHaveClass(/is-primary/)
      await expect(picker(page).locator('[aria-live="polite"]')).toHaveText(msg(l, 'project.assignees.moved', { name: 'Kata Tóth', position: 1, count: 3 }))
      // Alt+↓ on the row moves Kata back one place.
      await picker(page).locator('[data-assignee-row="e2e-kata"]').press('Alt+ArrowDown')
      await expect.poll(() => selectedOrder(page)).toEqual([me, 'e2e-kata', 'e2e-bence'])
      expect(puts.at(-1)).toEqual([me, 'e2e-kata', 'e2e-bence'])

      // The picker passes the WCAG audit (names, targets, contrast) — open, on both screens.
      // Out of scope here: the shared components' own contrast (.vt-*) and the shell's unread badges in the sidebar and the phone tab bar (pre-existing, outside this package).
      const found = (await audit(page)).filter((v) => !(v.rule === 'color-contrast' && /\.vt-|shell__badge|tabbar__badge/.test(v.target)))
      expect(found.map((v) => `[${v.rule}] ${v.target} — ${v.detail}`)).toEqual([])

      // Close (phone: Done; desktop: Esc) — the list row shows the stack, the primary first.
      if (isMobile) await page.getByTestId('assignees-done').click()
      else await page.keyboard.press('Escape')
      await expect(picker(page)).toHaveCount(0)
      const stack = row.getByTestId('assignee-stack')
      await expect(stack.locator('.vt-avatar-stack__item')).toHaveCount(3)
      await expect(row.locator('.vt-avatar-stack')).toHaveAttribute('aria-label', msg(l, 'project.assignees.stack', { primary: myName, others: 2 }))
      await shot(page, 'list', l, isMobile)

      // 4. The board card: the same stack, the primary first.
      await page.goto(`/w/${ws.slug}/p/${project.id}/board`)
      const card = page.locator(`[data-card-id="${task.id}"]`)
      await expect(card.getByTestId('assignee-stack').locator('.vt-avatar-stack__item')).toHaveCount(3)
      await expect(card.getByTestId('assignee-stack').locator('.vt-avatar-stack__item').nth(1)).toHaveAttribute('aria-label', 'Kata Tóth')
      await shot(page, 'board', l, isMobile)

      // 5. Removing the primary promotes the next one.
      await card.getByTestId('assignees-trigger').click()
      await picker(page).getByRole('button', { name: msg(l, 'project.assignees.remove', { name: myName }) }).click()
      await expect.poll(() => selectedOrder(page)).toEqual(['e2e-kata', 'e2e-bence'])
      expect(puts.at(-1)).toEqual(['e2e-kata', 'e2e-bence'])
    })

    test('a refused write puts the list back with a Retry toast (rule 6)', async ({ page }) => {
      const ws = await workspace(page)
      const me = await mySub(page, ws.slug)
      const project = await newProject(page, ws.slug, unique('Assignees'))
      const task = await newTask(page, ws.slug, { title: unique('Budget table'), project_id: project.id })
      await page.goto(`/w/${ws.slug}/p/${project.id}`)

      let refused = false
      await page.route(new RegExp(`/tasks/${task.id}/assignees$`), async (route) => {
        if (refused) return route.continue()
        refused = true
        await route.fulfill({ status: 500, json: { message: 'nope', code: 'server_error', errors: {} } })
      })
      await rowOf(page, task.id).getByTestId('assignees-trigger').click()
      await picker(page).locator(`[data-testid="assignee-option"][data-sub="${me}"] label.vt-check`).click()
      const toast = page.locator('.vt-toast--error')
      await expect(toast).toContainText(msg(l, 'project.assignees.failed'))
      await expect.poll(() => selectedOrder(page)).toEqual([])
      // Retry: the same list again, this time through to the server.
      await toast.getByRole('button', { name: msg(l, 'project.assignees.retry') }).click()
      await expect.poll(async () => (await getTask(page, ws.slug, task.id)).assignees).toEqual([me])
    })
  })
}
