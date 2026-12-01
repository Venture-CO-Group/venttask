import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import DocsView from './DocsView.vue'
import DocTrash from './DocTrash.vue'
import { docsApi, type DocNode, type TrashedDoc } from './api'

/** M6.13 (H57 7): the project's doc trash — listed, restored at once, back with a toast when refused. */
enableAutoUnmount(afterEach)
beforeAll(() => loadNamespace('msgdocs'))

const PROJECT = '01JPROJ00000000000000000AA'
const trashed = (id: string, title: string, subpages = 0): TrashedDoc => ({
  id, parent_id: null, title, subpages, deleted_at: '2026-11-30T10:00:00+00:00', deleted_by: { sub: 'ak', name: 'Anna' },
  expires_at: new Date(Date.now() + 29 * 86_400_000).toISOString(),
})
const node = (id: string, title: string): DocNode => ({ id, parent_id: null, title, position: 0, updated_at: '2026-11-30T10:00:00+00:00', version: 1 })
let calls: { method: string; url: string }[]
let restoreStatus: number
let tree: DocNode[]

beforeEach(() => {
  calls = []
  restoreStatus = 200
  tree = [node('01JDOC000000000000000000AC', 'Launch')]
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url })
    if (url.endsWith('/docs/trash')) {
      return new Response(JSON.stringify({ data: [trashed('01JDOC000000000000000000AA', 'Content plan', 1), trashed('01JDOC000000000000000000AB', 'Brief')], meta: { retention_days: 30, can_restore: true } }), { status: 200 })
    }
    if (url.endsWith('/restore')) {
      if (restoreStatus !== 200) return new Response(JSON.stringify({ message: 'x', errors: {}, code: 'not_found' }), { status: restoreStatus })
      tree = [...tree, node('01JDOC000000000000000000AA', 'Content plan')]
      return new Response(JSON.stringify({ data: { ...node('01JDOC000000000000000000AA', 'Content plan'), project_id: PROJECT, body: null, version: 3, updated_by: { sub: 'ak', name: 'Anna' }, can_edit: true } }), { status: 200 })
    }
    if (url.endsWith('/docs')) return new Response(JSON.stringify({ data: tree, meta: { can_edit: true } }), { status: 200 })
    return new Response(JSON.stringify({ data: { ...node('01JDOC000000000000000000AC', 'Launch'), project_id: PROJECT, body: null, version: 1, updated_by: { sub: 'ak', name: 'Anna' }, can_edit: true } }), { status: 200 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const i18n = () => ({ provide: { [I18N_KEY as symbol]: createI18n('en') } })
const renderTrash = () => mount(DocTrash, { attachTo: document.body, props: { api: docsApi('alpha'), projectId: PROJECT, locale: 'en' }, global: i18n() })

describe('DocTrash — H57 (7)', () => {
  it('lists the deleted pages with their subpages, who deleted them and when they go', async () => {
    const w = renderTrash()
    await flushPromises()
    const rows = w.findAll('[data-testid="doc-trash-row"]')
    expect(rows.map((r) => r.find('.trash__name').text())).toEqual(['Content plan', 'Brief'])
    expect(rows[0]!.text()).toContain('with 1 subpage')
    expect(rows[0]!.text()).toContain('Anna')
    expect(rows[0]!.text()).toContain('in 29 days')
    expect(w.text()).toContain('Deleted pages stay here for 30 days')
  })

  it('restores at once and tells the view; refused, the row comes back with an error toast', async () => {
    const w = renderTrash()
    await flushPromises()
    restoreStatus = 404
    await w.findAll('[data-testid="doc-trash-restore"]')[1]!.trigger('click')
    expect(w.findAll('[data-testid="doc-trash-row"]')).toHaveLength(1)
    await flushPromises()
    expect(w.findAll('[data-testid="doc-trash-row"]')).toHaveLength(2)
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'Could not restore “Brief”.' })

    restoreStatus = 200
    await w.findAll('[data-testid="doc-trash-restore"]')[0]!.trigger('click')
    await flushPromises()
    expect(calls.filter((c) => c.method === 'POST').at(-1)?.url).toBe('/api/v1/w/alpha/docs/01JDOC000000000000000000AA/restore')
    expect(w.findAll('[data-testid="doc-trash-row"]')).toHaveLength(1)
    expect(w.emitted('restored')?.[0]?.[0]).toMatchObject({ id: '01JDOC000000000000000000AA' })
  })
})

describe('DocsView — the trash in place of the page', () => {
  it('opens from the tree, and a restored page opens in the tree again', async () => {
    const w = mount(DocsView, { attachTo: document.body, props: { slug: 'alpha', projectId: PROJECT, people: [], locale: 'en', timeZone: 'UTC' }, global: i18n() })
    await flushPromises()
    await w.get('[data-testid="doc-trash-open"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="doc-trash"]').exists()).toBe(true)
    await w.findAll('[data-testid="doc-trash-restore"]')[0]!.trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="doc-trash"]').exists()).toBe(false)
    expect(w.findAll('[data-testid="doc-node"]').map((n) => n.text())).toEqual(['Launch', 'Content plan'])
    expect(new URLSearchParams(window.location.search).get('doc')).toBe('01JDOC000000000000000000AA')
  })
})
