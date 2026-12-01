import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { expect, test, type Page } from '@playwright/test'
import { IntlMessageFormat } from 'intl-messageformat'
import { audit } from './support/a11y'
import { call, cleanUp, errorToast, LOCALES, msg, newProject, newTask, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * M6.6 part B (spec 23.6) — E3 public forms (Figma 145:23561 editor, 145:24047 public page) and E4
 * proofing (145:24140) in en, hu, de, ru and es, on a desktop (1440×900) and a phone (390×844): the
 * editor from the project ··· menu, a mapped custom field, files allowed, the link regenerated; the
 * public page in the browser's language — errors on top, a response with a file becoming a task
 * with the submitter on it; paused; pins on a clean image with a thread, resolve, subtask; the WCAG
 * audit on the editor, the public page and the lightbox in both themes. Screenshots:
 * test-results/m6-forms/.
 */
test.use({ actionTimeout: 10_000 })

async function shot(page: Page, name: string, locale: Locale, mobile: boolean, theme = '') {
  await page.waitForTimeout(400)
  await page.screenshot({ path: `test-results/m6-forms/${name}-${locale}${theme ? `-${theme}` : ''}-${mobile ? 'mobile' : 'desktop'}.png`, fullPage: true })
}

/** A lazy screen catalogue (lang/{locale}/formeditor.json, proofing.json), formatted like msg(). */
function ns(locale: Locale, file: 'formeditor' | 'proofing', key: string, values: Record<string, string | number> = {}): string {
  let node: unknown = JSON.parse(readFileSync(`lang/${locale}/${file}.json`, 'utf8'))
  for (const part of key.split('.')) node = (node as Record<string, unknown>)[part]
  const text = String(node)
  if (/[{]\w+, plural/.test(text)) return String(new IntlMessageFormat(text, locale).format(values))
  return text.replace(/\{(\w+)\}/g, (_, name: string) => String(values[name] ?? `{${name}}`))
}

/** The public page's own catalogue (lang/{locale}/publicform.json). */
function pf(locale: Locale, key: string, values: Record<string, string | number> = {}): string {
  let node: unknown = JSON.parse(readFileSync(`lang/${locale}/publicform.json`, 'utf8'))
  for (const part of key.split('.')) node = (node as Record<string, unknown>)[part]
  return String(node).replace(/\{(\w+)\}/g, (_, name: string) => String(values[name] ?? `{${name}}`))
}

const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAQAAAADCAIAAAA7ljmRAAAAFklEQVR4nGNk+M/AwMDAxMDAwMDAAAAWJQIBnD9w5wAAAABJRU5ErkJggg==', 'base64')

/**
 * ventSec is a Null driver on the dev stack (every file "unscanned"): the scan's verdict for one
 * image is written straight into the dev database, as the Pest tests do — the original PNG doubles
 * as its preview. Test fixture only.
 */
function markClean(fileId: string) {
  if (!/^[0-9A-HJKMNP-TV-Z]{26}$/.test(fileId)) throw new Error('not a file id')
  execFileSync('docker', ['compose', 'exec', '-T', 'postgres', 'sh', '-c', `psql -U "$POSTGRES_USER" -d venttask -tAc "update files set scan_status = 'clean', thumbnail_key = storage_key, scanned_at = now() where id = '${fileId}'"`], { stdio: 'pipe' })
}

async function cleanImage(page: Page, slug: string, taskId: string, name = 'hero-v3.png'): Promise<string> {
  const started = await call<{ data: { id: string }; upload: { url: string; headers: Record<string, string> } }>(page, 'POST', `/api/v1/w/${slug}/tasks/${taskId}/files`, { name, mime: 'image/png', bytes: PNG.length })
  expect(started.status).toBe(201)
  const put = await page.request.put(started.json.upload.url, { data: PNG, headers: started.json.upload.headers, ignoreHTTPSErrors: true })
  expect(put.ok()).toBe(true)
  expect((await call(page, 'POST', `/api/v1/w/${slug}/files/${started.json.data.id}/complete`)).status).toBe(200)
  // The scan job runs on the queue; wait for its (unscanned) verdict before writing the clean one.
  await expect.poll(async () => (await call<{ data: { id: string; scan_status: string }[] }>(page, 'GET', `/api/v1/w/${slug}/tasks/${taskId}/files`)).json.data.find((f) => f.id === started.json.data.id)?.scan_status, { timeout: 15_000 }).not.toBe('pending')
  markClean(started.json.data.id)
  return started.json.data.id
}

async function newForm(page: Page, slug: string, projectId: string, changes: Record<string, unknown> = {}) {
  const made = await call<{ data: { id: string; name: string; version: number; url: string; questions: unknown[] } }>(page, 'POST', `/api/v1/w/${slug}/projects/${projectId}/forms`, { name: unique('Request intake') })
  expect(made.status).toBe(201)
  if (Object.keys(changes).length === 0) return made.json.data
  const saved = await call<{ data: { id: string; name: string; version: number; url: string; questions: unknown[] } }>(page, 'PATCH', `/api/v1/w/${slug}/forms/${made.json.data.id}`, changes, { 'If-Match': `"${made.json.data.version}"` })
  expect(saved.status).toBe(200)
  return saved.json.data
}

for (const locale of LOCALES) {
  const l = locale as Locale
  test.describe(`M6.6 part B (${locale})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.goto('/workspaces/new')
      await useLocale(page, l)
    })
    test.afterEach(async ({ page }) => cleanUp(page))

    test('forms: the editor from the ··· menu, a mapped field, files, a new link; the public page makes a task', async ({ page, isMobile }) => {
      test.setTimeout(90_000)
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Website relaunch'))
      await call(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/fields`, { name: 'Type', type: 'select', options: [{ name: 'New page' }, { name: 'Bug' }] })
      await page.goto(`/w/${ws.slug}/p/${project.id}`)
      await page.getByTestId('project-header-menu').click()
      await page.getByRole('menuitem', { name: msg(l, 'forms.menuItem') }).click()
      await expect(page).toHaveURL(new RegExp(`/p/${project.id}/forms$`))
      await expect(page.getByText(ns(l, 'formeditor', 'emptyTitle'))).toBeVisible()
      await page.getByTestId('forms-create').click()
      await expect(page.getByTestId('form-builder')).toContainText(ns(l, 'formeditor', 'maps.title'))
      const formName = ns(l, 'formeditor', 'newFormName')
      const forms = async () => (await call<{ data: { id: string; url: string; allow_files: boolean; questions: unknown[] }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/forms`)).json.data

      // A custom field question and files.
      await page.getByTestId('form-add-question').click()
      await page.getByRole('menuitem', { name: ns(l, 'formeditor', 'add.field', { name: 'Type' }) }).click()
      // The new question opens in its editor (Figma 159:26299): the field's type, fixed.
      await expect(page.getByTestId('form-question-type')).toHaveText(ns(l, 'formeditor', 'types.single'))
      await page.getByTestId('form-question-done').click()
      await expect(page.getByTestId('form-question-field')).toContainText(ns(l, 'formeditor', 'maps.field', { name: 'Type' }))
      // A choice question of its own: Single choice, a second option, Required.
      await page.getByTestId('form-add-question').click()
      await page.getByTestId('form-add-text').click()
      await page.getByTestId('form-question-label').fill('Which page?')
      await page.getByTestId('form-question-label').press('Enter')
      await expect.poll(async () => JSON.stringify((await forms())[0]?.questions ?? [])).toContain('Which page?')
      await page.getByTestId('form-question-type').selectOption('single')
      await page.getByTestId('form-add-option').click()
      await expect(page.getByTestId('form-question-editor').locator('.fm__option')).toHaveCount(2)
      await page.getByTestId('form-question-editor').getByRole('switch', { name: ns(l, 'formeditor', 'required') }).click()
      await shot(page, 'question-editor', l, isMobile)
      await page.getByTestId('form-question-done').click()
      await expect(page.getByTestId('form-question-text')).toContainText('Which page? *')
      await page.getByTestId('form-allow-files').click()
      await expect(page.getByTestId('form-builder')).toContainText(ns(l, 'formeditor', 'maps.files', { count: 5, size: 20 }))
      // A new link: the old one is gone.
      await expect.poll(async () => (await forms())[0]?.allow_files).toBe(true)
      const old = (await forms())[0]!.url
      await page.getByTestId('form-regenerate').click()
      await expect(page.locator('.vt-toast').filter({ hasText: ns(l, 'formeditor', 'linkRegenerated') })).toBeVisible()
      const url = (await forms())[0]!.url
      expect(url).not.toBe(old)
      await shot(page, 'editor', l, isMobile)
      expect((await page.request.get(old.replace(/^https?:\/\/[^/]+/, ''))).status()).toBe(404)

      // The public page in the browser's language; problems on top, focus to the first.
      const path = url.replace(/^https?:\/\/[^/]+/, '')
      // The browser's language picks the page's (Pest covers Accept-Language; Chromium keeps its own
      // header on navigations, so the flow names the language the switcher's way).
      await page.goto(`${path}?lang=${l}`)
      await expect(page.locator('html')).toHaveAttribute('lang', l)
      await expect(page.getByRole('button', { name: pf(l, 'submit') })).toBeVisible()
      await page.getByRole('button', { name: pf(l, 'submit') }).click()
      await expect(page.locator('[data-summary]')).toBeVisible()
      await expect(page.locator('[data-summary]')).toContainText(pf(l, 'errors.form_answer_required'))
      await expect(page.locator('#q-name')).toBeFocused()
      await shot(page, 'public-errors', l, isMobile)

      const title = unique('New landing page')
      await page.getByLabel(pf(l, 'defaults.name')).fill('Kiss Péter')
      await page.getByLabel(pf(l, 'defaults.email')).fill('peter@client.example')
      await page.getByLabel(pf(l, 'defaults.title')).fill(title)
      await page.getByLabel(pf(l, 'defaults.details')).fill('Spring campaign.\nTwo pages.')
      await page.locator('.pf-chip').filter({ hasText: 'Bug' }).click()
      await page.locator('.pf-chip').filter({ hasText: ns(l, 'formeditor', 'option', { n: 2 }) }).click()
      await page.locator('[data-files]').setInputFiles({ name: 'brief.png', mimeType: 'image/png', buffer: PNG })
      await expect(page.locator('[data-file-list] li')).toHaveCount(1)
      await page.waitForTimeout(2100) // the "too fast" guard
      await page.getByRole('button', { name: pf(l, 'submit') }).click()
      await expect(page.locator('[data-done]')).toContainText(pf(l, 'done.title'))
      await expect(page.locator('[data-done]')).toContainText(/F-[0-9A-Z]{8}/)
      await expect(page.locator('[data-done] .pf-note')).toHaveCount(0) // the file went up
      await shot(page, 'public-done', l, isMobile)

      // The task: in the project, with who sent it; the file waits for the scan.
      const board = await call<{ data: { id: string; title: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/tasks`)
      const task = board.json.data.find((x) => x.title === title)
      expect(task).toBeTruthy()
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task!.id}`)
      // Figma 159:26464: "Source · Submitted via form · <form>" (a link for its admin) and the submitter.
      await expect(page.getByTestId('task-submission')).toContainText(msg(l, 'forms.via', { form: formName }))
      await expect(page.getByTestId('task-submission').getByRole('link')).toHaveAttribute('href', new RegExp(`/p/${project.id}/forms\\?form=`))
      await expect(page.getByTestId('task-submitter')).toHaveText(msg(l, 'forms.submitterNamed', { name: 'Kiss Péter', email: 'peter@client.example' }))
      await expect(page.getByTestId('file-from-form')).toHaveText(msg(l, 'forms.fromForm'))
      await shot(page, 'panel-source', l, isMobile)
    })

    test('forms: the switcher and the ··· menu — rename, duplicate, pause, delete with a confirm (Figma 159:26237, 159:26354)', async ({ page, isMobile }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Intake'))
      const first = await newForm(page, ws.slug, project.id)
      await page.goto(`/w/${ws.slug}/p/${project.id}/forms`)
      await expect(page.getByTestId('forms-switcher')).toContainText(first.name as string)

      // Rename inline.
      await page.getByTestId('form-menu').click()
      await page.getByTestId('form-rename').click()
      await page.getByTestId('form-name').fill('Bug intake')
      await page.getByTestId('form-name').press('Enter')
      await expect(page.getByTestId('forms-switcher')).toContainText('Bug intake')
      // Duplicate: a new form, its own link, no responses.
      await page.getByTestId('form-menu').click()
      await page.getByTestId('form-duplicate').click()
      const copyName = ns(l, 'formeditor', 'copyOf', { name: 'Bug intake' })
      await expect(page.getByTestId('forms-switcher')).toContainText(copyName)
      const list = async () => (await call<{ data: { id: string; name: string; url: string; enabled: boolean; responses: number }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects/${project.id}/forms`)).json.data
      await expect.poll(async () => (await list()).length).toBe(2)
      const [a, b] = await list()
      expect(a!.url).not.toBe(b!.url)
      // Pause: the badge, the switcher's "(paused)", the public page's paused card.
      await page.getByTestId('form-menu').click()
      await page.getByTestId('form-pause').click()
      await expect(page.getByTestId('form-paused')).toBeVisible()
      await expect.poll(async () => (await list()).find((f) => f.name === copyName)?.enabled).toBe(false)
      await page.getByTestId('forms-switcher').click()
      await expect(page.getByRole('menuitem', { name: ns(l, 'formeditor', 'pausedName', { name: copyName }) })).toBeVisible()
      await shot(page, 'switcher', l, isMobile)
      await page.keyboard.press('Escape')
      // Delete asks first; the link dies at once.
      await page.getByTestId('form-menu').click()
      await page.getByTestId('form-delete').click()
      await expect(page.getByTestId('form-delete-confirm')).toContainText(ns(l, 'formeditor', 'deleteBody', { count: 0 }))
      await shot(page, 'delete-confirm', l, isMobile)
      await page.getByTestId('form-delete-yes').click()
      await expect(page.getByTestId('forms-switcher')).toContainText('Bug intake')
      await expect.poll(async () => (await list()).length).toBe(1)
      expect((await page.request.get(b!.name === copyName ? b!.url.replace(/^https?:\/\/[^/]+/, '') : a!.url.replace(/^https?:\/\/[^/]+/, ''))).status()).toBe(404)
    })

    test('forms: a paused form says so; a refused save jumps back with an error toast', async ({ page }) => {
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Paused'))
      const form = await newForm(page, ws.slug, project.id, { enabled: false })
      const response = await page.request.get(`${form.url.replace(/^https?:\/\/[^/]+/, '')}?lang=${l}`)
      expect(response.status()).toBe(200)
      expect(await response.text()).toContain(pf(l, 'paused.title').replace(/'/g, '&#039;'))

      await page.goto(`/w/${ws.slug}/p/${project.id}/forms`)
      await expect(page.getByTestId('form-paused')).toBeVisible()
      await page.route(/\/api\/v1\/w\/[^/]+\/forms\/[0-9A-Z]{26}$/, (route) => (route.request().method() === 'PATCH' ? route.fulfill({ status: 500, contentType: 'application/json', body: '{"message":"x","errors":{},"code":"server_error"}' }) : route.continue()))
      await page.getByTestId('form-allow-files').click()
      await expect(errorToast(page)).toBeVisible()
      await expect(page.getByTestId('form-builder')).not.toContainText(ns(l, 'formeditor', 'fileRow'))
    })

    test('proofing: pins in their colours, thread, resolve, subtask; ‹ › to the next image; delete asks first (Figma 159:26491, 159:26541)', async ({ page, isMobile }) => {
      test.setTimeout(120_000)
      const ws = await workspace(page)
      const project = await newProject(page, ws.slug, unique('Proofing'))
      const task = await newTask(page, ws.slug, { title: unique('Review hero'), project_id: project.id })
      const image = await cleanImage(page, ws.slug, task.id)
      await cleanImage(page, ws.slug, task.id, 'hero-v4.png')
      await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
      await page.getByTestId(`proof-open-${image}`).click()
      const box = page.getByTestId('proofing')
      await expect(box).toBeVisible()
      await expect(box.getByText(ns(l, 'proofing', 'empty'))).toBeVisible()
      if (isMobile) await expect(page.getByTestId('proofing-sheet')).toContainText(ns(l, 'proofing', 'phoneHint'))

      // A click / tap on the image drops a dashed pin there until its first comment is saved.
      const drop = async (text: string) => {
        // The pins (and whether this person may pin) load with the image: retry the click until a draft shows.
        await expect(async () => {
          await page.getByTestId('proofing-image').click({ position: { x: 20, y: 20 } })
          await expect(page.getByTestId('proofing-draft')).toBeVisible({ timeout: 1000 })
        }).toPass({ timeout: 10_000 })
        await box.getByRole('textbox', { name: ns(l, 'proofing', 'newPin') }).fill(text)
        await page.getByTestId('proofing-post').click()
        await expect(page.getByTestId('proofing-draft')).toHaveCount(0)
      }
      await drop('Logo too close to the edge.')
      await expect(page.getByTestId('pin-1')).toBeVisible()
      await expect(page.getByTestId('pin-1')).toHaveAttribute('data-tone', 'accent')
      await expect(page.getByTestId('thread-1')).toContainText('Logo too close to the edge.')
      await page.getByTestId('thread-1').getByRole('textbox').fill('Fixed in v4.')
      await page.getByTestId('thread-1').getByRole('button', { name: ns(l, 'proofing', 'reply') }).click()
      await expect(page.getByTestId('thread-1')).toContainText('Fixed in v4.')
      await shot(page, 'proofing', l, isMobile)

      // Make subtask, resolve, show resolved — the panel's buttons on a desktop, the ··· menu on a phone.
      const act = async (label: string, testid: string) => {
        if (isMobile) {
          await page.getByTestId('proofing-more').click()
          await page.getByRole('menuitem', { name: label, exact: true }).click()
        } else {
          await page.getByTestId(testid).click()
        }
      }
      // H66 (1): the pin's ··· marks it — changes needed (danger), a question (info); it stays after a reload.
      const markAs = async (kind: 'changes' | 'question') => {
        if (isMobile) await page.getByTestId('proofing-more').click()
        else await page.getByTestId('pin-menu-1').click()
        await page.getByRole('menuitem', { name: ns(l, 'proofing', `markAs.${kind}`), exact: true }).click()
      }
      await markAs('changes')
      await expect(page.getByTestId('pin-1')).toHaveAttribute('data-tone', 'danger')
      await expect(page.getByTestId('thread-1')).toContainText(ns(l, 'proofing', 'kind.changes'))
      await markAs('question')
      await expect(page.getByTestId('pin-1')).toHaveAttribute('data-tone', 'info')
      await page.getByTestId('proofing-next').click()
      await page.getByTestId('proofing-prev').click()
      await expect(page.getByTestId('pin-1')).toHaveAttribute('data-tone', 'info')
      await shot(page, 'proofing-kind', l, isMobile)

      await act(ns(l, 'proofing', 'makeSubtask'), 'pin-subtask-1')
      await expect(page.locator('.vt-toast').filter({ hasText: ns(l, 'proofing', 'subtaskCreated') })).toBeVisible()
      await expect(page.getByTestId('thread-1').getByRole('link')).toContainText('Logo too close to the edge.')
      await act(ns(l, 'proofing', 'resolve'), 'pin-resolve-1')
      await expect(page.getByTestId('pin-1')).toHaveCount(0)
      if (isMobile) await act(ns(l, 'proofing', 'showResolved'), '')
      else await box.getByRole('switch', { name: ns(l, 'proofing', 'showResolved') }).click()
      await expect(page.getByTestId('pin-1')).toHaveAttribute('data-tone', 'success')

      // ‹ › on the image: the next one, its own pins; a pin with a reply asks before it goes.
      await page.getByTestId('proofing-next').click()
      await expect(box.getByRole('heading')).toContainText('hero-v4.png')
      await expect(page.getByTestId('pin-1')).toHaveCount(0)
      await drop('Crop is off.')
      await page.getByTestId('thread-1').getByRole('textbox').fill('Agreed.')
      await page.getByTestId('thread-1').getByRole('button', { name: ns(l, 'proofing', 'reply') }).click()
      await expect(page.getByTestId('thread-1')).toContainText('Agreed.')
      await page.getByTestId('pin-delete-1').click()
      await expect(page.getByTestId('pin-delete-confirm')).toHaveText(ns(l, 'proofing', 'deleteBody', { count: 1 }))
      await shot(page, 'proofing-delete', l, isMobile)
      await page.getByTestId('pin-delete-yes').click()
      await expect(page.getByTestId('pin-1')).toHaveCount(0)
      await expect(page.locator('.vt-toast').filter({ hasText: ns(l, 'proofing', 'deleted') })).toBeVisible()
      await page.getByTestId('proofing-prev').click()
      await expect(box.getByRole('heading')).toContainText('hero-v3.png')
      await page.getByTestId('proofing-close').click()
      await expect(box).toHaveCount(0)
      // The activity says where.
      await expect(page.getByText(msg(l, 'collab.activity.pin_comment', { name: '', file: 'hero-v3.png', number: 1 }).trim()).first()).toBeVisible()
    })

    for (const theme of ['dark', 'light'] as const) {
      test(`forms and proofing pass the WCAG audit (${theme})`, async ({ page, isMobile }) => {
        test.setTimeout(120_000)
        expect((await call(page, 'PATCH', '/api/v1/me/preferences', { theme })).status).toBe(200)
        try {
          const ws = await workspace(page)
          const project = await newProject(page, ws.slug, unique('Audit'))
          const field = (await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/fields`, { name: 'Type', type: 'select', options: [{ name: 'New page' }, { name: 'Bug' }] })).json.data.id
          const draft = await newForm(page, ws.slug, project.id)
          const form = await newForm(page, ws.slug, project.id, {
            questions: [...(draft.questions as unknown[]), { key: 'type', label: 'Request type', required: true, target: 'field', field_id: field }, { key: 'due', label: 'Wanted by', target: 'due' }],
            allow_files: true, intro: 'Tell us what you need.',
          })
          const task = await newTask(page, ws.slug, { title: unique('Review hero'), project_id: project.id })
          const image = await cleanImage(page, ws.slug, task.id)
          await call(page, 'POST', `/api/v1/w/${ws.slug}/files/${image}/pins`, { x: 0.3, y: 0.4, kind: 'changes', body: { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Headline overlaps.' }] }] } }) // H66 (1): its badge and ··· in the audit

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
          await page.goto(`/w/${ws.slug}/p/${project.id}/forms`)
          await expect(page.getByTestId('form-builder')).toBeVisible()
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('editor')
          await page.getByTestId('form-question-title').getByRole('button').first().click()
          await expect(page.getByTestId('form-question-editor')).toBeVisible()
          await check('question-editor')
          await page.getByTestId('form-menu').click()
          await check('form-menu')
          await page.getByTestId('form-delete').click()
          await expect(page.getByTestId('form-delete-confirm')).toBeVisible()
          await check('form-delete')
          await page.keyboard.press('Escape')

          await page.emulateMedia({ colorScheme: theme })
          await page.goto(`${form.url.replace(/^https?:\/\/[^/]+/, '')}?lang=${l}`)
          expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
          await check('public')
          await page.getByRole('button', { name: pf(l, 'submit') }).click()
          await expect(page.locator('[data-summary]')).toBeVisible()
          await check('public-errors')
          await page.goto(`/f/${'x'.repeat(43)}?lang=${l}`)
          await check('public-missing')
          const paused = await newForm(page, ws.slug, project.id, { enabled: false })
          await page.goto(`${paused.url.replace(/^https?:\/\/[^/]+/, '')}?lang=${l}`)
          await expect(page.locator('.pf-state')).toBeVisible()
          await check('public-paused')
          await page.setExtraHTTPHeaders({})

          await page.goto(`/w/${ws.slug}/p/${project.id}?task=${task.id}`)
          await page.getByTestId(`proof-open-${image}`).click()
          await expect(page.getByTestId('pin-1')).toBeVisible()
          await page.getByTestId('proofing-image').click({ position: { x: 10, y: 10 } })
          await check('proofing')
          await page.keyboard.press('Escape')
          await page.getByTestId('pin-delete-1').click()
          await check('proofing-delete')
          expect(found, found.join('\n')).toEqual([])
        } finally {
          await page.setExtraHTTPHeaders({})
          await call(page, 'PATCH', '/api/v1/me/preferences', { theme: 'dark' })
        }
      })
    }
  })
}
