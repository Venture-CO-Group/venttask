import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, LOCALES, msg, newProject, newTask, refuseNext, trackProject, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.5 (spec 23.5) — T6 templates: the entry points (Figma 143:22216: "New task ▾", the project
 * header's ▾ menu), "Save as template" (143:22557) and the New project gallery (143:22798), in en, hu,
 * de, ru and es, on a desktop (1440×900) and a phone (390×844), with the WCAG audit on every new
 * surface in both themes. Screenshots: test-results/m6-templates/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-templates/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png` })
}

const madeTemplates: { slug: string; id: string }[] = []
async function forgetTemplates(page: Page) {
  while (madeTemplates.length > 0) {
    const { slug, id } = madeTemplates.pop()!
    await call(page, 'DELETE', `/api/v1/w/${slug}/project-templates/${id}`).catch(() => undefined)
  }
}

/** A project with two sections, a task with a subtask and a due date. */
async function source(page: Page, slug: string) {
  const project = await newProject(page, slug, unique('Website relaunch'))
  const s1 = (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${slug}/projects/${project.id}/sections`, { name: 'Design' }, { 'Idempotency-Key': crypto.randomUUID() })).json.data.id
  await call(page, 'POST', `/api/v1/w/${slug}/projects/${project.id}/sections`, { name: 'Go live' }, { 'Idempotency-Key': crypto.randomUUID() })
  const task = await newTask(page, slug, { title: unique('Sitemap'), project_id: project.id, section_id: s1, due_on: '2026-12-03' })
  await newTask(page, slug, { title: 'Pages', parent_id: task.id })
  return { project, section: s1, task }
}

const dialog = (page: Page) => page.locator('.vt-modal__panel')

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.5 templates (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => {
      await forgetTemplates(page)
      await cleanUp(page)
    })

    test('save a project as a template from its header menu, then start a new project from it in the gallery — with an Undo', async ({ page, isMobile }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      const src = await source(page, ws.slug)
      const name = unique('Launch kit')

      await page.goto(`/w/${ws.slug}/p/${src.project.id}`)
      await page.getByTestId('project-header-menu').click()
      await page.getByTestId('header-menu-template').click()
      await expect(page.getByTestId('save-template')).toBeVisible()
      await expect(page.getByTestId('save-template')).toContainText(msg(l, 'templates.save.tasksCount', { sections: 2, tasks: 1 }))
      await expect(page.getByTestId('save-template')).toContainText(msg(l, 'templates.save.neverNote'))
      await page.getByTestId('save-template-name').fill(name)
      await page.getByTestId('save-template-personal').click()
      await shot(page, 'save-dialog', l, isMobile)
      const saved = page.waitForResponse((r) => r.url().endsWith(`/projects/${src.project.id}/templates`) && r.request().method() === 'POST')
      await page.getByTestId('save-template-submit').click()
      const body = (await (await saved).json()) as { data: { id: string; scope: string } }
      madeTemplates.push({ slug: ws.slug, id: body.data.id })
      expect(body.data.scope).toBe('personal')
      await expect(page.getByTestId('save-template')).toHaveCount(0)

      // The gallery: the sidebar's + on a desktop, the Projects page's + on a phone.
      if (isMobile) {
        await page.goto(`/w/${ws.slug}/projects`)
        await page.getByTestId('projects-new').click()
      } else {
        await page.getByTestId('sidebar-new-project').click()
      }
      await expect(page.getByTestId('new-project')).toBeVisible()
      await page.getByTestId('new-project-source-mine').click()
      await page.getByTestId('template-search').fill(name)
      const cardEl = page.getByTestId(`template-card-${body.data.id}`)
      await expect(cardEl).toHaveAttribute('aria-checked', 'true')
      await cardEl.focus()
      await expect(cardEl.getByTestId('template-preview')).toContainText('Design')
      await shot(page, 'gallery', l, isMobile)
      await page.getByTestId('template-start').fill('2027-01-04')
      await page.getByTestId('template-use').click()
      await page.waitForURL((url) => /\/p\/[0-9A-Z]{26}/.test(url.pathname) && !url.pathname.includes(src.project.id))
      const created = page.url().match(/\/p\/([0-9A-Z]{26})/)![1]!
      trackProject(ws.slug, created)
      expect(created).not.toBe(src.project.id)
      await expect(page.getByText(src.task.title).first()).toBeVisible()
      const board = (await call<{ data: { title: string; due_on: string | null }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${created}/tasks`)).json.data
      expect(board.find((t) => t.title === src.task.title)?.due_on).toBe('2027-01-04')

      // The Undo takes the new project away (to the trash).
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect.poll(async () => (await call(page, 'GET', `/api/v1/w/${ws.slug}/projects/${created}`)).status).toBe(404)
    })

    test('"New task ▾" puts a task template at the top, opens it, undoes it; a refusal takes the row back', async ({ page, isMobile }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      const src = await source(page, ws.slug)
      const name = unique('Bug report')
      const tpl = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/tasks/${src.task.id}/templates`, { name, scope: 'personal' }, { 'Idempotency-Key': crypto.randomUUID() })
      expect(tpl.status).toBe(201)
      madeTemplates.push({ slug: ws.slug, id: tpl.json.data.id })
      const target = await newProject(page, ws.slug, unique('Target'))

      await page.goto(`/w/${ws.slug}/p/${target.id}`)
      await page.getByTestId('project-new-task-more').click()
      const menu = page.getByTestId('context-menu')
      // M6.10 (Figma 156:25999): Blank task, the templates, "Manage task templates…".
      await expect(menu.getByTestId('new-task-blank')).toBeVisible()
      await expect(menu.getByTestId('new-task-manage')).toBeVisible()
      await expect(page.getByTestId(`new-task-template-${tpl.json.data.id}`)).toContainText(msg(l, 'templates.menu.subtasks', { count: 1 }))
      await shot(page, 'new-task-menu', l, isMobile)
      await page.getByTestId(`new-task-template-${tpl.json.data.id}`).click()
      await expect(page.locator('.panel[role="dialog"]')).toBeVisible()
      await expect.poll(async () => (await call<{ data: { title: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${target.id}/tasks`)).json.data.map((t) => t.title)).toEqual([src.task.title])
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect.poll(async () => (await call<{ data: unknown[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${target.id}/tasks`)).json.data.length).toBe(0)

      // Refused: the optimistic row goes away and an error toast says so (rule 6).
      await page.keyboard.press('Escape')
      await refuseNext(page, 'POST', /\/apply-template$/)
      await page.getByTestId('project-new-task-more').click()
      await page.getByTestId(`new-task-template-${tpl.json.data.id}`).click()
      await expect(errorToast(page)).toContainText(msg(l, 'templates.menu.failed'))
      await expect(page.getByText(src.task.title)).toHaveCount(0)
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`the save dialog, the gallery and the "New task ▾" menu pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(90_000)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const ws = await workspace(page)
          const src = await source(page, ws.slug)
          const tpl = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/tasks/${src.task.id}/templates`, { name: unique('Audit template'), scope: 'personal' }, { 'Idempotency-Key': crypto.randomUUID() })
          madeTemplates.push({ slug: ws.slug, id: tpl.json.data.id })
          const found: string[] = []
          const check = async (name: string) => {
            await page.waitForTimeout(400)
            for (const v of await audit(page)) {
              const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
              if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
              found.push(`${name}: [${v.rule}] ${v.target} — ${v.detail}`)
            }
            await shot(page, `audit-${name}`, l, isMobile, theme)
          }
          await page.goto(`/w/${ws.slug}/p/${src.project.id}`)
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await page.getByTestId('project-new-task-more').click()
          await expect(page.getByTestId('context-menu')).toBeVisible()
          await check('new-task-menu')
          await page.keyboard.press('Escape')
          await page.getByTestId('project-header-menu').click()
          await page.getByTestId('header-menu-template').click()
          await expect(page.getByTestId('save-template')).toBeVisible()
          await check('save-dialog')
          await page.keyboard.press('Escape')
          await expect(page.getByTestId('save-template')).toHaveCount(0)
          if (isMobile) await page.goto(`/w/${ws.slug}/projects`)
          await page.getByTestId(isMobile ? 'projects-new' : 'sidebar-new-project').click()
          await expect(dialog(page).getByTestId('new-project')).toBeVisible()
          await expect(page.locator('[role="radio"]').first()).toBeVisible()
          await check('gallery')
          await page.getByTestId('new-project-source-blank').click()
          await check('gallery-blank')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
