import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import ShareBoardDialog from './ShareBoardDialog.vue'
import type { BoardLinkState } from './api'

enableAutoUnmount(afterEach)

/*
 * M7.9 (Figma 167:26634 dev notes 1–3): the project admin's Share dialog — turn the public link on,
 * copy it, choose the fields, regenerate and turn off with an Undo (no confirmation, rule 4); every
 * change optimistic, a refusal jumps back with an error toast (rule 6); a private project or a
 * switched-off workspace keeps the toggle disabled and says why.
 */
const URL_ = 'https://task.ventureco.app/b/Xk2pQ9abcdefghijklmnopqrstuvwxyz0123456789A'
const live = (version = 1, options = { show_assignees: false, show_due: true, show_labels: true }): BoardLinkState => ({
  available: true, reason: null, link: { url: URL_, options, version, created_at: '2026-12-02T10:00:00+00:00' },
})
let calls: { method: string; url: string; body: Record<string, unknown> | null; headers: Record<string, string> }[]
let answers: Record<string, () => Response>

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status })

beforeEach(() => {
  calls = []
  useToast().clear()
  answers = { GET: () => json({ data: { available: true, reason: null, link: null } }) }
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    calls.push({ method, url, body: init.body ? JSON.parse(String(init.body)) : null, headers: (init.headers ?? {}) as Record<string, string> })
    const key = url.endsWith('/regenerate') ? 'REGENERATE' : method
    return (answers[key] ?? (() => json({ message: 'no', errors: {}, code: 'server_error' }, 500)))()
  }))
})
afterEach(() => vi.unstubAllGlobals())

const open = async () => {
  const w = mount(ShareBoardDialog, { attachTo: document.body, props: { slug: 'alpha', project: { id: '01JPROJECT0000000000000000', name: 'Website relaunch' } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })
  // The dialog's texts load lazily (lang/*/boardlink.json) before it shows anything.
  await vi.waitFor(() => expect(document.querySelector('[data-testid="share-board-toggle"]')).not.toBeNull())
  return w
}
const q = <T extends HTMLElement = HTMLElement>(sel: string) => document.querySelector<T>(sel)
const toggle = () => q<HTMLButtonElement>('[data-testid="share-board-toggle"] button')!
const toasts = () => useToast().toasts.map((x) => x.title)

describe('the Share dialog — M7.9', () => {
  it('turns the link on optimistically and shows it masked, with the fields to choose (assignees off by default)', async () => {
    let resolve: (r: Response) => void = () => undefined
    await open()
    expect(q('[data-testid="share-board-off"]')?.textContent).toContain('Never descriptions')
    expect(toggle().getAttribute('aria-checked')).toBe('false')

    const pending = new Promise<Response>((r) => (resolve = r))
    vi.mocked(fetch).mockImplementationOnce(async (url, init) => {
      calls.push({ method: String(init?.method), url: String(url), body: null, headers: (init?.headers ?? {}) as Record<string, string> })
      return pending
    })
    toggle().click()
    await flushPromises()
    expect(toggle().getAttribute('aria-checked')).toBe('true')
    resolve(json({ data: live() }, 201))
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/projects/01JPROJECT0000000000000000/public-link' })
    expect(calls.at(-1)!.headers['Idempotency-Key']).toBeTruthy()
    expect(q('[data-testid="share-board-url"]')?.textContent).toContain('task.ventureco.app/b/Xk2pQ9…')
    expect(q('[data-testid="share-board-show_assignees"] button')?.getAttribute('aria-checked')).toBe('false')
    expect(q('[data-testid="share-board-show_due"] button')?.getAttribute('aria-checked')).toBe('true')
  })

  it('jumps back with an error toast when turning on is refused', async () => {
    answers.POST = () => json({ message: 'no', errors: {}, code: 'board_link_not_in_plan' }, 402)
    await open()
    toggle().click()
    await flushPromises()
    expect(toggle().getAttribute('aria-checked')).toBe('false')
    expect(toasts()).toContain('Public board links aren’t part of this plan. The existing link keeps working — you can still turn it off.')
  })

  it('lets the admin turn off a live link that cannot open now (archived) — it would work again later', async () => {
    answers.GET = () => json({ data: { available: false, reason: 'archived', link: { ...live().link!, dormant: true } } })
    answers.DELETE = () => json({ data: { available: false, reason: 'archived', link: null }, undo_token: 'tok-3', undo_expires_at: '2026-12-02T10:01:00Z' })
    await open()
    expect(q('[data-testid="share-board-unavailable"]')?.textContent).toContain('An archived project can’t have a public link.')
    expect(q('[data-testid="share-board-dormant"]')).not.toBeNull()
    expect(q('[data-testid="share-board-url"]')).toBeNull()
    expect(toggle().disabled).toBe(false)
    q<HTMLButtonElement>('[data-testid="share-board-off-button"]')!.click()
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'DELETE' })
    expect(toggle().disabled).toBe(true)
  })

  it('says why it is not available: a private project, or the workspace switched it off', async () => {
    answers.GET = () => json({ data: { available: false, reason: 'private', link: null } })
    const w = await open()
    expect(toggle().disabled).toBe(true)
    expect(q('[data-testid="share-board-unavailable"]')?.textContent).toContain('Private projects can’t have a public link.')
    w.unmount()
    answers.GET = () => json({ data: { available: false, reason: 'workspace_disabled', link: null } })
    await open()
    expect(q('[data-testid="share-board-unavailable"]')?.textContent).toContain('Ask an admin')
  })

  it('changes an option with If-Match, and jumps back on a failure', async () => {
    answers.GET = () => json({ data: live() })
    answers.PATCH = () => json({ data: live(2, { show_assignees: true, show_due: true, show_labels: true }) })
    await open()
    q<HTMLButtonElement>('[data-testid="share-board-show_assignees"] button')!.click()
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'PATCH', body: { show_assignees: true } })
    expect(calls.at(-1)!.headers['If-Match']).toBe('"1"')
    expect(q('[data-testid="share-board-show_assignees"] button')?.getAttribute('aria-checked')).toBe('true')

    answers.PATCH = () => json({ message: 'no', errors: {}, code: 'server_error' }, 500)
    q<HTMLButtonElement>('[data-testid="share-board-show_due"] button')!.click()
    await flushPromises()
    expect(calls.at(-1)!.headers['If-Match']).toBe('"2"')
    expect(q('[data-testid="share-board-show_due"] button')?.getAttribute('aria-checked')).toBe('true')
    expect(toasts()).toContain('Could not save. Your change was rolled back.')
  })

  it('regenerates and turns off without a confirmation, each with an Undo toast', async () => {
    answers.GET = () => json({ data: live() })
    answers.REGENERATE = () => json({ data: live(1), undo_token: 'tok-1', undo_expires_at: '2026-12-02T10:01:00Z' })
    answers.DELETE = () => json({ data: { available: true, reason: null, link: null }, undo_token: 'tok-2', undo_expires_at: '2026-12-02T10:01:00Z' })
    await open()
    q<HTMLButtonElement>('[data-testid="share-board-regenerate"]')!.click()
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/projects/01JPROJECT0000000000000000/public-link/regenerate' })
    expect(toasts()).toContain('Public link regenerated')
    expect(q('[role="alertdialog"]')).toBeNull()

    q<HTMLButtonElement>('[data-testid="share-board-off-button"]')!.click()
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'DELETE' })
    expect(toasts()).toContain('Public link turned off')
    expect(toggle().getAttribute('aria-checked')).toBe('false')
  })

  it('brings the link back when turning off fails', async () => {
    answers.GET = () => json({ data: live() })
    answers.DELETE = () => json({ message: 'no', errors: {}, code: 'server_error' }, 500)
    await open()
    toggle().click()
    await flushPromises()
    expect(toggle().getAttribute('aria-checked')).toBe('true')
    expect(q('[data-testid="share-board-url"]')).not.toBeNull()
  })
})
