import { test } from '@playwright/test'

/**
 * M1.3 gate (Figma 114:3248, 114:5098), in en, hu, de, ru and es. Runs once local sign-in works
 * (H2a: set VENTSSO_CLIENT_ID in .env). Until then: resources/js/project/TaskPanel.spec.ts,
 * useTaskDetail.spec.ts and pages/Project/Show.spec.ts cover the same behaviour.
 */
for (const locale of ['en', 'hu', 'de', 'ru', 'es']) {
  test.describe(`task panel (${locale})`, () => {
    test.fixme('opens from a title with ?task=, Back and Esc close it, focus returns to the row', async () => {})
    test.fixme('each field saves at once; a refused save jumps back with an error toast', async () => {})
    test.fixme('pickers: assignee search, due date (today / tomorrow / next week, time, start), priority 1–4 and 0, projects', async () => {})
    test.fixme('subtasks: add with Enter, complete, open one in the panel; the counter follows', async () => {})
    test.fixme('the view behind stays visible under the veil and keeps scrolling', async () => {})
  })
}
