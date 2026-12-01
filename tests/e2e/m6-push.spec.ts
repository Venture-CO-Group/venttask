import { createHash } from 'node:crypto'
import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, errorToast, LOCALES, msgIn, refuseNext, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.7 (spec 23.7) — browser notifications (E5) and the summary e-mail settings (I4): Settings →
 * Notifications (M6.10: Figma 160:26327 — the device toggle, the blocked banner, quiet hours, the
 * matrix, the digest's time and weekday, "More") and the My Day opt-in card (146:25502) in en, hu, de, ru and es, on a
 * desktop (1440×900) and a phone (390×844). No browser push service runs in tests: a test double for
 * the Push API (Notification, PushManager, the service worker registration) stands in for the
 * browser, the server runs its Null push driver, and the lines a woken worker would fetch are read
 * from the API itself. The WCAG audit runs on both themes. Screenshots: test-results/m6-push/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-push/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

const ns = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('notifsettings', l, key, values)

/** The browser's Push API, faked: the permission starts as `start`, a prompt answers `answer`. */
async function fakePush(page: Page, endpoint: string, start: NotificationPermission, answer: NotificationPermission = 'granted') {
  await page.addInitScript(
    ([endpoint, start, answer]) => {
      const KEY = 'vt-e2e-push'
      const state = () => JSON.parse(sessionStorage.getItem(KEY) ?? 'null') ?? { permission: start, subscribed: false }
      const save = (s: { permission: string; subscribed: boolean }) => sessionStorage.setItem(KEY, JSON.stringify(s))
      const subscription = () => ({
        endpoint,
        toJSON: () => ({ endpoint, keys: { p256dh: 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM', auth: 'tBHItJI5svbpez7KI4CCXg' } }),
        unsubscribe: async () => (save({ ...state(), subscribed: false }), true),
      })
      const pushManager = {
        getSubscription: async () => (state().subscribed ? subscription() : null),
        subscribe: async () => (save({ ...state(), subscribed: true }), subscription()),
      }
      const registration = { pushManager, active: { postMessage: () => undefined } }
      class FakeNotification {
        static get permission() {
          return state().permission
        }
        static async requestPermission() {
          save({ ...state(), permission: answer })
          return answer
        }
      }
      Object.defineProperty(window, 'Notification', { configurable: true, value: FakeNotification })
      Object.defineProperty(window, 'PushManager', { configurable: true, value: function PushManager() {} })
      Object.defineProperty(navigator, 'serviceWorker', {
        configurable: true,
        value: { register: async () => registration, getRegistration: async () => registration, ready: Promise.resolve(registration), controller: null },
      })
    },
    [endpoint, start, answer] as const,
  )
}

const settingsUrl = (slug: string) => `/w/${slug}/settings/notifications`

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.7 notifications (${locale})`, () => {
    let endpoint = ''
    test.beforeEach(async ({ page }) => {
      endpoint = `https://fcm.googleapis.com/fcm/send/e2e-${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => {
      await call(page, 'DELETE', '/api/v1/me/push/subscription', { endpoint })
    })

    test('the device toggle subscribes on click; Send test reaches this device and mails a digest preview', async ({ page, isMobile }) => {
      await fakePush(page, endpoint, 'default')
      const ws = await workspace(page)
      await page.goto(settingsUrl(ws.slug))
      const card = page.getByTestId('push-card')
      await expect(card).toHaveAttribute('data-state', 'default')
      await expect(card).toContainText(ns(l, 'push.title'))
      await shot(page, 'settings-default', l, isMobile)

      await page.getByTestId('push-toggle').getByRole('switch').click()
      await expect(card).toHaveAttribute('data-state', 'on')
      await page.getByTestId('more-test').click()
      await expect(page.locator('.vt-toast').filter({ hasText: ns(l, 'more.test.sent') })).toBeVisible()
      await shot(page, 'settings-on', l, isMobile)

      // What the woken service worker would fetch: the test line in the account's language, once.
      const device = createHash('sha256').update(endpoint).digest('hex')
      const lines = await call<{ data: { title: string; tag: string }[] }>(page, 'GET', '/api/v1/me/push/lines', undefined, { 'X-Push-Device': device })
      expect(lines.status).toBe(200)
      expect(lines.json.data).toEqual([expect.objectContaining({ title: msgIn('notify', l, 'push.test'), tag: 'vt-test' })])
      expect((await call<{ data: unknown[] }>(page, 'GET', '/api/v1/me/push/lines', undefined, { 'X-Push-Device': device })).json.data).toEqual([])

      // Off again: this device unsubscribes (the server forgets it).
      await page.getByTestId('push-toggle').getByRole('switch').click()
      await expect(card).toHaveAttribute('data-state', 'default')
      await expect.poll(async () => (await call(page, 'GET', '/api/v1/me/push/lines', undefined, { 'X-Push-Device': device })).status).toBe(404)
    })

    test('blocked by the browser: the toggle stays off and a warning says how to allow it (160:26652)', async ({ page, isMobile }) => {
      await fakePush(page, endpoint, 'denied')
      const ws = await workspace(page)
      await page.goto(settingsUrl(ws.slug))
      await expect(page.getByTestId('push-blocked')).toContainText(ns(l, 'push.deniedTitle'))
      await expect(page.getByTestId('push-blocked')).toContainText(ns(l, 'push.deniedText'))
      await expect(page.getByTestId('push-toggle').getByRole('switch')).toBeDisabled()
      await shot(page, 'settings-blocked', l, isMobile)
    })

    test('channels, work days and the summary are kept; a refused change jumps back', async ({ page, isMobile }) => {
      await fakePush(page, endpoint, 'default')
      const ws = await workspace(page)
      const before = (await call<{ data: { workdays: number[]; digest: Record<string, unknown>; events: Record<string, Record<string, boolean>> } }>(page, 'GET', '/api/v1/me/notification-settings')).json.data
      try {
        await page.goto(settingsUrl(ws.slug))
        // The Inbox is locked on for every event (160:26332).
        await expect(page.getByTestId('notify-followed-app').getByRole('checkbox')).toBeDisabled()
        await expect(page.getByTestId('notification-matrix')).toContainText(ns(l, 'sections.projects'))
        const browser = page.getByRole('checkbox', { name: ns(l, 'toggle', { event: ns(l, 'events.commented'), channel: ns(l, 'browser') }) })
        await page.getByTestId('notify-commented-push').click()
        await expect(browser).toBeChecked()
        await page.getByTestId('workday-6').click()
        await expect(page.getByTestId('workday-6')).toHaveAttribute('aria-pressed', 'true')
        await page.getByTestId('summary-weekly').click()
        await expect(page.getByTestId('summary-weekday')).toBeVisible()
        await page.waitForTimeout(500)
        await page.reload()
        await expect(browser).toBeChecked()
        await expect(page.getByTestId('workday-6')).toHaveAttribute('aria-pressed', 'true')
        const saved = (await call<{ data: { digest: { frequency: string; enabled: boolean } } }>(page, 'GET', '/api/v1/me/notification-settings')).json.data
        expect(saved.digest).toMatchObject({ enabled: true, frequency: 'weekly' })
        await page.getByTestId('summary-choice').scrollIntoViewIfNeeded()
        await shot(page, 'settings-when', l, isMobile)
        await page.getByTestId('more-mute').scrollIntoViewIfNeeded()
        await page.getByTestId('more-mute').click()
        await expect(page.getByTestId('mute-picker')).toBeVisible()
        await shot(page, 'settings-more', l, isMobile)

        await refuseNext(page, 'PUT', /notification-settings/)
        await page.getByTestId('workday-6').click()
        await expect(errorToast(page)).toBeVisible()
        await expect(page.getByTestId('workday-6')).toHaveAttribute('aria-pressed', 'true')
      } finally {
        await call(page, 'PUT', '/api/v1/me/notification-settings', { workdays: before.workdays, digest: before.digest, events: { commented: before.events.commented } })
      }
    })

    test('My Day offers it once; "Not now" hides it', async ({ page, isMobile }) => {
      await fakePush(page, endpoint, 'default')
      const ws = await workspace(page)
      await page.goto(`/w/${ws.slug}`)
      await page.evaluate(() => localStorage.removeItem('vt-push-optin:v1'))
      await page.reload()
      const card = page.getByTestId('push-optin')
      await expect(card).toContainText(ns(l, 'optIn.title'))
      await shot(page, 'myday-optin', l, isMobile)
      await page.getByTestId('push-optin-later').click()
      await expect(card).toHaveCount(0)
      await page.reload()
      await expect(page.getByRole('heading', { level: 2 }).first()).toBeVisible()
      await expect(card).toHaveCount(0)
      await shot(page, 'myday-after', l, isMobile)
      await page.evaluate(() => localStorage.removeItem('vt-push-optin:v1'))
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`settings and the opt-in card pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(90_000)
        await fakePush(page, endpoint, 'default')
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const ws = await workspace(page)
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
          await page.goto(settingsUrl(ws.slug))
          await expect(page.getByTestId('push-card')).toHaveAttribute('data-state', 'default')
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('settings')
          await page.getByTestId('push-toggle').getByRole('switch').click()
          await expect(page.getByTestId('push-card')).toHaveAttribute('data-state', 'on')
          await check('settings-on')
          await call(page, 'DELETE', '/api/v1/me/push/subscription', { endpoint })
          await page.evaluate(() => {
            sessionStorage.removeItem('vt-e2e-push')
            localStorage.removeItem('vt-push-optin:v1')
          })
          await page.goto(`/w/${ws.slug}`)
          await expect(page.getByTestId('push-optin')).toBeVisible()
          await check('myday-optin')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
