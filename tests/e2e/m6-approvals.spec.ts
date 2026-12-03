import { execSync } from 'node:child_process'
import { expect, test, type Page } from '@playwright/test'
import { audit } from './support/a11y'
import { call, cleanUp, getTask, isoDay, LOCALES, msg, msgIn, mySub, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.10 part 2 — the M6.2 gaps of Figma row 20 (153:25694; dev notes 153:25985): the approval decided
 * inline in My Day (153:25699) and in the Inbox (153:25744), the row after the decision with Undo
 * (153:25790), the calendar's range bar and milestone pill (153:25888), the board's milestone card
 * (153:25915), the "Mentioned in …" line (153:25934) — en, hu, de, ru, es; desktop and phone; the WCAG
 * audit in both themes. Screenshots: test-results/m6-approvals/.
 */
test.use({ actionTimeout: 10_000 })
const ap = (l: Locale, key: string, values: Record<string, string | number> = {}) => msgIn('approvals', l, key, values)
async function shot(page: Page, name: string, l: Locale, mobile: boolean, theme = 'dark') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-approvals/${name}-${l}-${theme}-${mobile ? 'mobile' : 'desktop'}.png` })
}
const tinker = (php: string) => execSync('docker compose exec -T app php artisan tinker', { input: php, stdio: ['pipe', 'pipe', 'pipe'] }).toString()
/** The e2e account is alone and never told about its own actions: the "asked you to approve" line is written as the outbox would. */
function askLine(slug: string, taskId: string, sub: string, title: string) {
  tinker(`$w = DB::connection('pgsql_owner')->table('workspaces')->where('slug', '${slug}')->value('id'); DB::connection('pgsql_owner')->table('notifications')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $w, 'sub' => '${sub}', 'kind' => 'assigned', 'task_id' => '${taskId}', 'actor_sub' => '${sub}', 'data' => json_encode(['title' => ${JSON.stringify(title)}]), 'dedupe_key' => 'e2e:'.Str::ulid()]);`)
}
const workspaceId = (slug: string) => (tinker(`echo 'WS='.DB::connection('pgsql_owner')->table('workspaces')->where('slug', '${slug}')->value('id');`).match(/WS=([0-9A-Z]{26})/) ?? [])[1]!
const doc = (text: string, extra: unknown[] = []) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }, ...extra] }] })

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.10 approvals, ranges, milestones, mentions (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('My Day decides an approval inline; the result has Undo; the Inbox item decides through the same endpoint', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Marketing'))
      const me = await mySub(page, ws.slug)
      const approval = await newTask(page, ws.slug, { title: unique('Approve brand guide'), project_id: project.id, type: 'approval', assignee_sub: me, due_on: isoDay(0) })

      await page.goto(`/w/${ws.slug}`)
      const row = page.locator(`[data-task-id="${approval.id}"]`)
      await expect(row.getByTestId('approval-row')).toBeVisible()
      await expect(row).toContainText(project.name)
      if (isMobile) {
        // Below 1024 px one "Decide" button opens the bar (dev note 1).
        await expect(row.getByTestId('approval-approve')).toHaveCount(0)
        await row.getByTestId('approval-decide').click()
      }
      await expect(row.getByTestId('approval-approve')).toBeVisible()
      await shot(page, 'myday-row', l, isMobile)

      await row.getByTestId('approval-changes').click()
      await row.getByTestId('approval-comment').fill('Fix the hero crop')
      await row.getByTestId('approval-post').click()
      await expect(row.getByTestId('approval-outcome')).toContainText(ap(l, 'mine.changes_requested.reason', { reason: 'Fix the hero crop' }))
      await expect(row).toContainText(msg(l, 'tasklevel.approval.status.changes_requested'))
      await expect.poll(async () => (await getTask(page, ws.slug, approval.id)).approval_status, { intervals: [300, 700, 1000] }).toBe('changes_requested')
      await shot(page, 'myday-after', l, isMobile)
      await row.getByTestId('approval-undo').click()
      await expect.poll(async () => (await getTask(page, ws.slug, approval.id)).approval_status, { intervals: [300, 700, 1000] }).toBe('pending')
      await expect(row.getByTestId('approval-row')).toBeVisible()

      // Approve: done, yet the row stays for the Undo window.
      if (isMobile) await row.getByTestId('approval-decide').click()
      await row.getByTestId('approval-approve').click()
      await row.getByTestId('approval-post').click()
      await expect.poll(async () => (await getTask(page, ws.slug, approval.id)).completed, { intervals: [300, 700, 1000] }).toBe(true)
      await expect(page.locator(`[data-task-id="${approval.id}"]`).getByTestId('approval-outcome')).toContainText(msg(l, 'tasklevel.approval.status.approved'))

      // The Inbox line of an approval asked of me: the request note quoted, Approve · Request changes · Reject · Open.
      const asked = await newTask(page, ws.slug, { title: unique('Sign off copy'), project_id: project.id, type: 'approval', assignee_sub: me })
      const fresh = await getTask(page, ws.slug, asked.id)
      expect((await call(page, 'PATCH', `/api/v1/w/${ws.slug}/tasks/${asked.id}`, { description: doc('Logo spacing fixed, please check page 4.') }, { 'If-Match': `"${fresh.version}"`, 'If-Match-Description': `"${fresh.description_version ?? 1}"` })).status).toBe(200)
      askLine(ws.slug, asked.id, me, asked.title)
      await page.goto(`/w/${ws.slug}/inbox`)
      const item = page.getByTestId('inbox-approval').filter({ hasText: asked.title })
      await expect(item).toContainText(ap(l, 'quote', { text: 'Logo spacing fixed, please check page 4.' }))
      for (const key of ['approve', 'requestChanges', 'reject', 'open']) await expect(item.getByRole('button', { name: ap(l, key), exact: true })).toBeVisible()
      await shot(page, 'inbox-item', l, isMobile)
      await item.getByTestId('approval-reject').click()
      await item.getByTestId('approval-comment').fill('Out of scope this quarter')
      await item.getByTestId('approval-post').click()
      await expect(item.getByTestId('approval-outcome')).toContainText(ap(l, 'mine.rejected.reason', { reason: 'Out of scope this quarter' }))
      await expect.poll(async () => (await getTask(page, ws.slug, asked.id)).approval_status, { intervals: [300, 700, 1000] }).toBe('rejected')
      expect((await getTask(page, ws.slug, asked.id)).completed).toBe(false) // a rejected one stays open
      await shot(page, 'inbox-after', l, isMobile)
    })

    test('calendar: a range is one bar that wraps, a milestone a diamond pill; the board\'s milestone card; "Mentioned in …"', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug)
      const me = await mySub(page, ws.slug)
      const range = await newTask(page, ws.slug, { title: unique('Translate landing'), project_id: project.id, start_on: isoDay(0), due_on: isoDay(9), assignee_sub: me })
      const milestone = await newTask(page, ws.slug, { title: unique('Content freeze'), project_id: project.id, type: 'milestone', due_on: isoDay(1) })
      const single = await newTask(page, ws.slug, { title: unique('Review hero copy'), project_id: project.id, due_on: isoDay(2) })

      await page.goto(`/w/${ws.slug}/p/${project.id}/calendar`)
      const bars = page.locator(`.cal__seg[data-cal-task="${range.id}"]`)
      await expect(bars.first()).toHaveClass(/is-range/)
      await expect(page.locator(`.cal__seg[data-cal-task="${range.id}"].is-carry`)).toHaveCount(1) // it goes on into the next week row
      await expect(page.locator(`.cal__seg[data-cal-task="${milestone.id}"]`)).toHaveClass(/is-milestone/)
      await expect(page.locator(`.cal__seg[data-cal-task="${milestone.id}"] .cal__diamond`)).toBeVisible()
      await expect(page.locator(`.cal__seg[data-cal-task="${single.id}"]`)).not.toHaveClass(/is-range/)
      await shot(page, 'calendar', l, isMobile)

      await page.goto(`/w/${ws.slug}/p/${project.id}/board`)
      const card = page.locator(`.card[data-card-id="${milestone.id}"]`)
      await expect(card).toHaveClass(/is-milestone/)
      await expect(card).toContainText(msg(l, 'card.milestone'))
      await shot(page, 'board-milestone', l, isMobile)

      // A link from one task to another: the linked one's timeline says where (only a source one may see).
      const source = await newTask(page, ws.slug, { title: unique('Copy guidelines'), project_id: project.id })
      expect((await call(page, 'PATCH', `/api/v1/w/${ws.slug}/tasks/${source.id}`, { description: doc('See ', [{ type: 'taskRef', attrs: { id: single.id, workspace: workspaceId(ws.slug) } }]) }, { 'If-Match': `"${source.version}"`, 'If-Match-Description': '"1"' })).status).toBe(200)
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${single.id}`)
      const panel = page.locator('.panel[role="dialog"]')
      // Figma 153:25934: "… mentioned this task in “title” (task)" — the sentence after the name, in the person's language.
      const after = msg(l, 'richtext.taskRef.mentionedIn', { name: '\u0000', title: source.title, kind: 'task' }).split('\u0000')[1]!.trim()
      await expect(panel.locator('.activity', { hasText: source.title }).first()).toContainText(after)
      await shot(page, 'mentioned-in', l, isMobile)
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`the approval row, its result and the range picker pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(90_000)
        const ws = await workspace(page)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const found: string[] = []
          const check = async (name: string) => {
            await page.mouse.move(0, 0)
            await page.waitForTimeout(400)
            for (const v of await audit(page)) {
              const designPair = v.detail.includes('rgb(255, 255, 255) on rgb(91,124,255)') || (/^\w+[#.\w-]*\.vt-/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on'))
              // H34: the design package's pair — and VtDatePicker's own weekday header (text/tertiary on surface/1).
              const pickerHead = /^th "/.test(v.target) && v.detail.includes('rgb(98, 107, 125) on')
              if (v.rule === 'color-contrast' && (designPair || pickerHead)) continue
              found.push(`${name}: [${v.rule}] ${v.target} — ${v.detail}`)
            }
            await shot(page, `audit-${name}`, l, isMobile, theme)
          }
          const project = await newProject(page, ws.slug, unique('Audit'))
          const me = await mySub(page, ws.slug)
          const waiting = await newTask(page, ws.slug, { title: unique('Approve guide'), project_id: project.id, type: 'approval', assignee_sub: me, due_on: isoDay(0) })
          const decided = await newTask(page, ws.slug, { title: unique('Approve copy'), project_id: project.id, type: 'approval', assignee_sub: me, due_on: isoDay(0) })
          expect((await call(page, 'POST', `/api/v1/w/${ws.slug}/tasks/${decided.id}/approval`, { decision: 'rejected', comment: 'Out of scope' }, { 'If-Match': '"1"' })).status).toBe(200)
          await page.goto(`/w/${ws.slug}`)
          await expect(page.locator(`[data-task-id="${waiting.id}"]`).getByTestId('approval-row')).toBeVisible()
          await expect(page.locator(`[data-task-id="${decided.id}"]`).getByTestId('approval-outcome')).toBeVisible()
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('myday')

          const ranged = await newTask(page, ws.slug, { title: unique('Range'), project_id: project.id, start_on: isoDay(0), due_on: isoDay(3) })
          await page.goto(`/w/${ws.slug}/p/${project.id}/calendar`)
          await expect(page.locator(`.cal__seg[data-cal-task="${ranged.id}"]`).first()).toBeVisible()
          await check('calendar')
          await page.goto(`/w/${ws.slug}/p/${project.id}?task=${ranged.id}`)
          await page.locator('.panel[role="dialog"] dl.fields > dd').nth(1).locator('.value').click()
          await expect(page.locator(`.vt-datepicker__day[data-iso="${isoDay(3)}"]`)).toHaveAttribute('data-range', 'end')
          await check('range-picker')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
