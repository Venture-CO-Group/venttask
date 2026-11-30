import { expect, test, type Page } from '@playwright/test'
import { call, cleanUp, newProject, newTask, unique, workspace } from './support/app'

/**
 * Browser crawl with ?locale=xx (non-production only): every visible string on every page must be
 * pseudo-localised (⟦…⟧), i.e. come from a message key. What people typed (names, titles) is theirs.
 * The same rule per component: resources/js/pages/pseudo-locale.spec.ts.
 */
async function offenders(page: Page, userContent: string[], initials: string[]): Promise<string[]> {
  const strings = await page.evaluate(() => {
    const out: string[] = []
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      const el = node.parentElement
      if (!el || el.closest('script, style, .vt-kbd') || !el.checkVisibility({ visibilityProperty: true, opacityProperty: false })) continue
      const text = node.textContent?.trim() ?? ''
      if (/\p{L}/u.test(text)) out.push(text)
    }
    for (const el of document.body.querySelectorAll<HTMLElement>('[placeholder],[title],[aria-label],[alt]')) {
      if (!el.checkVisibility()) continue
      for (const attr of ['placeholder', 'title', 'aria-label', 'alt']) {
        const value = el.getAttribute(attr)
        if (value && /\p{L}/u.test(value)) out.push(value)
      }
    }
    out.push(document.title)
    return out
  })
  const sorted = [...userContent].sort((a, b) => b.length - a.length)
  return [...new Set(strings)]
    .map((s) => sorted.reduce((acc, c) => acc.replaceAll(c, ''), s).trim())
    .filter((s) => !initials.includes(s)) // avatars and workspace marks: a name's first letter
    .filter((s) => /\p{L}{2,}/u.test(s) && !(s.includes('⟦') && s.includes('⟧')))
}

test('every visible string on every page is pseudo-localised (?locale=xx)', async ({ page }) => {
  test.setTimeout(90_000)
  const ws = await workspace(page)
  const project = await newProject(page, ws.slug)
  const section = await call<{ data: { id: string } }>(page, 'POST', `/api/v1/w/${ws.slug}/projects/${project.id}/sections`, { name: 'Sektion' })
  const title = unique('Aufgabe')
  const task = await newTask(page, ws.slug, { title, project_id: project.id, section_id: section.json.data.id, due_on: new Date().toISOString().slice(0, 10) })
  await call(page, 'PUT', `/api/v1/w/${ws.slug}/tasks/${task.id}/my-day`, {})
  const members = await call<{ data: { name: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/members`)
  const workspaces = await call<{ workspaces: { name: string }[] }>(page, 'GET', '/me/workspaces')
  const projects = await call<{ data: { name: string }[] }>(page, 'GET', `/api/v1/w/${ws.slug}/projects`)
  const day = await call<{ blocks: Record<string, { title: string }[]> }>(page, 'GET', '/api/v1/me/day?workspace=all')
  const names = members.json.data.map((m) => m.name)
  const userContent = [
    ...names, ...names.flatMap((n) => n.split(/\s+/)),
    ...workspaces.json.workspaces.map((w) => w.name),
    ...projects.json.data.map((p) => p.name),
    ...Object.values(day.json.blocks).flat().map((x) => x.title),
    title, 'Sektion', 'ventTask',
    // Dates are data formatted by Intl (the pseudo locale falls back to its English patterns), not
    // message strings: an overdue task left in the e2e account's workspace shows e.g. "Nov 29".
    ...Array.from({ length: 801 }, (_, i) => new Intl.DateTimeFormat('en', { month: 'short', day: 'numeric' }).format(new Date(Date.now() + (i - 400) * 86_400_000))),
  ]
  const initials = [...names, ...workspaces.json.workspaces.map((w) => w.name), ...projects.json.data.map((p) => p.name)].flatMap((n) => {
    const words = n.split(/\s+/).filter(Boolean)
    return [n[0]!.toUpperCase(), words.map((w) => w[0]!.toUpperCase()).join('').slice(0, 2)] // avatars: one or two letters
  })

  const pages = [
    `/w/${ws.slug}`,
    `/w/${ws.slug}/p/${project.id}`,
    `/w/${ws.slug}/p/${project.id}/board`,
    `/w/${ws.slug}/p/${project.id}?task=${task.id}`,
    '/workspaces/new',
  ]
  const found: Record<string, string[]> = {}
  for (const url of pages) {
    await page.goto(`${url}${url.includes('?') ? '&' : '?'}locale=xx`)
    await page.waitForLoadState('networkidle')
    await expect(page.locator('html')).toHaveAttribute('lang', 'xx')
    const bad = await offenders(page, userContent, initials)
    if (bad.length) found[url] = bad
  }
  await cleanUp(page)
  expect(found).toEqual({})
})
