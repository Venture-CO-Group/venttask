import { expect, test, type Page, type Route } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, isoDay, LOCALES, msg, msgIn, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M7.12 — Claude in the task panel: "Break down into subtasks" and "Summarize" (ADR-0025; Figma
 * 167:26642) in en, hu, de, ru and es, on a desktop (1440×900) and a phone (390×844), dark and light:
 *  - entry points: the ✨ button and the first two ··· entries with the workspace's AI on, absent with
 *    it off (the shell's `ai` prop);
 *  - the FAKE assistant at the network edge (page.route): the breakdown / summary / apply / comment /
 *    undo answers are recorded (the server's Null driver cannot plan; the server rules — allowlists,
 *    validation, permissions, quota, one transaction, Undo — are in Pest);
 *  - breakdown: preview (all ticked) → untick one → "Apply 4" → only the ticked indices are sent →
 *    a toast with Undo (60 s);
 *  - summary: plain text only — a link stays visible text (no <a>) → "Insert as comment" posts exactly
 *    what was received;
 *  - Stop during loading, the daily limit (429 ai_daily_quota), the AI-off card (403 ai_disabled);
 *  - the WCAG audit on the breakdown preview and the summary card, in both themes.
 * Screenshots: test-results/m7-ai-task/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m7-ai-task/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

const as = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('assistant', l, key, values)
const setAi = (page: Page, slug: string, enabled: boolean) => call(page, 'PATCH', `/api/v1/w/${slug}/workspace-integrations/ai`, { enabled })

const REQUEST = '01JE2EAIREQUEST00000000010'
const WORDS: Record<Locale, { titles: string[]; bullets: string[]; next: string }> = {
  en: { titles: ['Draft the announcement', 'Book the venue', 'Invite the press', 'Order catering', 'Print the badges'], bullets: ['The venue is booked.', 'Details are at https://example.com/event and <b>not final</b>.'], next: 'Send the invitations' },
  hu: { titles: ['A közlemény megírása', 'A helyszín lefoglalása', 'A sajtó meghívása', 'Étkeztetés rendelése', 'A névtáblák kinyomtatása'], bullets: ['A helyszín le van foglalva.', 'A részletek itt vannak: https://example.com/event és <b>nem véglegesek</b>.'], next: 'A meghívók kiküldése' },
  de: { titles: ['Ankündigung entwerfen', 'Ort buchen', 'Presse einladen', 'Catering bestellen', 'Namensschilder drucken'], bullets: ['Der Ort ist gebucht.', 'Details unter https://example.com/event und <b>nicht final</b>.'], next: 'Einladungen verschicken' },
  ru: { titles: ['Составить анонс', 'Забронировать площадку', 'Пригласить прессу', 'Заказать кейтеринг', 'Напечатать бейджи'], bullets: ['Площадка забронирована.', 'Детали по адресу https://example.com/event и <b>не окончательны</b>.'], next: 'Разослать приглашения' },
  es: { titles: ['Redactar el anuncio', 'Reservar el lugar', 'Invitar a la prensa', 'Pedir el catering', 'Imprimir las acreditaciones'], bullets: ['El lugar está reservado.', 'Los detalles están en https://example.com/event y <b>no son definitivos</b>.'], next: 'Enviar las invitaciones' },
}

function breakdownFor(l: Locale, taskId: string, parentTitle: string, me: string) {
  const w = WORDS[l]
  const line = (i: number, extra: Record<string, unknown> = {}, assignee?: string) => ({
    i,
    op: 'task',
    status: 'ready',
    args: { title: w.titles[i], parent_id: taskId, ...extra, ...(assignee ? { assignee_sub: assignee } : {}) },
    view: { title: w.titles[i], parent_title: parentTitle, ...extra, ...(assignee ? { assignee } : {}) },
  })
  return {
    request_id: REQUEST,
    parent: { id: taskId, title: parentTitle },
    today: isoDay(0),
    changes: 5,
    people: { [me]: 'E2E' },
    lines: [line(0, { due_on: isoDay(3) }, me), line(1, { due_on: isoDay(0) }), line(2), line(3, { due_on: isoDay(1) }), line(4)],
  }
}

function summaryFor(l: Locale, taskId: string) {
  const w = WORDS[l]
  return { request_id: REQUEST, task_id: taskId, comments: 3, summary: { bullets: w.bullets, next_steps: [w.next], open_questions: [] as string[] } }
}

type Sent = { breakdown: unknown[]; summary: unknown[]; apply: unknown[]; comment: unknown[] }
type Answer = 'ok' | 'hold' | { status: number; code: string }

/** The Fake assistant at the network edge. `answer` can change between asks (a hold never answers: Stop). */
async function fakeAi(page: Page, slug: string, taskId: string, data: { breakdown: unknown; summary: unknown }, control: { answer: Answer } = { answer: 'ok' }) {
  const sent: Sent = { breakdown: [], summary: [], apply: [], comment: [] }
  const refuse = (route: Route, a: { status: number; code: string }) => route.fulfill({ status: a.status, headers: a.status === 429 ? { 'Retry-After': '3600' } : {}, json: { message: 'raw upstream text', errors: {}, code: a.code } })
  const ask = (kind: 'breakdown' | 'summary') => async (route: Route) => {
    sent[kind].push(route.request().postDataJSON())
    if (control.answer === 'hold') return // never answers: Stop cancels it
    if (control.answer !== 'ok') return refuse(route, control.answer)
    await page.waitForTimeout(150) // "Claude is breaking it down…"
    await route.fulfill({ json: { data: data[kind] } })
  }
  await page.route(new RegExp(`/api/v1/w/${slug}/assistant/tasks/${taskId}/breakdown$`), ask('breakdown'))
  await page.route(new RegExp(`/api/v1/w/${slug}/assistant/tasks/${taskId}/summary$`), ask('summary'))
  await page.route(new RegExp(`/api/v1/w/${slug}/assistant/requests/${REQUEST}/apply$`), async (route) => {
    sent.apply.push(route.request().postDataJSON())
    await route.fulfill({ json: { data: { count: (route.request().postDataJSON() as { selected: number[] }).selected.length, project_id: null }, undo_token: 'mock-ai-task-undo', undo_expires_at: new Date(Date.now() + 60_000).toISOString() } })
  })
  await page.route(new RegExp(`/api/v1/w/${slug}/assistant/requests/${REQUEST}/comment$`), async (route) => {
    sent.comment.push(route.request().postDataJSON())
    await route.fulfill({ status: 201, json: { data: { comment_id: '01JE2ECOMMENT0000000000001' } } })
  })
  await page.route(/\/api\/v1\/undo\/mock-ai-task-undo$/, (route) => route.fulfill({ status: 204, body: '' }))
  return sent
}

const sparkle = (page: Page) => page.getByTestId('task-ai-menu')
async function choose(page: Page, l: Locale, entry: 'breakdown' | 'summarize') {
  await sparkle(page).click()
  await page.getByRole('menuitem', { name: as(l, `taskai.menu.${entry}`) }).click()
}
const card = (page: Page) => page.getByTestId('task-ai')

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M7.12 Claude in the task panel (${locale})`, () => {
    let slug = ''
    let taskId = ''
    let projectId = ''
    let me = ''
    const parentTitle = () => `Plan the launch ${l}`
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
      slug = (await workspace(page)).slug
      await setAi(page, slug, true)
      projectId = (await newProject(page, slug)).id
      taskId = (await newTask(page, slug, { title: unique(parentTitle()), project_id: projectId })).id
      me = (await call<{ data: { sub: string }[] }>(page, 'GET', `/api/v1/w/${slug}/members`)).json.data[0]!.sub
    })
    test.afterEach(async ({ page }) => {
      await setAi(page, slug, false)
      await cleanUp(page)
    })
    const openTask = async (page: Page) => {
      await page.goto(`/w/${slug}/p/${projectId}?task=${taskId}`)
      await expect(page.locator('.panel__titleinput')).toBeVisible()
    }

    test('entry points: ✨ and the first two ··· entries with AI on; absent with AI off', async ({ page, isMobile }) => {
      await openTask(page)
      await expect(sparkle(page)).toBeVisible()
      await sparkle(page).click()
      await expect(page.getByRole('menuitem')).toHaveText([as(l, 'taskai.menu.breakdown'), as(l, 'taskai.menu.summarize')])
      await shot(page, 'entry-sparkle', l, isMobile)
      // Close the menu: Esc on a keyboard; on a phone (no Esc key — the sheet itself takes Esc) tap ✨ again.
      if (isMobile) await sparkle(page).click()
      else await page.keyboard.press('Escape')
      await expect(page.getByRole('menuitem')).toHaveCount(0)
      await page.getByRole('button', { name: msg(l, 'project.panel.more') }).click()
      const items = page.getByRole('menuitem')
      await expect(items.nth(0)).toHaveText(as(l, 'taskai.menu.breakdown'))
      await expect(items.nth(1)).toHaveText(as(l, 'taskai.menu.summarize'))
      await shot(page, 'entry-more', l, isMobile)
      await page.keyboard.press('Escape')

      await setAi(page, slug, false)
      await openTask(page)
      await expect(sparkle(page)).toHaveCount(0)
      await page.getByRole('button', { name: msg(l, 'project.panel.more') }).click()
      await expect(page.getByRole('menuitem', { name: as(l, 'taskai.menu.breakdown') })).toHaveCount(0)
      await expect(page.getByRole('menuitem', { name: as(l, 'taskai.menu.summarize') })).toHaveCount(0)
    })

    test('break down: preview (all ticked) → untick one → Apply 4 sends only the ticked → toast with Undo', async ({ page, isMobile }) => {
      const sent = await fakeAi(page, slug, taskId, { breakdown: breakdownFor(l, taskId, parentTitle(), me), summary: summaryFor(l, taskId) })
      await openTask(page)
      await choose(page, l, 'breakdown')
      await expect(card(page).getByRole('heading', { name: as(l, 'taskai.breakdown.title') })).toBeVisible()
      await expect.poll(() => sent.breakdown[0]).toEqual({ locale: l }) // the route handler may record it after the heading shows
      await expect(page.getByTestId('task-ai-parent')).toHaveText(as(l, 'taskai.breakdown.parent', { title: parentTitle() }))
      await expect(page.getByTestId('task-ai-count')).toHaveText(as(l, 'taskai.breakdown.count', { count: 5 }))
      const rows = page.getByTestId('task-ai-row')
      await expect(rows).toHaveCount(5)
      await expect(rows.nth(0)).toContainText(WORDS[l].titles[0]!)
      await expect(rows.nth(0)).toContainText(as(l, 'taskai.breakdown.due', { count: 3 }))
      await expect(rows.nth(1)).toContainText(as(l, 'taskai.breakdown.due', { count: 0 }))
      await expect(page.getByTestId('task-ai-note')).toHaveText(as(l, 'taskai.breakdown.note'))
      await expect(page.getByTestId('task-ai-apply')).toHaveText(as(l, 'taskai.breakdown.apply', { count: 5 }))
      await shot(page, 'breakdown', l, isMobile)

      await rows.nth(2).locator('label.vt-check').click()
      await expect(page.getByTestId('task-ai-apply')).toHaveText(as(l, 'taskai.breakdown.apply', { count: 4 }))
      await page.getByTestId('task-ai-apply').click()
      await expect(card(page)).toHaveCount(0)
      expect(sent.apply[0]).toMatchObject({ selected: [0, 1, 3, 4], picks: {}, locale: l })
      const toast = page.locator('.vt-toast').filter({ hasText: as(l, 'taskai.breakdown.applied', { count: 4 }) })
      await expect(toast).toBeVisible()
      await expect(toast).toContainText(as(l, 'taskai.breakdown.undoHint'))
      await toast.getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect(toast).toHaveCount(0)
    })

    test('break down: Discard writes nothing', async ({ page }) => {
      const sent = await fakeAi(page, slug, taskId, { breakdown: breakdownFor(l, taskId, parentTitle(), me), summary: summaryFor(l, taskId) })
      await openTask(page)
      await choose(page, l, 'breakdown')
      await expect(page.getByTestId('task-ai-row')).toHaveCount(5)
      await page.getByTestId('task-ai-discard').click()
      await expect(card(page)).toHaveCount(0)
      expect(sent.apply).toHaveLength(0)
    })

    test('summary: a link stays text (no <a>, no <b>) → Insert as comment posts exactly what was received', async ({ page, isMobile }) => {
      const sent = await fakeAi(page, slug, taskId, { breakdown: breakdownFor(l, taskId, parentTitle(), me), summary: summaryFor(l, taskId) })
      await openTask(page)
      await choose(page, l, 'summarize')
      const body = page.getByTestId('task-ai-summary')
      await expect(body).toContainText(WORDS[l].bullets[1]!) // the URL and "<b>…</b>" as literal characters
      await expect(page.getByTestId('task-ai-badge')).toHaveText(as(l, 'taskai.summary.badge'))
      await expect(page.getByTestId('task-ai-source')).toHaveText(as(l, 'taskai.summary.source'))
      await expect(body.locator('h4')).toHaveText([as(l, 'taskai.comment.nextSteps')]) // the empty section is omitted
      await expect(card(page).locator('a, b, [href]')).toHaveCount(0)
      await shot(page, 'summary', l, isMobile)

      await page.getByTestId('task-ai-insert').click()
      await expect(card(page)).toHaveCount(0)
      expect(sent.comment[0]).toEqual({ task_id: taskId, summary: summaryFor(l, taskId).summary, locale: l })
      await expect(page.locator('.vt-toast').filter({ hasText: as(l, 'taskai.summary.inserted') })).toBeVisible()
    })

    test('summary: Discard posts nothing', async ({ page }) => {
      const sent = await fakeAi(page, slug, taskId, { breakdown: breakdownFor(l, taskId, parentTitle(), me), summary: summaryFor(l, taskId) })
      await openTask(page)
      await choose(page, l, 'summarize')
      await expect(page.getByTestId('task-ai-summary')).toBeVisible()
      await page.getByTestId('task-ai-discard').click()
      await expect(card(page)).toHaveCount(0)
      expect(sent.comment).toHaveLength(0)
    })

    test('loading with Stop, the daily limit, a failure with Try again and the AI-off card', async ({ page, isMobile }) => {
      const control: { answer: Answer } = { answer: 'hold' }
      await fakeAi(page, slug, taskId, { breakdown: breakdownFor(l, taskId, parentTitle(), me), summary: summaryFor(l, taskId) }, control)
      await openTask(page)

      await choose(page, l, 'summarize')
      await expect(page.getByTestId('task-ai-busy')).toHaveText(as(l, 'taskai.loading.summary'))
      await expect(page.getByTestId('task-ai-skeleton')).toHaveCount(3)
      await shot(page, 'loading', l, isMobile)
      await page.getByTestId('task-ai-stop').click()
      await expect(card(page)).toHaveCount(0)
      await expect(errorToast(page)).toHaveCount(0)

      control.answer = { status: 429, code: 'ai_daily_quota' }
      await choose(page, l, 'summarize')
      const error = page.getByTestId('task-ai-error')
      await expect(error).toHaveAttribute('data-kind', 'daily')
      await expect(error).toContainText(as(l, 'limit.daily.title'))
      await expect(error).not.toContainText('raw upstream text')
      await shot(page, 'daily', l, isMobile)
      await page.getByTestId('task-ai-close').click()

      control.answer = { status: 502, code: 'ai_failed' }
      await choose(page, l, 'breakdown')
      await expect(error).toHaveAttribute('data-kind', 'failed')
      await expect(error).toContainText(as(l, 'taskai.failed.breakdown'))
      await expect(error).toContainText(as(l, 'taskai.failed.body'))
      await expect(error).not.toContainText('raw upstream text')
      control.answer = 'ok'
      await page.getByTestId('task-ai-retry').click()
      await expect(page.getByTestId('task-ai-row')).toHaveCount(5)
      await page.getByTestId('task-ai-discard').click()

      control.answer = { status: 403, code: 'ai_disabled' }
      await choose(page, l, 'summarize')
      await expect(error).toHaveAttribute('data-kind', 'off')
      await expect(error).toContainText(as(l, 'off.title'))
      await expect(page.getByTestId('task-ai-settings-link')).toHaveAttribute('href', `/w/${slug}/settings/ai`) // the creator is the owner
      await shot(page, 'off', l, isMobile)
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`the breakdown preview and the summary card pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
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
          await fakeAi(page, slug, taskId, { breakdown: breakdownFor(l, taskId, parentTitle(), me), summary: summaryFor(l, taskId) })
          await openTask(page)
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await choose(page, l, 'breakdown')
          await expect(page.getByTestId('task-ai-row')).toHaveCount(5)
          await page.getByTestId('task-ai-row').nth(2).locator('label.vt-check').click() // one unticked row (muted title)
          await check('breakdown')
          await page.getByTestId('task-ai-discard').click()
          await choose(page, l, 'summarize')
          await expect(page.getByTestId('task-ai-summary')).toBeVisible()
          await check('summary')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
