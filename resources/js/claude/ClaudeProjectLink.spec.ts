import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { useContextMenu } from '@/composables/useContextMenu'
import { isClaudeProjectUrl, isPlainLabel, refusedField, safeClaudeHref, type ClaudeLink } from './api'
import ClaudeProjectLink from './ClaudeProjectLink.vue'
import ClaudeLinkDialog from './ClaudeLinkDialog.vue'

/*
 * M7.14 — the Claude project chip (Figma 167:26650 + dev notes 1–4). Link only: the chip is a plain
 * new-tab link to claude.ai (noopener noreferrer), nothing is fetched from Claude. Editors get the menu
 * (Open, Copy ventTask link, Edit, Unlink with Undo); others the chip and a lock note. Saving is
 * optimistic and steps back with a Retry toast; a bad address never leaves the dialog.
 */
const URL_OK = 'https://claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10'
const link = (over: Partial<ClaudeLink> = {}): ClaudeLink => ({
  id: 'C1', subject_type: 'task', subject_id: 'T1', url: URL_OK, label: 'DE copy prompts', created_at: '2026-12-02T10:00:00Z', updated_at: '2026-12-02T10:00:00Z', ...over,
})

let calls: [string, string, unknown][]
let answers: Record<string, () => Response>

enableAutoUnmount(afterEach)
beforeEach(async () => {
  calls = []
  answers = {}
  await loadNamespace('claudelink')
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    calls.push([method, url, init.body ? JSON.parse(String(init.body)) : null])
    const key = `${method} ${url.replace(/^.*\/api\/v1\/w\/alpha/, '')}`
    return answers[key]?.() ?? new Response(JSON.stringify({ data: null, meta: { can_edit: true } }))
  }))
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

const i18n = { global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } }
const render = (variant: 'panel' | 'header' = 'panel', type: 'task' | 'project' = 'task') =>
  mount(ClaudeProjectLink, { props: { slug: 'alpha', subjectType: type, subjectId: type === 'task' ? 'T1' : 'P1', backlink: type === 'task' ? '/w/alpha?task=T1' : '/w/alpha/p/P1', variant }, ...i18n })
const answer = (key: string, body: unknown, status = 200) => (answers[key] = () => new Response(JSON.stringify(body), { status }))

describe('the address (dev note 2)', () => {
  it('accepts only https://claude.ai/project/<uuid>', () => {
    expect(isClaudeProjectUrl(URL_OK)).toBe(true)
    expect(isPlainLabel('Team \u{1F469}\u200D\u{1F4BB}')).toBe(true)
    for (const bad of ['a\u202Eb', 'a\u{E0041}', 'a\u200Bb', 'a\nb', 'é'.repeat(121)]) expect(isPlainLabel(bad)).toBe(false)
    expect(refusedField({ errors: { label: ['x'] } })).toBe('label')
    expect(refusedField({ errors: { url: ['x'] } })).toBe('url')
    for (const bad of [
      'http://claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10',
      'https://claude.ai.evil.example/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10',
      'https://u@claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10',
      'https://claudе.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10',
      `${URL_OK}/`, `${URL_OK}?x`, `${URL_OK}\n`, 'javascript:alert(1)', 'https://claude.ai/chat/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10',
    ]) {
      expect(isClaudeProjectUrl(bad)).toBe(false)
      expect(safeClaudeHref(bad)).toBeNull()
    }
  })
})

describe('the chip (dev notes 1, 4)', () => {
  it('opens claude.ai in a new tab for a read-only member, with the lock note and no menu', async () => {
    answer('GET /tasks/T1/claude-link', { data: link(), meta: { can_edit: false } })
    const w = render()
    await flushPromises()
    const a = w.get('a[data-testid="claude-link-chip"]')
    expect(a.attributes('href')).toBe(URL_OK)
    expect(a.attributes('target')).toBe('_blank')
    expect(a.attributes('rel')).toBe('noopener noreferrer')
    expect(a.text()).toBe('Claude project · DE copy prompts')
    expect(a.get('bdi').text()).toBe('DE copy prompts') // the members' text, isolated
    expect(a.attributes('aria-label')).toBeUndefined() // the visible text is the name (WCAG 2.5.3)
    expect(w.get('[data-testid="claude-link-readonly"]').text()).toContain('Only editors can link or unlink')
    expect(w.find('button[data-testid="claude-link-chip"]').exists()).toBe(false)
    expect(w.find('img').exists()).toBe(false)
    // Only our own API was called: nothing to claude.ai.
    expect(calls.every(([, u]) => u.startsWith('/api/v1/'))).toBe(true)
  })

  it('never renders a link that is not a Claude project address', async () => {
    answer('GET /tasks/T1/claude-link', { data: link({ url: 'javascript:alert(1)' }), meta: { can_edit: false } })
    const w = render()
    await flushPromises()
    expect(w.find('a').exists()).toBe(false)
  })

  it('shows "Claude project" without a label, and nothing at all to a reader when unlinked', async () => {
    answer('GET /tasks/T1/claude-link', { data: link({ label: null }), meta: { can_edit: false } })
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="claude-link-chip"]').text()).toBe('Claude project')
    answer('GET /tasks/T1/claude-link', { data: null, meta: { can_edit: false } })
    const empty = render()
    await flushPromises()
    expect(empty.find('[data-testid="claude-link"]').exists()).toBe(false)
  })

  it('offers the ghost "Link Claude project" button to an editor in the panel, and nothing in the header', async () => {
    const panel = render()
    await flushPromises()
    expect(panel.get('[data-testid="claude-link-add"]').text()).toBe('Link Claude project')
    answer('GET /projects/P1/claude-link', { data: null, meta: { can_edit: true } })
    const header = render('header', 'project')
    await flushPromises()
    expect(header.find('[data-testid="claude-link"]').exists()).toBe(false)
    expect((header.vm as unknown as { canLink: boolean }).canLink).toBe(true)
  })
})

describe('the menu (dev note 3)', () => {
  it('lists Open, Copy ventTask link, Edit and Unlink; Open uses a new tab without the opener', async () => {
    answer('GET /tasks/T1/claude-link', { data: link(), meta: { can_edit: true } })
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const w = render()
    await flushPromises()
    await w.get('button[data-testid="claude-link-chip"]').trigger('click')
    const menu = useContextMenu()
    expect(menu.state.items.map((i) => i.key)).toEqual(['open', 'copy', 'edit', 'unlink'])
    menu.state.onSelect?.(menu.state.items[0])
    expect(open).toHaveBeenCalledWith(URL_OK, '_blank', 'noopener,noreferrer')
  })

  it('copies the ventTask link of the task (the back-link)', async () => {
    answer('GET /tasks/T1/claude-link', { data: link(), meta: { can_edit: true } })
    const writeText = vi.fn(async () => undefined)
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } })
    const w = render()
    await flushPromises()
    await w.get('button[data-testid="claude-link-chip"]').trigger('click')
    const menu = useContextMenu()
    menu.state.onSelect?.(menu.state.items[1])
    await flushPromises()
    expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/w/alpha?task=T1`)
    expect(useToast().toasts.some((t) => t.title === 'ventTask link copied')).toBe(true)
  })

  it('unlinks at once with an Undo toast, and steps back with a Retry toast when refused', async () => {
    answer('GET /tasks/T1/claude-link', { data: link(), meta: { can_edit: true } })
    answer('DELETE /tasks/T1/claude-link', { undo_token: 'u1', undo_expires_at: '' })
    const w = render()
    await flushPromises()
    await w.get('button[data-testid="claude-link-chip"]').trigger('click')
    const menu = useContextMenu()
    menu.state.onSelect?.(menu.state.items[3])
    await flushPromises()
    expect(w.find('[data-testid="claude-link-chip"]').exists()).toBe(false)
    expect(calls.some(([m, u]) => m === 'DELETE' && u.endsWith('/tasks/T1/claude-link'))).toBe(true)
    const toast = useToast().toasts.find((t) => t.title === 'Claude project unlinked')
    expect(toast?.description).toBe('“DE copy prompts” was removed from this task.')
    expect(toast?.action?.label).toBeTruthy()

    useToast().clear()
    answer('GET /tasks/T1/claude-link', { data: link(), meta: { can_edit: true } })
    answer('DELETE /tasks/T1/claude-link', { message: 'no', code: 'server_error' }, 500)
    const again = render()
    await flushPromises()
    await again.get('button[data-testid="claude-link-chip"]').trigger('click')
    menu.state.onSelect?.(menu.state.items[3])
    await flushPromises()
    expect(again.find('[data-testid="claude-link-chip"]').exists()).toBe(true)
    const error = useToast().toasts.find((t) => t.variant === 'error')
    expect(error?.title).toBe('Couldn’t save the link')
    expect(error?.action?.label).toBe('Retry')
  })
})

describe('linking (dev note 2)', () => {
  it('keeps "Link project" disabled with the inline message for a wrong address', async () => {
    const d = mount(ClaudeLinkDialog, { ...i18n, attachTo: document.body })
    await flushPromises()
    const input = document.querySelector<HTMLInputElement>('[data-testid="claude-link-url"] input, input[data-testid="claude-link-url"]')!
    input.value = 'https://example.com/project/123'
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    expect(document.body.textContent).toContain('Paste a link like https://claude.ai/project/…')
    expect(document.querySelector<HTMLButtonElement>('[data-testid="claude-link-save"]')?.disabled).toBe(true)
    input.value = URL_OK
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    expect(document.querySelector<HTMLButtonElement>('[data-testid="claude-link-save"]')?.disabled).toBe(false)
    d.unmount()
  })

  it('shows the chip at once on save, and steps back with a Retry toast when saving fails', async () => {
    answer('PUT /tasks/T1/claude-link', { message: 'no', code: 'server_error' }, 500)
    const w = render()
    await flushPromises()
    await w.get('[data-testid="claude-link-add"]').trigger('click')
    await flushPromises()
    const dialog = w.findComponent(ClaudeLinkDialog)
    dialog.vm.$emit('submit', { url: URL_OK, label: 'Launch research' })
    await w.vm.$nextTick()
    expect(w.find('[data-testid="claude-link-chip"]').text()).toBe('Claude project · Launch research')
    await flushPromises()
    expect(w.find('[data-testid="claude-link-chip"]').exists()).toBe(false)
    const error = useToast().toasts.find((t) => t.variant === 'error')
    expect(error?.description).toBe('Nothing changed. Try again.')

    answer('PUT /tasks/T1/claude-link', { data: link({ label: 'Launch research' }), meta: { can_edit: true } }, 201)
    error?.action?.onAction()
    await flushPromises()
    expect(w.get('[data-testid="claude-link-chip"]').text()).toBe('Claude project · Launch research')
    expect(calls.filter(([m]) => m === 'PUT').at(-1)?.[2]).toEqual({ url: URL_OK, label: 'Launch research' })
  })

  it('reopens the dialog with the inline message when the server refuses the address (422)', async () => {
    answer('PUT /tasks/T1/claude-link', { message: 'invalid', code: 'validation_failed', errors: { url: ['errors.claude_project_url'] } }, 422)
    const w = render()
    await flushPromises()
    await w.get('[data-testid="claude-link-add"]').trigger('click')
    await flushPromises()
    w.findComponent(ClaudeLinkDialog).vm.$emit('submit', { url: URL_OK, label: null })
    await flushPromises()
    const dialog = w.findComponent(ClaudeLinkDialog)
    expect(dialog.exists()).toBe(true)
    expect(dialog.props('serverError')).toBe('url')
    expect(w.find('[data-testid="claude-link-chip"]').exists()).toBe(false)
  })

  it('reopens the dialog on the label when the server refuses the label', async () => {
    answer('PUT /tasks/T1/claude-link', { message: 'invalid', code: 'validation_failed', errors: { label: ['errors.claude_project_label'] } }, 422)
    const w = render()
    await flushPromises()
    await w.get('[data-testid="claude-link-add"]').trigger('click')
    await flushPromises()
    w.findComponent(ClaudeLinkDialog).vm.$emit('submit', { url: URL_OK, label: 'Odd' })
    await flushPromises()
    const dialog = w.findComponent(ClaudeLinkDialog)
    expect(dialog.props('serverError')).toBe('label')
    expect(document.body.textContent).toContain('Use plain text for the label')
  })

  it('reloads the state without a Retry when the right is gone (403 / 404)', async () => {
    answer('GET /tasks/T1/claude-link', { data: link(), meta: { can_edit: true } })
    answer('DELETE /tasks/T1/claude-link', { message: 'no', code: 'forbidden' }, 403)
    const w = render()
    await flushPromises()
    await w.get('button[data-testid="claude-link-chip"]').trigger('click')
    answer('GET /tasks/T1/claude-link', { data: link(), meta: { can_edit: false } })
    useContextMenu().state.onSelect?.(useContextMenu().state.items[3])
    await flushPromises()
    const error = useToast().toasts.find((t) => t.variant === 'error')
    expect(error?.description).toBe('You can’t change this link any more. The page shows its current state.')
    expect(error?.action).toBeUndefined()
    expect(w.find('a[data-testid="claude-link-chip"]').exists()).toBe(true) // read-only now
  })

  it('shows an error with Retry when the link cannot be read', async () => {
    answer('GET /tasks/T1/claude-link', { message: 'down', code: 'server_error' }, 500)
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="claude-link-error"]').text()).toContain('Couldn’t load the Claude project link')
    answer('GET /tasks/T1/claude-link', { data: link(), meta: { can_edit: true } })
    await w.get('[data-testid="claude-link-reload"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="claude-link-error"]').exists()).toBe(false)
    expect(w.find('[data-testid="claude-link-chip"]').exists()).toBe(true)
  })
})
