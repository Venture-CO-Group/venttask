import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, LOCALES, msg, msgIn, newProject, newTask, track, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.13 (ADR-0026, Figma 167:26646) — "Copy to another workspace…" from the task's ··· menu, in en,
 * hu, de, ru and es, on a desktop (1440×900) and a phone (390×844). The e2e account owns two
 * workspaces: the copy really goes from the first into a project of the second (and is cleaned up
 * there). A "View only" project and a failed copy are routed here; the server's rules (404s, no
 * leak, two phases) are Pest's. Screenshots: test-results/m7-copy/.
 */
test.use({ actionTimeout: 10_000 })

const panel = (page: Page) => page.locator('.panel[role="dialog"]')
const ops = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('projectops', l, `copyWorkspace.${key}`, values)

async function shot(page: Page, name: string, locale: Locale, mobile: boolean) {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m7-copy/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })
}

/**
 * Opens the task in its panel, in the flow's language. The e2e account's language is a profile
 * setting shared by every flow: a page that still comes in the previous one is loaded again.
 */
async function openTask(page: Page, url: string, l: Locale) {
  for (let attempt = 0; attempt < 3; attempt++) {
    await page.goto(url)
    await panel(page).waitFor({ timeout: 5000 }).catch(() => undefined)
    if ((await page.evaluate(() => document.documentElement.lang)) === l && (await panel(page).count()) > 0) break
    await page.waitForTimeout(1000)
  }
  await expect(panel(page)).toBeVisible()
  await expect(page.locator('html')).toHaveAttribute('lang', l)
}

async function moreMenu(page: Page, l: Locale, item: string) {
  await panel(page).getByRole('button', { name: msg(l, 'project.panel.more') }).click()
  await page.getByRole('menuitem', { name: item }).click()
}

/** Both of my workspaces with their ids (the dialog's options carry ids). */
async function twoWorkspaces(page: Page) {
  const source = await workspace(page, 0)
  const target = await workspace(page, 1)
  const all = (await call<{ workspaces: { id: string; slug: string; name: string }[] }>(page, 'GET', '/me/workspaces')).json.workspaces
  return { source: all.find((w) => w.slug === source.slug)!, target: all.find((w) => w.slug === target.slug)! }
}

/**
 * The WCAG audit of the open dialog. Out of scope here (pre-existing, outside this package): the design
 * package's white-on-accent pair (H34), the shell's unread badges and the panel's "Unassigned" summary.
 */
async function auditDialog(page: Page): Promise<string[]> {
  return (await audit(page))
    .filter((v) => !(v.rule === 'color-contrast' && (v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || /shell__badge|tabbar__badge|af__summary/.test(v.target))))
    .map((v) => `[${v.rule}] ${v.target} — ${v.detail}`)
}

const select = (page: Page, testid: string) => page.locator(`[data-testid="${testid}"] select, select[data-testid="${testid}"]`)

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.13 copy to another workspace (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('copies a task with its subtask into a project of my other workspace; Open goes there', async ({ page, isMobile }) => {
      const { source, target } = await twoWorkspaces(page)
      const project = await newProject(page, source.slug)
      const destination = await newProject(page, target.slug, unique('Q1 launches'))
      const task = await newTask(page, source.slug, { title: unique('Translate landing'), project_id: project.id })
      await newTask(page, source.slug, { title: unique('DE'), parent_id: task.id })
      await openTask(page, `/w/${source.slug}/p/${project.id}?task=${task.id}`, l)
      await expect(panel(page)).toBeVisible()

      await moreMenu(page, l, msg(l, 'tasklevel.copyWorkspace.menu'))
      const dialog = page.getByTestId('copy-workspace-dialog')
      await expect(dialog).toBeVisible()
      await expect(dialog).toContainText(task.title)
      await expect(dialog).toContainText(ops(l, 'subtasksCount', { count: 1 }))
      await expect(dialog).toContainText(ops(l, 'infoMentions'))
      // The current workspace is listed but cannot be chosen; the other one is the target.
      await select(page, 'copy-workspace-target').selectOption(target.id)
      await expect(select(page, 'copy-workspace-target').locator(`option[value="${source.id}"]`)).toBeDisabled()
      await select(page, 'copy-workspace-project').selectOption(destination.id)
      await shot(page, 'dialog', l, isMobile)
      expect(await auditDialog(page)).toEqual([])

      await page.getByTestId('copy-workspace-submit').click()
      const toast = page.locator('.vt-toast', { hasText: ops(l, 'done', { workspace: target.name }) })
      await expect(toast).toBeVisible()
      await shot(page, 'done', l, isMobile)

      const board = (await call<{ data: { id: string; title: string; subtasks?: { total: number } }[] }>(page, 'GET', `/api/v1/w/${target.slug}/projects/${destination.id}/tasks`)).json.data
      const copy = board.find((x) => x.title === task.title)!
      expect(copy).toBeTruthy()
      track(target.slug, copy.id)
      expect(copy.subtasks?.total).toBe(1)

      await toast.getByRole('button', { name: ops(l, 'open') }).click()
      await expect(page).toHaveURL(new RegExp(`/w/${target.slug}.*task=${copy.id}`))
      // The copy opens over the target's My Day.
      await expect(page.getByRole('dialog', { name: task.title })).toBeVisible()
    })

    test('a "View only" project blocks inline; a failed copy says so and Retry copies once', async ({ page, isMobile }) => {
      const { source, target } = await twoWorkspaces(page)
      const project = await newProject(page, source.slug)
      const destination = await newProject(page, target.slug, unique('Q1 launches'))
      const task = await newTask(page, source.slug, { title: unique('Budget review'), project_id: project.id })
      // A project of the target I may only view (the e2e account owns both workspaces: routed here).
      await page.route(new RegExp(`/api/v1/w/${target.slug}/copy-destinations$`), async (route) => {
        const response = await route.fetch()
        const json = (await response.json()) as { projects: unknown[] }
        await route.fulfill({ response, json: { projects: [...json.projects, { id: '01JVIEWONLY000000000000000', name: 'Ops board', can_add: false, sections: [] }] } })
      })
      let failures = 1
      await page.route(new RegExp(`/api/v1/w/${source.slug}/tasks/${task.id}/copy-to-workspace$`), async (route) => {
        if (failures-- > 0) return route.fulfill({ status: 503, json: { message: 'x', errors: {}, code: 'unavailable' } })
        return route.continue()
      })
      await openTask(page, `/w/${source.slug}/p/${project.id}?task=${task.id}`, l)
      await moreMenu(page, l, msg(l, 'tasklevel.copyWorkspace.menu'))
      await select(page, 'copy-workspace-target').selectOption(target.id)
      await select(page, 'copy-workspace-project').selectOption('01JVIEWONLY000000000000000')
      await expect(page.getByTestId('copy-workspace-readonly')).toHaveText(ops(l, 'readOnly', { project: 'Ops board' }))
      await expect(page.getByTestId('copy-workspace-submit')).toBeDisabled()
      await shot(page, 'read-only', l, isMobile)
      expect(await auditDialog(page)).toEqual([])

      await select(page, 'copy-workspace-project').selectOption(destination.id)
      await page.getByTestId('copy-workspace-submit').click()
      const failed = page.locator('.vt-toast', { hasText: ops(l, 'failed') })
      await expect(failed).toBeVisible()
      await expect(failed).toContainText(ops(l, 'failedWhy'))
      await shot(page, 'failed', l, isMobile)
      await failed.getByRole('button', { name: msg(l, 'actions.retry') }).click()
      await expect(page.locator('.vt-toast', { hasText: ops(l, 'done', { workspace: target.name }) })).toBeVisible()

      const copies = (await call<{ data: { id: string; title: string }[] }>(page, 'GET', `/api/v1/w/${target.slug}/projects/${destination.id}/tasks`)).json.data.filter((x) => x.title === task.title)
      expect(copies).toHaveLength(1)
      track(target.slug, copies[0]!.id)
    })

    test('the dialog passes the WCAG audit in the light theme too', async ({ page, isMobile }) => {
      const { source, target } = await twoWorkspaces(page)
      const project = await newProject(page, source.slug)
      const task = await newTask(page, source.slug, { title: unique('Light'), project_id: project.id })
      expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'light' })).status).toBe(200)
      try {
        await openTask(page, `/w/${source.slug}/p/${project.id}?task=${task.id}`, l)
        await moreMenu(page, l, msg(l, 'tasklevel.copyWorkspace.menu'))
        await select(page, 'copy-workspace-target').selectOption(target.id)
        await expect(page.getByTestId('copy-workspace-dialog')).toBeVisible()
        await page.waitForTimeout(400)
        await shot(page, 'dialog-light', l, isMobile)
        expect(await auditDialog(page)).toEqual([])
      } finally {
        await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
      }
    })
  })
}
