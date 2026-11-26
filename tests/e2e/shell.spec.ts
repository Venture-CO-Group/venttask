import { test } from '@playwright/test'

/**
 * /mockup-verify of the app shell against Figma 112:736 (shell), 112:1176 (switcher),
 * 120:9280 (toast) and 120:9547 (motion) at 1440×900 and 390×844, in en, de and ru.
 * Needs a signed-in session through ventSSO's OIDC test client — HUMAN-QUEUE H2. Until then the
 * shell is covered at component level: resources/js/layouts/AppShell.spec.ts,
 * components/WorkspaceSwitcher.spec.ts, design.spec.ts and tests/e2e/reduced-motion.spec.ts.
 */
test.fixme('every shell animation (incl. VtToast / VtPopover) is still under prefers-reduced-motion', async () => {})

for (const locale of ['en', 'de', 'ru']) {
  test.fixme(`shell, switcher and toast match the Figma frames (${locale})`, async () => {})
}
