import { test } from '@playwright/test'

/**
 * M1.2 gate (docs/prompts/M1.2-list-board.md), in en, hu, de, ru and es. Needs a signed-in session
 * through ventSSO's OIDC test client — HUMAN-QUEUE H2. Until then the same behaviour is covered at
 * component and API level: resources/js/project/*.spec.ts, resources/js/pages/Project/Show.spec.ts,
 * tests/Feature/Tasks/ListBoardBackendTest.php.
 */
for (const locale of ['en', 'hu', 'de', 'ru', 'es']) {
  test.describe(`list and board (${locale})`, () => {
    test.fixme('list: inline edit of title, assignee, due date, priority; a new task at a section end with Enter', async () => {})
    test.fixme('multi-select + bulk bar (assign, due, move, delete): one toast, one Undo restores all', async () => {})
    test.fixme('board: drag within and between columns; into the done column completes, out of it reopens', async () => {})
    test.fixme('keyboard moves ⌘↑↓ / ⌘←→; the screen reader hears the new place', async () => {})
    test.fixme('WIP limit exceeded: amber badge, nothing blocked', async () => {})
    test.fixme('filter / sort / group are remembered per person and per project', async () => {})
    test.fixme('an optimistic change jumps back with an error toast when the server refuses', async () => {})
  })
}

test.fixme('2 000 rows scroll near 60 fps (performance trace)', async () => {})
