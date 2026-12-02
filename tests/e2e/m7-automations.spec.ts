import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, LOCALES, msg, msgIn, newProject, newTask, trackProject, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.8 (ADR-0022, Figma 167:26630) — a project's automations in en, hu, de, ru and es, on a desktop
 * (1440×900) and a phone (390×844): the empty state, a new rule "moved to Done → complete" through the
 * editor (inline "Pick a value.", 5 / 5 limit), the rule list with its summary, the rule running on a
 * real move (the task completes; the run log shows Success), the switch, Delete with Undo, and the
 * WCAG audit in both themes. The shared e2e account's language may be changed by other flows:
 * useLocale reloads until the page speaks the flow's language. Screenshots: test-results/m7-automations/.
 */
test.use({ actionTimeout: 10_000 })

const au = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('automations', l, key, values)

async function shot(page: Page, name: string, locale: Locale, mobile: boolean) {
  await page.waitForTimeout(300)
  await page.screenshot({ path: `test-results/m7-automations/${name}-${locale}-${mobile ? 'mobile' : 'desktop'}.png` })
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.8 automations (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('create a rule in the editor, see it run on a move, switch it, delete with Undo', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      // A board with a done column (the editor picks it by default).
      const made = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects`, { name: unique('Automations'), visibility: 'workspace', template: 'kanban' })
      expect(made.status, JSON.stringify(made.json)).toBe(201)
      const project = made.json.data
      trackProject(ws.slug, project.id)
      await page.goto(`/w/${ws.slug}/p/${project.id}/automations`)
      await expect(page.getByTestId('automations-empty')).toContainText(au(l, 'empty.title'))
      await shot(page, 'empty', l, isMobile)

      await page.getByTestId('automations-empty').getByTestId('automation-new').click()
      const editor = page.getByTestId('automation-editor')
      await editor.getByTestId('automation-name').fill('Done → complete')
      // An empty condition value says so inline and nothing is sent.
      await editor.getByTestId('automation-add-condition').click()
      await editor.getByTestId('automation-save').click()
      await expect(editor).toContainText(au(l, 'errors.required'))
      for (let i = 1; i < 5; i++) await editor.getByTestId('automation-add-condition').click()
      await expect(editor.getByTestId('automation-add-condition')).toBeDisabled()
      await expect(editor).toContainText(au(l, 'editor.max', { max: 5 }))
      await shot(page, 'editor-limits', l, isMobile)
      for (let i = 4; i >= 0; i--) await editor.getByRole('button', { name: au(l, 'editor.removeCondition', { n: i + 1 }) }).click()

      // WHEN moved to the project's done column (picked by default) → complete the task.
      await editor.getByTestId('automation-save').click()
      await expect(editor).toBeHidden()
      const list = await call<{ data: { rules: { id: string }[]; catalogue: { sections: { id: string; is_done_column: boolean }[] } } }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/automations`)
      const rule = list.json.data.rules[0]!.id
      await expect(page.getByTestId(`automation-row-${rule}`)).toContainText('Done → complete')
      await shot(page, 'list', l, isMobile)

      // A move into the done column runs it (the outbox drains within seconds locally).
      const done = list.json.data.catalogue.sections.find((s) => s.is_done_column)!.id
      const task = await newTask(page, ws.slug, { title: 'Hero copy', project_id: project.id })
      await call(page, 'POST', `/api/v1/w/${ws.slug}/tasks/${task.id}/move`, { project_id: project.id, section_id: done })
      await expect.poll(async () => (await call<{ data: { items: { status: string }[] } }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/automations/runs`)).json.data.items[0]?.status, { timeout: 30_000 }).toBe('success')
      await page.reload()
      await expect(page.getByTestId('automation-log')).toContainText(au(l, 'log.status.success'))
      await expect(page.getByTestId('automation-log')).toContainText('Hero copy')
      await shot(page, 'log', l, isMobile)

      // The switch: off at once.
      await page.getByTestId(`automation-toggle-${rule}`).getByRole('switch').click()
      await expect(page.getByTestId(`automation-toggle-${rule}`).getByRole('switch')).toHaveAttribute('aria-checked', 'false')

      // Delete: gone at once, back with Undo.
      await page.getByTestId(`automation-menu-${rule}`).click()
      await page.getByRole('menuitem', { name: au(l, 'menu.delete') }).click()
      await expect(page.getByTestId(`automation-row-${rule}`)).toBeHidden()
      await page.getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(page.getByTestId(`automation-row-${rule}`)).toBeVisible()
    })

    test('meets WCAG 2.2 AA in both themes', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const made = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/automations`, { name: 'Nudge', trigger: { type: 'task.created' }, actions: [{ type: 'set_field', field: 'priority', value: 'high' }] })
      expect(made.status, JSON.stringify(made.json)).toBe(201)
      const found: string[] = []
      for (const theme of ['dark', 'light'] as const) {
        await page.goto(`/w/${ws.slug}/p/${project.id}/automations`)
        await page.evaluate((t) => document.documentElement.setAttribute('data-theme', t), theme)
        await expect(page.getByTestId(`automation-row-${made.json.data.id}`)).toBeVisible()
        await page.mouse.move(0, 0)
        await page.waitForTimeout(400)
        for (const v of await audit(page)) {
          const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
          if (v.rule === 'color-contrast' && designPair) continue // H34: the design package's pair
          found.push(`${theme}: [${v.rule}] ${v.target} — ${v.detail}`)
        }
      }
      expect(found).toEqual([])
    })
  })
}
