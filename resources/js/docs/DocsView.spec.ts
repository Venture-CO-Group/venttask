import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import DocsView from './DocsView.vue'
import DocTree from './DocTree.vue'
import type { DocNode, DocPage } from './api'

enableAutoUnmount(afterEach)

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

describe('DocTree — keyboard twin of dragging', () => {
  it('moves a subpage out, a top page under the one above, never three levels deep', async () => {
    const nodes = [node('A', 'Brief'), node('B', 'Copy'), node('C', 'Tone', 'B'), node('D', 'Glossary')]
    const w = mount(DocTree, { props: { nodes, active: null, canEdit: true }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })
    const vm = (w.vm as unknown as { $: { setupState: { menu: (n: DocNode) => { key: string }[]; onMenu: (n: DocNode, k: string) => void } } }).$.setupState
    expect(vm.menu(nodes[1]!).map((m) => m.key)).toEqual(['sub', 'up', 'down', 'delete']) // has a subpage: stays on top
    expect(vm.menu(nodes[3]!).map((m) => m.key)).toEqual(['sub', 'up', 'in', 'delete'])
    vm.onMenu(nodes[2]!, 'out')
    vm.onMenu(nodes[3]!, 'in')
    expect(w.emitted('move')).toEqual([['C', null, 2], ['D', 'B', 1]])
  })
})
