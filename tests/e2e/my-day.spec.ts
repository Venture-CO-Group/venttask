import { test } from '@playwright/test'

/**
 * M1.4 gate (Figma 112:736, 112:1686, 112:1916), in en, hu, de, ru and es. Runs once local sign-in
 * works (H2a: VENTSSO_CLIENT_ID in .env). Until then: tests/Feature/Tasks/MyDayTest.php,
 * app/Modules/Localization/Tests/QuickAddParserTest.php, resources/js/myday/*.spec.ts and
 * resources/js/pages/MyDay.spec.ts.
 */
for (const locale of ['en', 'hu', 'de', 'ru', 'es']) {
  test.describe(`my day and quick add (${locale})`, () => {
    test.fixme('Q → title → Enter in ≤ 10 s; the task shows up in Today', async () => {})
    test.fixme('typed "tomorrow" / "#project" / "@name" / "!!" turn into chips; Backspace turns one back into text', async () => {})
    test.fixme('All workspaces shows every membership with workspace tags; one workspace narrows it', async () => {})
    test.fixme('"Do today" keeps the due date; after midnight the task is marked "from yesterday"', async () => {})
    test.fixme('a ticked task slides into the done group; the momentum line follows (0/0, 3/8, 8/8)', async () => {})
  })
}
