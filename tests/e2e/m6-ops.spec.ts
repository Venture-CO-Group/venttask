import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, LOCALES, msg, msgIn, newProject, newTask, trackProject, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.10 part 4 — the M6.5 gaps (Figma 156:25994, dev notes 156:26360): the template manager from
 * "New task ▾" (rename inline, duplicate, edit content, delete with Undo), "Save as template…" from
 * the task panel's ··· (This project, include boxes, the toast's Open), the header ··· with
 * "Duplicate project…" (date shift) and "Export…" (a CSV download), in en, hu, de, ru and es, on a
 * desktop and a phone, with the WCAG audit on the new dialogs in both themes.
 * Screenshots: test-results/m6-ops/.
 */
test.use({ actionTimeout: 10_000 })

const ops = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('projectops', l, key, values)
const dialog = (page: Page) => page.locator('.vt-modal__panel')
const panel = (page: Page) => page.locator('.panel[role="dialog"]')

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-ops/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png` })
}

const madeTemplates: { slug: string; id: string }[] = []
async function forgetTemplates(page: Page, slug: string) {
  const list = await call<{ data: { id: string; name: string }[] }>(page, 'GET', `/api/v1/w/${slug}/project-templates?kind=task`)
  for (const t of list.json.data ?? []) if (madeTemplates.some((m) => m.id === t.id) || t.name.startsWith('E2E')) await call(page, 'DELETE', `/api/v1/w/${slug}/project-templates/${t.id}`).catch(() => undefined)
  madeTemplates.length = 0
}

/** A project with a section, a task with two subtasks and a due date three days ahead. */
async function source(page: Page, slug: string) {
  const project = await newProject(page, slug, unique('Website relaunch'))
  const section = (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${slug}/projects/${project.id}/sections`, { name: 'Design' }, { 'Idempotency-Key': crypto.randomUUID() })).json.data.id
  const due = new Date(Date.now() + 3 * 86_400_000).toISOString().slice(0, 10)
  const task = await newTask(page, slug, { title: unique('Landing page section'), project_id: project.id, section_id: section, due_on: due })
  await newTask(page, slug, { title: 'Copy', parent_id: task.id })
  await newTask(page, slug, { title: 'Visuals', parent_id: task.id })
  return { project, section, task }
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.10 templates & project ops (${locale})`, () => {
    let slug = ''
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
      slug = (await workspace(page)).slug
    })
    test.afterEach(async ({ page }) => {
      await forgetTemplates(page, slug)
      await cleanUp(page)
    })

    test('save a task as a template from the panel ···, then manage it: rename, duplicate, edit content, delete with Undo', async ({ page, isMobile }) => {
      test.setTimeout(120_000)
      const src = await source(page, slug)
      await page.goto(`/w/${slug}/p/${src.project.id}?task=${src.task.id}`)
      await expect(panel(page)).toBeVisible()
      await panel(page).getByRole('button', { name: msg(l, 'project.panel.more') }).click()
      await page.getByRole('menuitem', { name: msg(l, 'templates.taskMenu.saveAsTemplate') }).click()
      const save = page.getByTestId('save-task-template')
      await expect(save).toBeVisible()
      await expect(save).toContainText(ops(l, 'save.dueDays', { days: 3 }))
      await shot(page, 'save-task-template', l, isMobile)
      const name = unique('E2E Landing')
      await page.getByTestId('save-template-name').fill(name)
      await page.getByTestId('save-template-submit').click()
      const saved = page.locator('.vt-toast').filter({ hasText: ops(l, 'save.saved') })
      await expect(saved).toBeVisible()

      // The toast's Open: the template manager, on it.
      await saved.getByRole('button', { name: ops(l, 'save.open') }).click()
      const manager = page.getByTestId('template-manager')
      await expect(manager).toBeVisible()
      await expect(dialog(page)).toContainText(ops(l, 'manager.title', { project: src.project.name }))
      const row = manager.getByTestId('template-row').filter({ hasText: name })
      await expect(row).toContainText(ops(l, 'manager.subtasks', { count: 2 }))
      await expect(row).toContainText(ops(l, 'manager.used', { count: 0 }))
      await shot(page, 'template-manager', l, isMobile)

      // Rename inline.
      await row.getByTestId('template-more').click()
      await page.getByTestId('template-rename').click()
      await manager.getByTestId('template-rename-input').fill(`${name} v2`)
      await manager.getByTestId('template-rename-save').click()
      // The row whose ··· is named exactly after it (a copy's name contains the original's).
      const moreOf = (n: string) => page.getByRole('button', { name: ops(l, 'manager.more', { name: n }), exact: true })
      const renamed = manager.getByTestId('template-row').filter({ has: moreOf(`${name} v2`) })
      await expect(renamed).toHaveCount(1)

      // Duplicate.
      await renamed.getByTestId('template-more').click()
      await page.getByTestId('template-duplicate').click()
      await expect(manager.getByTestId('template-row').filter({ hasText: ops(l, 'manager.copyName', { name: `${name} v2` }) })).toHaveCount(1)

      // Edit content: a draft task — a third subtask.
      await renamed.getByTestId('template-more').click()
      await page.getByTestId('template-content').click()
      await expect(page.getByTestId('template-content-title')).toBeVisible()
      await page.getByTestId('template-content-add').click()
      await page.getByTestId('template-content-subtask').last().fill('QA')
      await shot(page, 'template-content', l, isMobile)
      await page.getByTestId('template-content-save').click()
      await expect(renamed).toContainText(ops(l, 'manager.subtasks', { count: 3 }))

      // Delete with Undo (10 s).
      await renamed.getByTestId('template-more').click()
      await page.getByTestId('template-delete').click()
      await expect(renamed).toHaveCount(0)
      await page.locator('.vt-toast').filter({ hasText: ops(l, 'manager.deleted', { name: `${name} v2` }) }).getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(manager.getByTestId('template-row').filter({ has: moreOf(`${name} v2`) })).toHaveCount(1, { timeout: 10_000 })
    })

    test('"New task ▾" ends with "Manage task templates…"; the header ··· duplicates the project with a date shift and exports a CSV', async ({ page, isMobile }) => {
      test.setTimeout(120_000)
      const src = await source(page, slug)
      await page.goto(`/w/${slug}/p/${src.project.id}`)
      await page.getByTestId('project-new-task-more').click()
      await page.getByTestId('new-task-manage').click()
      await expect(page.getByTestId('template-manager')).toBeVisible()
      await page.keyboard.press('Escape')
      await expect(page.getByTestId('template-manager')).toHaveCount(0)

      // The header ··· (Figma 156:26128).
      await page.getByTestId('project-header-menu').click()
      for (const id of ['header-menu-rename', 'header-menu-favorite', 'header-menu-duplicate', 'header-menu-template', 'header-menu-export', 'header-menu-archive', 'header-menu-delete']) {
        await expect(page.getByTestId(id)).toBeVisible()
      }
      await shot(page, 'header-menu', l, isMobile)

      // Export… → CSV, downloaded at once (a small project).
      await page.getByTestId('header-menu-export').click()
      await expect(page.getByTestId('export-project')).toBeVisible()
      await expect(page.getByTestId('export-project')).toContainText(ops(l, 'export.note'))
      await shot(page, 'export', l, isMobile)
      const [download] = await Promise.all([page.waitForEvent('download'), page.getByTestId('export-submit').click()])
      expect(download.suggestedFilename()).toMatch(/\.csv$/)

      // Duplicate project… with the dates shifted to a chosen start.
      await page.getByTestId('project-header-menu').click()
      await page.getByTestId('header-menu-duplicate').click()
      await expect(page.getByTestId('duplicate-project')).toBeVisible()
      await expect(page.getByTestId('duplicate-project-name')).toHaveValue(ops(l, 'manager.copyName', { name: src.project.name }))
      await page.getByTestId('duplicate-project-dates').click()
      await page.getByTestId('duplicate-project-start').fill('2027-03-01')
      await shot(page, 'duplicate', l, isMobile)
      await page.getByTestId('duplicate-project-submit').click()
      await page.waitForURL((url) => /\/p\/[0-9A-Z]{26}/.test(url.pathname) && !url.pathname.includes(src.project.id))
      const copyId = /\/p\/([0-9A-Z]{26})/.exec(new URL(page.url()).pathname)![1]!
      trackProject(slug, copyId)
      const board = await call<{ data: { title: string; due_on: string | null; parent_id: string | null }[] }>(page, 'GET', `/api/v1/w/${slug}/projects/${copyId}/tasks`)
      expect(board.json.data.find((t) => t.title === src.task.title)?.due_on).toBe('2027-03-01')
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`the template manager, save-as-template, duplicate and export dialogs pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(120_000)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const src = await source(page, slug)
          const tpl = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${slug}/tasks/${src.task.id}/templates`, { name: unique('E2E Audit'), scope: 'project', project_id: src.project.id }, { 'Idempotency-Key': crypto.randomUUID() })
          madeTemplates.push({ slug, id: tpl.json.data.id })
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
          await page.goto(`/w/${slug}/p/${src.project.id}`)
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await page.getByTestId('project-new-task-more').click()
          await page.getByTestId('new-task-manage').click()
          await expect(page.getByTestId('template-row').first()).toBeVisible()
          await check('template-manager')
          await page.keyboard.press('Escape')
          await page.getByTestId('project-header-menu').click()
          await page.getByTestId('header-menu-duplicate').click()
          await expect(page.getByTestId('duplicate-project')).toBeVisible()
          await check('duplicate')
          await page.keyboard.press('Escape')
          await page.getByTestId('project-header-menu').click()
          await page.getByTestId('header-menu-export').click()
          await expect(page.getByTestId('export-project')).toBeVisible()
          await check('export')
          await page.keyboard.press('Escape')
          await page.goto(`/w/${slug}/p/${src.project.id}?task=${src.task.id}`)
          await panel(page).getByRole('button', { name: msg(l, 'project.panel.more') }).click()
          await page.getByRole('menuitem', { name: msg(l, 'templates.taskMenu.saveAsTemplate') }).click()
          await expect(page.getByTestId('save-task-template')).toBeVisible()
          await check('save-task-template')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
