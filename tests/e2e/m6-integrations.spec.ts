import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, isoDay, LOCALES, msg, msgIn, mySub, newProject, newTask, refuseNext, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.8 part A (spec 23.8) — Settings · Integrations (Figma 136:17085 + dev notes 1–2) in en, hu, de, ru
 * and es, on a desktop (1440×900) and a phone (390×844): the calendar feed (create, the masked URL,
 * copy, the feed itself answering with my task, Regenerate with Undo, Descriptions saved and jumping
 * back on a refusal) and e-mail to task — switched off by the owner on 2026-11-30 (backlog M7,
 * venttask.features.mail_in): no card, the address API and the webhook answer 404. With the flag on (not
 * on the dev stack) the old flow runs: the address, "Waiting for ventMail inbound", where tasks land. The ICS content itself is asserted in Pest (IntegrationsTest). The WCAG
 * audit runs on both themes. Screenshots: test-results/m6-integrations/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-integrations/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

const ig = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('integrations', l, key, values)
const url = (slug: string) => `/w/${slug}/settings/integrations`

interface View {
  data: { calendar: { url: string | null; include_description: boolean } | null; email_enabled: boolean; email: { address: string | null; project_id: string | null } | null; email_live: boolean }
}

/** Both off before and after: every flow starts from the empty cards. */
async function reset(page: Page, slug: string) {
  for (const kind of ['calendar', 'email']) await call(page, 'DELETE', `/api/v1/w/${slug}/me/integrations/${kind}`)
}

/** The copy button writes here (the phone's WebKit keeps the real clipboard to itself). */
async function fakeClipboard(page: Page) {
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'clipboard', {
      configurable: true,
      value: { writeText: async (text: string) => sessionStorage.setItem('vt-e2e-clipboard', text) },
    })
  })
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.8 integrations (${locale})`, () => {
    let slug = ''
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
      slug = (await workspace(page)).slug
      await reset(page, slug)
    })
    test.afterEach(async ({ page }) => {
      await reset(page, slug)
      await cleanUp(page)
    })

    test('calendar feed (Figma 161:26408): Turn on, masked and copied, the feed answers and counts, Regenerate and Turn off after a confirm, Descriptions jump back on a refusal', async ({ page, isMobile }) => {
      await fakeClipboard(page)
      const project = await newProject(page, slug)
      const title = unique('Feed task')
      await newTask(page, slug, { title, project_id: project.id, assignee_sub: await mySub(page, slug), due_on: isoDay(3) })

      await page.goto(url(slug))
      const card = page.locator('[data-integration="calendar"]')
      await expect(card.getByRole('heading', { name: ig(l, 'calendar.title') })).toBeVisible()
      await expect(card.getByTestId('ics-state')).toHaveText(ig(l, 'calendar.off'))
      await shot(page, 'calendar-off', l, isMobile)
      await card.getByTestId('ics-create').click()
      await expect(card.getByTestId('ics-on')).toHaveText(ig(l, 'calendar.on'))
      await expect(card.getByTestId('ics-url')).toContainText('…')
      const first = (await call<View>(page, 'GET', `/api/v1/w/${slug}/me/integrations`)).json.data.calendar!.url!
      // Only the ends of the secret are on screen.
      await expect(card.getByTestId('ics-url')).not.toContainText(first.split('/').pop()!.slice(4, 20))
      await card.getByTestId('ics-copy').click()
      await expect(page.locator('.vt-toast').getByText(ig(l, 'copied'))).toBeVisible()
      expect(await page.evaluate(() => sessionStorage.getItem('vt-e2e-clipboard'))).toBe(first)

      // The feed itself (no session needed): my task is in it.
      const ics = await page.request.get(new URL(first).pathname)
      expect(ics.status()).toBe(200)
      expect(ics.headers()['content-type']).toContain('text/calendar')
      expect(await ics.text()).toContain(`SUMMARY:${title}`)
      await page.reload()
      const count = (await call<View>(page, 'GET', `/api/v1/w/${slug}/me/integrations`)).json.data.calendar as unknown as { tasks: number }
      expect(count.tasks).toBeGreaterThan(0)
      await expect(card.getByTestId('ics-state')).toContainText(String(count.tasks))
      await shot(page, 'calendar', l, isMobile)

      // Regenerate (after a confirm): the old link stops at once; Undo brings it back.
      await card.getByTestId('ics-regenerate').click()
      await expect(page.getByTestId('ics-confirm')).toHaveText(ig(l, 'calendar.confirmRegenerateText'))
      await shot(page, 'calendar-confirm', l, isMobile)
      await page.getByTestId('ics-confirm-yes').click()
      await expect(page.locator('.vt-toast').getByText(ig(l, 'calendar.regenerated'))).toBeVisible()
      expect((await page.request.get(new URL(first).pathname)).status()).toBe(404)
      await page.locator('.vt-toast').getByRole('button', { name: msg(l, 'actions.undo') }).click()
      await expect.poll(async () => (await call<View>(page, 'GET', `/api/v1/w/${slug}/me/integrations`)).json.data.calendar?.url).toBe(first)
      expect((await page.request.get(new URL(first).pathname)).status()).toBe(200)

      // Descriptions: saved at once; a refusal jumps back with an error toast.
      const descriptions = card.getByTestId('ics-descriptions')
      await descriptions.click()
      await expect(descriptions).toHaveAttribute('aria-pressed', 'true')
      await expect.poll(async () => (await call<View>(page, 'GET', `/api/v1/w/${slug}/me/integrations`)).json.data.calendar?.include_description).toBe(true)
      await refuseNext(page, 'PATCH', /\/me\/integrations\/calendar$/)
      await descriptions.click()
      await expect(errorToast(page)).toBeVisible()
      await expect(descriptions).toHaveAttribute('aria-pressed', 'true')

      // Turn off (after a confirm): the link is 404 at once; the card is off again.
      await card.getByTestId('ics-turn-off').click()
      await expect(page.getByTestId('ics-confirm')).toHaveText(ig(l, 'calendar.confirmOffText'))
      await page.getByTestId('ics-confirm-yes').click()
      await expect(card.getByTestId('ics-state')).toHaveText(ig(l, 'calendar.off'))
      expect((await page.request.get(new URL(first).pathname)).status()).toBe(404)
    })

    test('e-mail to task switched off: no card, the address API and the webhook are 404', async ({ page, isMobile }) => {
      const view = (await call<View>(page, 'GET', `/api/v1/w/${slug}/me/integrations`)).json.data
      test.skip(view.email_enabled, 'VENTTASK_MAIL_IN is on in this environment')
      expect(view.email).toBeNull()
      await page.goto(url(slug))
      await expect(page.getByTestId('ics-create')).toBeVisible()
      await expect(page.locator('[data-integration="email"]')).toHaveCount(0)
      expect((await call(page, 'POST', `/api/v1/w/${slug}/me/integrations/email`, {})).status).toBe(404)
      expect((await page.request.post('/hooks/ventmail/inbound', { data: { format: 'venttask-inbound/1' } })).status()).toBe(404)
      await shot(page, 'email-off', l, isMobile)
    })

    test('e-mail to task: my address, waiting for ventMail, where new tasks land', async ({ page, isMobile }) => {
      test.skip(!(await call<View>(page, 'GET', `/api/v1/w/${slug}/me/integrations`)).json.data.email_enabled, 'e-mail to task is switched off (backlog M7)')
      const project = await newProject(page, slug)
      await page.goto(url(slug))
      const card = page.locator('[data-integration="email"]')
      await expect(card.getByRole('heading', { name: ig(l, 'email.title') })).toBeVisible()
      await card.getByTestId('email-create').click()
      await expect(card.getByTestId('email-address')).toContainText('@in.task.ventureco.app')
      await expect(card.getByTestId('email-waiting')).toHaveText(ig(l, 'email.waiting'))
      const target = card.getByTestId('email-target')
      await expect(target).toHaveValue(/:$/) // my private tasks in this workspace
      await shot(page, 'email', l, isMobile)

      const value = await target.locator(`option[value$=":${project.id}"]`).getAttribute('value')
      await target.selectOption(value!)
      await expect.poll(async () => (await call<View>(page, 'GET', `/api/v1/w/${slug}/me/integrations`)).json.data.email?.project_id).toBe(project.id)
      await refuseNext(page, 'PATCH', /\/me\/integrations\/email$/)
      await target.selectOption({ index: 0 })
      await expect(errorToast(page)).toBeVisible()
      await expect(target).toHaveValue(new RegExp(`:${project.id}$`))
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`the integrations tab passes the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(90_000)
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
          await page.goto(url(slug))
          await expect(page.getByTestId('ics-create')).toBeVisible()
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('empty')
          await page.getByTestId('ics-create').click()
          if (await page.getByTestId('email-create').count()) {
            await page.getByTestId('email-create').click()
            await expect(page.getByTestId('email-waiting')).toBeVisible()
          }
          await expect(page.getByTestId('ics-url')).toContainText('…')
          await check('on')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
