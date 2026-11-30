import { expect, test, type Page, type Route } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, LOCALES, msg, msgIn, mySub, refuseNext, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.9 — the Claude AI assistant (ADR-0016; Figma 148:24987, 148:25288, 146:24278 + dev notes) in en,
 * hu, de, ru and es, on a desktop (1440×900) and a phone (390×844), dark and light:
 *  - Settings · Integrations: the AI switch (off by default), "Waiting for the Claude API key" under
 *    the Null driver (H44), a refusal jumps back — against the real server; once on, ✨ is in the
 *    topbar, ⌘J and ⌘K "Ask ventTask…" open the dialog (its own chunk);
 *  - the FAKE assistant: the plan and Apply endpoints answer with recorded plans at the network edge
 *    (the server's Null driver cannot plan; the server rules — validation, permissions, If-Match,
 *    one transaction, Undo, quota — are in Pest). The real server answers "not set up" otherwise;
 *  - the checklist (creation) and the before → after table (changes), unticking, the unknown person's
 *    picker, Apply → one Undo toast, a refusal → an error toast;
 *  - the WCAG audit on both themes.
 * Screenshots: test-results/m6-assistant/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-assistant/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

const as = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('assistant', l, key, values)
const ig = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('integrations', l, key, values)
const setAi = (page: Page, slug: string, enabled: boolean) => call(page, 'PATCH', `/api/v1/w/${slug}/workspace-integrations/ai`, { enabled })

/** Recorded plans, in the prompt's language (the model writes the texts in it). */
const WORDS: Record<Locale, { project: string; venue: string; press: string; book: string; release: string }> = {
  en: { project: 'Roma heritage day — Pécs', venue: 'Venue', press: 'Press', book: 'Book the school hall', release: 'Press release and photographer' },
  hu: { project: 'Roma örökség napja — Pécs', venue: 'Helyszín', press: 'Sajtó', book: 'Iskolai díszterem lefoglalása', release: 'Sajtóközlemény és fotós' },
  de: { project: 'Tag des Roma-Erbes — Pécs', venue: 'Ort', press: 'Presse', book: 'Schulsaal buchen', release: 'Pressemitteilung und Fotograf' },
  ru: { project: 'День цыганского наследия — Печ', venue: 'Площадка', press: 'Пресса', book: 'Забронировать школьный зал', release: 'Пресс-релиз и фотограф' },
  es: { project: 'Día del patrimonio romaní — Pécs', venue: 'Lugar', press: 'Prensa', book: 'Reservar el salón de la escuela', release: 'Nota de prensa y fotógrafo' },
}

function createPlan(l: Locale, me: string) {
  const w = WORDS[l]
  return {
    request_id: '01JE2EAIREQUEST00000000000',
    changes: 6,
    people: { [me]: 'E2E', 'sub-e2e-anna': 'Anna' },
    lines: [
      { i: 0, op: 'project', status: 'ready', args: { ref: 'p1', name: w.project, start_on: '2026-12-01' }, view: { name: w.project, start_on: '2026-12-01' } },
      { i: 1, op: 'section', status: 'ready', args: { ref: 's1', project_ref: 'p1', name: w.venue }, view: { name: w.venue }, parent: 0 },
      { i: 2, op: 'section', status: 'ready', args: { ref: 's2', project_ref: 'p1', name: w.press }, view: { name: w.press }, parent: 0 },
      { i: 3, op: 'task', status: 'ready', args: { ref: 't1', project_ref: 'p1', section_ref: 's1', title: w.book, assignee_sub: me, due_on: '2026-12-04' }, view: { title: w.book, assignee: me, due_on: '2026-12-04' }, parent: 1 },
      { i: 4, op: 'task', status: 'unknown_person', args: { ref: 't2', project_ref: 'p1', section_ref: 's2', title: w.release, unknown_assignee: 'Dóra' }, view: { title: w.release, unknown_assignee: 'Dóra' }, parent: 2 },
      { i: 5, op: 'task', status: 'invalid', args: {}, view: {} },
    ],
  }
}

const changePlan = {
  request_id: '01JE2EAIREQUEST00000000001',
  changes: 4,
  people: { 'sub-e2e-anna': 'Anna', 'sub-e2e-bence': 'Bence' },
  lines: [
    { i: 0, op: 'field', status: 'ready', args: { task_id: '01JE2ETASK0000000000000001', field: 'due_on', value: '2026-12-07', version: 3 }, view: { title: 'Write case study: Redrent', field: 'due_on', before: '2026-11-28', after: '2026-12-07' } },
    { i: 1, op: 'field', status: 'ready', args: { task_id: '01JE2ETASK0000000000000002', field: 'assignee_sub', value: 'sub-e2e-bence', version: 2 }, view: { title: 'Translate landing to DE, RU, ES', field: 'assignee_sub', before: 'sub-e2e-anna', after: 'sub-e2e-bence' } },
    { i: 2, op: 'move', status: 'ready', args: { task_id: '01JE2ETASK0000000000000003', project_id: '01JE2EPROJ0000000000000001', section_id: '01JE2ESECT0000000000000001', version: 5 }, view: { title: 'Set up 301 redirects', field: 'section', before: 'To do', after: 'In progress' } },
    { i: 3, op: 'field', status: 'forbidden', args: { task_id: '01JE2ETASK0000000000000004', field: 'due_on', value: '2026-12-07', version: 1 }, view: { title: 'Locked' } },
  ],
}

/** The Fake assistant at the network edge: plan answers with the recorded plan, Apply with an Undo. */
async function fakeAssistant(page: Page, slug: string, plan: unknown, apply: 'ok' | 'conflict' = 'ok') {
  const sent: { plan: unknown[]; apply: unknown[] } = { plan: [], apply: [] }
  await page.route(new RegExp(`/api/v1/w/${slug}/assistant/plan$`), async (route: Route) => {
    sent.plan.push(route.request().postDataJSON())
    await page.waitForTimeout(150) // "Claude is drafting a plan…"
    await route.fulfill({ json: { data: plan } })
  })
  await page.route(new RegExp(`/api/v1/w/${slug}/assistant/requests/[0-9A-Z]{26}/apply$`), async (route: Route) => {
    sent.apply.push(route.request().postDataJSON())
    if (apply === 'conflict') return route.fulfill({ status: 409, json: { message: 'conflict', errors: {}, code: 'version_conflict' } })
    await route.fulfill({ json: { data: { count: 4, project_id: null }, undo_token: 'mock-ai-undo', undo_expires_at: new Date(Date.now() + 60_000).toISOString() } })
  })
  await page.route(/\/api\/v1\/undo\/mock-ai-undo$/, (route) => route.fulfill({ status: 204, body: '' }))
  return sent
}

async function openAssistant(page: Page, isMobile: boolean) {
  await expect(page.getByTestId('ask-button')).toBeVisible() // the shell is up (its shortcuts bound)
  if (isMobile) await page.getByTestId('ask-button').click()
  else await page.keyboard.press('ControlOrMeta+j')
  await expect(page.getByTestId('assistant')).toBeVisible()
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.9 Claude AI assistant (${locale})`, () => {
    let slug = ''
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
      slug = (await workspace(page)).slug
      await setAi(page, slug, false)
    })
    test.afterEach(async ({ page }) => {
      await setAi(page, slug, false)
      await cleanUp(page)
    })

    test('the workspace switch: off by default, waiting for the key, on brings ✨, a refusal jumps back', async ({ page, isMobile }) => {
      await page.goto(`/w/${slug}`)
      await expect(page.getByTestId('ask-button')).toHaveCount(0)
      await page.goto(`/w/${slug}/settings/workspace-integrations`)
      const card = page.locator('[data-integration="ai"]')
      await expect(card.getByRole('heading', { name: ig(l, 'admin.ai.title') })).toBeVisible()
      await expect(page.getByTestId('wi-ai-waiting')).toHaveText(ig(l, 'admin.ai.waiting')) // the Null driver (H44)
      const toggle = page.getByTestId('wi-ai-toggle').getByRole('switch')
      await expect(toggle).toHaveAttribute('aria-checked', 'false')
      await toggle.click()
      await expect(toggle).toHaveAttribute('aria-checked', 'true')
      await expect.poll(async () => (await call<{ data: { ai: { enabled: boolean } } }>(page, 'GET', `/api/v1/w/${slug}/workspace-integrations`)).json.data.ai.enabled).toBe(true)
      await shot(page, 'settings', l, isMobile)

      await refuseNext(page, 'PATCH', /\/workspace-integrations\/ai$/)
      await toggle.click()
      await expect(errorToast(page)).toBeVisible()
      await expect(toggle).toHaveAttribute('aria-checked', 'true')

      await page.goto(`/w/${slug}`)
      await expect(page.getByTestId('ask-button')).toBeVisible()
      // The real server, Null driver: "not set up" — an error toast, never a silent failure.
      await openAssistant(page, isMobile)
      await page.getByTestId('assistant-prompt').fill('Plan the December event')
      await page.getByTestId('assistant-send').click()
      await expect(errorToast(page).getByText(as(l, 'error.ai_unavailable'))).toBeVisible()
    })

    test('prompt → plan: a checklist, nothing saved until Apply, the unknown person picked, one Undo', async ({ page, isMobile }) => {
      await setAi(page, slug, true)
      const me = await mySub(page, slug)
      const sent = await fakeAssistant(page, slug, createPlan(l, me))
      await page.goto(`/w/${slug}`)
      await openAssistant(page, isMobile)
      const dialog = page.getByTestId('assistant')
      await expect(dialog.getByRole('heading', { name: as(l, 'title') })).toBeVisible()
      await page.getByTestId('assistant-prompt').fill(WORDS[l].project)
      await page.getByTestId('assistant-send').click()

      await expect(page.getByTestId('assistant-count')).toHaveText(as(l, 'overline', { count: 6 }))
      expect(sent.plan[0]).toEqual({ prompt: WORDS[l].project, locale: l })
      const rows = page.getByTestId('assistant-line')
      await expect(rows).toHaveCount(5)
      await expect(rows.first()).toContainText(as(l, 'line.project', { name: WORDS[l].project }))
      await expect(rows.nth(3)).toContainText(WORDS[l].book)
      await expect(rows.nth(4)).toContainText(as(l, 'problem.person', { name: 'Dóra' }))
      await expect(page.getByTestId('assistant-note')).toContainText(as(l, 'skipped.unusable', { count: 1 }))
      await expect(page.getByTestId('assistant-apply')).toHaveText(as(l, 'applyCount', { count: 4 }))
      await shot(page, 'plan', l, isMobile)

      // The unknown person: pick a member in the row; it becomes applicable and ticked.
      await page.getByTestId('assistant-pick').selectOption({ label: 'E2E' })
      await expect(page.getByTestId('assistant-apply')).toHaveText(as(l, 'applyCount', { count: 5 }))
      // Unticking the Press section takes its task with it.
      await rows.nth(2).locator('label.vt-check').click()
      await expect(page.getByTestId('assistant-apply')).toHaveText(as(l, 'applyCount', { count: 3 }))

      await page.getByTestId('assistant-apply').click()
      await expect(page.getByTestId('assistant')).toHaveCount(0)
      expect(sent.apply[0]).toMatchObject({ selected: [0, 1, 3], locale: l })
      const toast = page.locator('.vt-toast').filter({ hasText: as(l, 'applied', { count: 4 }) })
      await expect(toast).toBeVisible()
      await toast.getByRole('button', { name: msg(l, 'actions.undo') }).click()
    })

    test('changes: before → after per field, what I cannot edit counted; ⌘K "Ask ventTask…"; a conflict rolls back', async ({ page, isMobile }) => {
      await setAi(page, slug, true)
      await fakeAssistant(page, slug, changePlan, 'conflict')
      await page.goto(`/w/${slug}`)
      if (isMobile) await openAssistant(page, true)
      else {
        await expect(page.getByTestId('ask-button')).toBeVisible()
        await page.keyboard.press('ControlOrMeta+k')
        await page.keyboard.type('Move it all to next Monday')
        await page.getByRole('option', { name: msg(l, 'search.cmd.ask') }).click()
        await expect(page.getByTestId('assistant')).toBeVisible()
        await expect(page.getByTestId('assistant-prompt')).toHaveValue('Move it all to next Monday')
      }
      if (isMobile) await page.getByTestId('assistant-prompt').fill('Move it all to next Monday')
      await page.getByTestId('assistant-send').click()

      const rows = page.getByTestId('assistant-change')
      await expect(rows).toHaveCount(3)
      await expect(rows.first()).toContainText('Write case study: Redrent')
      await expect(rows.first()).toContainText(as(l, 'field.due_on'))
      await expect(rows.nth(1)).toContainText('Anna')
      await expect(rows.nth(1)).toContainText('Bence')
      await expect(rows.nth(2)).toContainText('In progress')
      await expect(page.getByTestId('assistant-note')).toContainText(as(l, 'skipped.forbidden', { count: 1 }))
      await expect(page.getByText('Locked')).toHaveCount(0)
      await shot(page, 'changes', l, isMobile)

      await page.getByTestId('assistant-apply').click()
      await expect(errorToast(page).getByText(as(l, 'error.conflict'))).toBeVisible()
      await expect(page.getByTestId('assistant')).toBeVisible() // nothing changed; the plan stays to refine
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`assistant screens pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(120_000)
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
            await shot(page, `audit-${name}`, l, isMobile, theme)
          }
          await setAi(page, slug, true)
          await page.goto(`/w/${slug}/settings/workspace-integrations`)
          await expect(page.getByTestId('wi-ai-toggle')).toBeVisible()
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('settings')

          const me = await mySub(page, slug)
          await fakeAssistant(page, slug, createPlan(l, me))
          await page.goto(`/w/${slug}`)
          await openAssistant(page, isMobile)
          await page.getByTestId('assistant-prompt').fill(WORDS[l].project)
          await page.getByTestId('assistant-send').click()
          await expect(page.getByTestId('assistant-line')).toHaveCount(5)
          await check('plan')

          await page.unroute(new RegExp(`/api/v1/w/${slug}/assistant/plan$`))
          await fakeAssistant(page, slug, changePlan)
          await page.getByTestId('assistant-refine').click()
          await page.getByTestId('assistant-send').click()
          await expect(page.getByTestId('assistant-change')).toHaveCount(3)
          await check('changes')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
