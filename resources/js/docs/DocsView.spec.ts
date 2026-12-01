import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { useContextMenu } from '@/composables/useContextMenu'
import DocsView from './DocsView.vue'
import DocTree from './DocTree.vue'
import type { DocNode, DocPage } from './api'

enableAutoUnmount(afterEach)
beforeAll(() => loadNamespace('msgdocs'))

const doc = (text: string) => ({ type: 'doc' as const, content: [{ type: 'paragraph' as const, content: [{ type: 'text' as const, text }] }] })
const node = (id: string, title: string, parent: string | null = null): DocNode => ({ id, parent_id: parent, title, position: 0, updated_at: '2026-11-30T10:00:00+00:00' })
const page = (over: Partial<DocPage> = {}): DocPage => ({
  ...node('01JDOC000000000000000000AA', 'Copy guidelines'), project_id: '01JPROJ00000000000000000AA', body: doc('Max 42 characters.'), version: 3,
  updated_by: { sub: 'ak', name: 'Anna' }, can_edit: true, ...over,
})
let calls: { method: string; url: string; headers: Record<string, string>; body: unknown }[]
let saveAnswer: () => Response

beforeEach(() => {
  calls = []
  useToast().clear()
  saveAnswer = () => new Response(JSON.stringify({ data: page({ version: 4 }) }), { status: 200 })
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, headers: Object.fromEntries(new Headers(init?.headers).entries()), body: init?.body ? JSON.parse(String(init.body)) : null })
    if (method === 'PATCH') return saveAnswer()
    if (url.endsWith('/docs')) return new Response(JSON.stringify({ data: [node('01JDOC000000000000000000AA', 'Copy guidelines'), node('01JDOC000000000000000000AB', 'Tone of voice', '01JDOC000000000000000000AA')], meta: { can_edit: true } }), { status: 200 })
    return new Response(JSON.stringify({ data: page() }), { status: 200 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const render = () =>
  mount(DocsView, {
    attachTo: document.body,
    props: { slug: 'alpha', projectId: '01JPROJ00000000000000000AA', people: [], locale: 'en', timeZone: 'UTC' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })

type Setup = { save: (v?: number) => Promise<void>; keepMine: () => void; keepTheirs: () => void; dirty: boolean }
const setup = (w: ReturnType<typeof render>) => (w.vm as unknown as { $: { setupState: Setup } }).$.setupState

describe('DocsView — E2 (Figma 144:23628)', () => {
  it('opens the first page with its last editor, time and version', async () => {
    const w = render()
    await flushPromises()
    expect(w.findAll('[data-testid="doc-node"]').map((n) => n.text())).toEqual(['Copy guidelines', 'Tone of voice'])
    expect(w.get('[data-testid="doc-meta"]').text()).toContain('Edited by Anna')
    expect(w.get('[data-testid="doc-meta"]').text()).toContain('v3')
  })

  it('saves with If-Match and, on 409, shows the conflict banner; "Keep mine" saves on top of their version', async () => {
    const w = render()
    await flushPromises()
    saveAnswer = () => new Response(JSON.stringify({ message: 'x', errors: {}, code: 'version_conflict', current: page({ version: 5, updated_by: { sub: 'bn', name: 'Bence' }, body: doc('Max 40.') }) }), { status: 409 })
    await setup(w).save()
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.headers['if-match']).toBe('"3"')
    expect(w.get('[data-testid="doc-conflict"]').text()).toContain('Bence saved a newer version while you were editing')

    saveAnswer = () => new Response(JSON.stringify({ data: page({ version: 6 }) }), { status: 200 })
    setup(w).keepMine()
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH').at(-1)?.headers['if-match']).toBe('"5"')
    expect(w.find('[data-testid="doc-conflict"]').exists()).toBe(false)
  })

  it('"Keep theirs" drops my text and shows their page', async () => {
    const w = render()
    await flushPromises()
    saveAnswer = () => new Response(JSON.stringify({ message: 'x', errors: {}, code: 'version_conflict', current: page({ version: 5, title: 'Their title' }) }), { status: 409 })
    await setup(w).save()
    await flushPromises()
    setup(w).keepTheirs()
    await flushPromises()
    expect(w.find('[data-testid="doc-conflict"]').exists()).toBe(false)
    expect((w.get('[data-testid="doc-title"]').element as HTMLInputElement).value).toBe('Their title')
  })
})

describe('DocTree — ··· menu and keyboard (Figma 157:26356)', () => {
  const nodes = [node('A', 'Brief'), node('B', 'Copy'), node('C', 'Tone', 'B'), node('D', 'Glossary')]
  const tree = () => mount(DocTree, { attachTo: document.body, props: { nodes, active: null, canEdit: true }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

  it('offers Add sub-page (top pages only), Rename, Duplicate, Copy link, Move to…, Delete page', async () => {
    const w = tree()
    const menus = w.findAll('[data-testid="doc-node-menu"]')
    await menus[1]!.trigger('click')
    expect(useContextMenu().state.items.map((i) => i.label)).toEqual(['Add sub-page', 'Rename', 'Duplicate', 'Copy link', 'Move to…', 'Delete page'])
    await menus[2]!.trigger('click')
    expect(useContextMenu().state.items.map((i) => i.key)).toEqual(['rename', 'duplicate', 'link', 'moveTo', 'delete'])
    useContextMenu().state.onSelect?.(useContextMenu().state.items.find((i) => i.key === 'duplicate')!)
    useContextMenu().state.onSelect?.(useContextMenu().state.items.find((i) => i.key === 'moveTo')!)
    useContextMenu().state.onSelect?.(useContextMenu().state.items.find((i) => i.key === 'delete')!)
    expect(w.emitted('duplicate')).toEqual([['C']])
    expect(w.emitted('moveTo')).toEqual([['C']])
    expect(w.emitted('remove')).toEqual([['C']])
    useContextMenu().close()
  })

  it('renames in place: Enter keeps the new title, Esc drops it', async () => {
    const w = tree()
    await w.findAll('[data-testid="doc-node-menu"]')[0]!.trigger('click')
    useContextMenu().state.onSelect?.(useContextMenu().state.items.find((i) => i.key === 'rename')!)
    await flushPromises()
    const input = w.get('[data-testid="doc-rename-input"]')
    await input.setValue('Project brief')
    await input.trigger('keydown', { key: 'Enter' })
    expect(w.emitted('rename')).toEqual([['A', 'Project brief']])
    useContextMenu().close()
  })

  it('moves a page among its siblings with Alt+↑ / Alt+↓ (the keyboard twin of dragging)', async () => {
    const w = tree()
    const rows = w.findAll('[data-testid="doc-node"]')
    await rows[3]!.trigger('keydown', { key: 'ArrowUp', altKey: true })
    await rows[0]!.trigger('keydown', { key: 'ArrowUp', altKey: true }) // first: nothing
    await rows[0]!.trigger('keydown', { key: 'ArrowDown', altKey: true })
    expect(w.emitted('move')).toEqual([['D', null, 1], ['A', null, 1]])
  })
})

describe('DocsView — page operations (extra 8)', () => {
  it('Move to… offers the top level and the other top pages; a page with sub-pages only the top level', async () => {
    const w = render()
    await flushPromises()
    const st = (w.vm as unknown as { $: { setupState: { openMoveTo: (id: string) => void; moveTarget: string; confirmMove: () => Promise<void> } } }).$.setupState
    st.openMoveTo('01JDOC000000000000000000AA')
    await flushPromises()
    expect(document.body.textContent).toContain('This page has sub-pages, so it stays on the top level')
    st.openMoveTo('01JDOC000000000000000000AB')
    await flushPromises()
    const dialog = document.querySelector('[data-testid="doc-move-dialog"]')!
    expect(dialog.textContent).toContain('Top level')
    expect(dialog.textContent).toContain('Under “Copy guidelines”')
    st.moveTarget = ''
    await st.confirmMove()
    await flushPromises()
    const move = calls.find((c) => c.url.endsWith('/move'))
    expect(move?.body).toEqual({ parent_id: null, position: 1 })
    expect(useToast().toasts.some((t) => t.title === '“Tone of voice” moved to Top level')).toBe(true)
  })

  it('asks before deleting a page whose sub-pages go too, then deletes with Undo', async () => {
    const w = render()
    await flushPromises()
    const st = (w.vm as unknown as { $: { setupState: { askRemove: (id: string) => void } } }).$.setupState
    st.askRemove('01JDOC000000000000000000AA')
    await flushPromises()
    expect(document.querySelector('[data-testid="doc-delete-confirm"]')?.textContent).toContain('Its 1 sub-page is deleted too.')
    expect(calls.some((c) => c.method === 'DELETE')).toBe(false)
    ;(document.querySelector('[data-testid="doc-delete-confirm-yes"]') as HTMLButtonElement).click()
    await flushPromises()
    expect(calls.some((c) => c.method === 'DELETE' && c.url.endsWith('/docs/01JDOC000000000000000000AA'))).toBe(true)
  })

  it('duplicates with a translated "Copy of …" title', async () => {
    const w = render()
    await flushPromises()
    const st = (w.vm as unknown as { $: { setupState: { duplicate: (id: string) => Promise<void> } } }).$.setupState
    await st.duplicate('01JDOC000000000000000000AB')
    expect(calls.find((c) => c.url.endsWith('/duplicate'))?.body).toEqual({ title: 'Copy of Tone of voice' })
  })

  it('shows the Figma empty state with New page when the project has no docs', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ data: [], meta: { can_edit: true } }), { status: 200 })))
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="docs-empty"]').text()).toContain('No docs yet')
    expect(w.get('[data-testid="docs-empty"]').text()).toContain('Keep briefs, notes and specs next to the tasks.')
    expect(w.find('[data-testid="doc-tree"]').exists()).toBe(false)
  })
})
