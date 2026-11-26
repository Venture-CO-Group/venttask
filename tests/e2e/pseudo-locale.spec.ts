import { test } from '@playwright/test'

/**
 * Browser crawl with ?locale=xx: every visible string must be pseudo-localised (⟦…⟧).
 * Needs a signed-in session through ventSSO's OIDC test client — HUMAN-QUEUE H2.
 * Until then the same check runs per page component in resources/js/pages/pseudo-locale.spec.ts.
 */
test.fixme('every visible string on every page is pseudo-localised (?locale=xx)', async () => {})
