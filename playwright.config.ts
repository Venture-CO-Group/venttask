import { defineConfig, devices } from '@playwright/test'

export default defineConfig({
  testDir: 'tests/e2e',
  // One shared e2e account (its language is a profile setting): the flows run one after another.
  fullyParallel: false,
  workers: 1,
  retries: process.env.CI ? 2 : 0,
  use: {
    // https: ventSSO only hands sign-in back to an https redirect URI (Caddy's internal certificate locally).
    baseURL: process.env.E2E_BASE_URL ?? 'https://localhost:8443',
    ignoreHTTPSErrors: true,
    trace: 'on-first-retry',
    // The app's service worker (M5.4) would hide requests from page.route(): off, except in the
    // flow that tests it (tests/e2e/pwa.spec.ts).
    serviceWorkers: 'block',
  },
  projects: [
    // Signs the e2e account in through ventSSO once (tests/e2e/auth.setup.ts); the rest reuse the session.
    // No trace, screenshot or video of the sign-in: they would hold the password (and the session).
    { name: 'setup', testMatch: /auth\.setup\.ts/, use: { trace: 'off', screenshot: 'off', video: 'off' } },
    { name: 'desktop', dependencies: ['setup'], use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 }, storageState: 'tests/e2e/.auth/user.json' } },
    { name: 'mobile', dependencies: ['setup'], use: { ...devices['iPhone 14'], viewport: { width: 390, height: 844 }, storageState: 'tests/e2e/.auth/user.json' } },
  ],
})
