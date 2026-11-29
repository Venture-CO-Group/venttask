import { expect, test, type Page } from '@playwright/test'
import { cleanUp, newProject, newTask, track, unique, useLocale, workspace, type Locale } from './support/app'

/**
 * The app shell in a real browser: Figma 112:736 (shell), 112:1176 (switcher), 120:9280 (toast)
 * and 120:9547 (motion) at 1440×900 and 390×844 (the desktop and mobile projects), in en, de and
 * ru. Screenshots land in test-results/shell/ for the /mockup-verify comparison with Figma.
 */

/** Every running or declared duration on the page, in ms (transitions and animations). */
async function longestMotion(page: Page): Promise<{ ms: number; where: string }> {
  return page.evaluate(() => {
    const toMs = (v: string) => Math.max(0, ...v.split(',').map((x) => (x.trim().endsWith('ms') ? parseFloat(x) : parseFloat(x) * 1000)).filter((n) => !Number.isNaN(n)))
    let worst = { ms: 0, where: '' }
    for (const el of document.querySelectorAll<HTMLElement>('body *')) {
      const style = getComputedStyle(el)
      const ms = Math.max(toMs(style.transitionDuration), style.animationName !== 'none' ? toMs(style.animationDuration) : 0)
      if (ms > worst.ms) worst = { ms, where: `${el.tagName.toLowerCase()}.${String(el.className).split(' ').slice(0, 2).join('.')}` }
    }
    return worst
  })
}

test.describe('under prefers-reduced-motion', () => {
  test.use({ reducedMotion: 'reduce' })

  test('every shell animation (incl. VtToast / VtPopover) is still: at most the crossfade', async ({ page }) => {
    await page.goto('/workspaces/new')
    await useLocale(page, 'en')
    const ws = await workspace(page)
    const project = await newProject(page, ws.slug)
    const task = await newTask(page, ws.slug, { title: unique('Still'), project_id: project.id })
    await page.goto(`/w/${ws.slug}/p/${project.id}`)
    const crossfade = await page.evaluate(() => parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--vt-motion-crossfade-duration')))
    expect(await longestMotion(page)).toMatchObject({ ms: expect.any(Number) })
    expect((await longestMotion(page)).ms).toBeLessThanOrEqual(crossfade)

    // A popover (the sort menu), a toast (completing a task) and the panel, all open at once.
    await page.getByRole('checkbox', { name: new RegExp(task.title) }).click()
    await page.locator('.row__text', { hasText: task.title }).click()
    await expect(page.locator('.panel')).toBeVisible()
    const worst = await longestMotion(page)
    expect(worst.ms, worst.where).toBeLessThanOrEqual(crossfade)
    await cleanUp(page)
  })
})

for (const locale of ['en', 'de', 'ru'] as Locale[]) {
  test(`shell, switcher and toast fit the Figma frames (${locale})`, async ({ page, isMobile }, info) => {
    await page.goto('/workspaces/new')
    await useLocale(page, locale)
    const ws = await workspace(page)
    // A long project list: the navigation scrolls, the person stays pinned at the bottom.
    if (!isMobile && locale === 'en') for (let i = 0; i < 25; i++) await newProject(page, ws.slug)
    page.on('response', async (r) => {
      if (r.request().method() === 'POST' && r.url().endsWith('/quick-add') && r.status() === 201) track(ws.slug, ((await r.json()) as { data: { id: string } }).data.id)
    })
    await page.goto(`/w/${ws.slug}`)
    await expect(page.locator('[data-block="today"]')).toBeVisible() // loaded, not "Loading tasks…"
    const shot = (name: string) => page.screenshot({ path: `test-results/shell/${info.project.name}-${locale}-${name}.png` })

    // No horizontal page scroll, and no label cut off by its box (DE / RU are long).
    const fits = () => page.evaluate(() => {
      const cut = [...document.querySelectorAll<HTMLElement>('button, a, [role="menuitem"], .vt-toast, h1, h2, h3')]
        .filter((el) => el.checkVisibility() && el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).overflowX !== 'visible' && getComputedStyle(el).textOverflow !== 'ellipsis')
        .map((el) => el.textContent?.trim().slice(0, 40))
      return { scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth, cut }
    })
    expect(await fits()).toEqual({ scroll: 0, cut: [] })
    if (!isMobile) {
      // The sidebar's bottom row (the signed-in person) is fully on screen (Figma 112:736).
      const user = await page.locator('.shell__user').boundingBox()
      expect(user!.y + user!.height).toBeLessThanOrEqual(page.viewportSize()!.height)
    }
    await shot('shell')

    // The workspace switcher (a sidebar popover on desktop, the "Me" tab's sheet on a phone).
    if (isMobile) await page.locator('.shell__tabbar').getByRole('button').last().click()
    else await page.locator('.shell__sidebar').getByRole('button').first().click()
    await expect(page.getByRole('dialog').or(page.getByTestId('switcher-panel')).first()).toBeVisible()
    expect((await fits()).scroll).toBe(0)
    await shot('switcher')
    await page.keyboard.press('Escape')

    // A toast: quick-add a task.
    const input = page.locator('.quick__input')
    await input.fill(unique('Toast'))
    await input.press('Enter')
    await expect(page.locator('.vt-toast').first()).toBeVisible()
    expect(await fits()).toEqual({ scroll: 0, cut: [] })
    await shot('toast')
    await cleanUp(page)
  })
}
