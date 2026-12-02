import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { useContextMenu } from '@/composables/useContextMenu'
import TemplatePicker from './TemplatePicker.vue'
import SaveTemplateDialog from './SaveTemplateDialog.vue'
import DocsView from './DocsView.vue'
import { docsApi, type DocTemplate } from './api'

/* M7.2 (b) — doc templates (Figma 167:26654 dev notes 1–2; 157:26454). */
enableAutoUnmount(afterEach)
beforeAll(() => loadNamespace('msgdocs'))

const body = (text: string) => ({ type: 'doc' as const, content: [{ type: 'heading' as const, attrs: { level: 2 }, content: [{ type: 'text' as const, text }] }] })
const starters: DocTemplate[] = [
  { id: 'starter:meeting_notes', kind: 'doc', scope: 'starter', name: 'Meeting notes', title: 'Meeting notes', body: body('Attendees'), can_manage: false },
  { id: 'starter:retro', kind: 'doc', scope: 'starter', name: 'Retro', title: 'Retro', body: body('What went well'), can_manage: false },
]
const saved: DocTemplate[] = [
  { id: '01JTPL0000000000000000000A', kind: 'doc', scope: 'workspace', name: 'Client kickoff', project_id: null, can_manage: true },
  { id: '01JTPL0000000000000000000B', kind: 'doc', scope: 'project', name: 'Launch checklist', project_id: 'P1', can_manage: false },
]
let calls: { method: string; url: string; body: unknown }[]
let list: DocTemplate[]
let answer: (method: string, url: string) => Response | null

beforeEach(() => {
  calls = []
  list = saved
  answer = () => null
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
    const custom = answer(method, url)
    if (custom) return custom
    if (url.includes('/project-templates?kind=doc')) return new Response(JSON.stringify({ data: list, starters }), { status: 200 })
    if (url.endsWith('/content')) return new Response(JSON.stringify({ data: { title: 'Client kickoff', body: body('Goals') } }), { status: 200 })
    if (method === 'DELETE') return new Response(JSON.stringify({ undo_token: 'u1', undo_expires_at: '' }), { status: 200 })
    if (method === 'PATCH') return new Response(JSON.stringify({ data: saved[0] }), { status: 200 })
    return new Response(JSON.stringify({ data: {} }), { status: 201 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const i18n = { provide: { [I18N_KEY as symbol]: createI18n('en') } }
const picker = () => mount(TemplatePicker, { attachTo: document.body, props: { api: docsApi('alpha'), projectId: 'P1' }, global: i18n })

describe('Template picker (dev note 1)', () => {
  it('groups built-in, workspace and this project\'s templates and previews the first', async () => {
    const w = picker()
    await flushPromises()
    expect(w.findAll('.tp__group').map((g) => g.text())).toEqual(['Built-in', 'Workspace', 'This project'])
    expect(w.findAll('[data-testid="doc-template-item"]').map((i) => i.text())).toEqual(['Meeting notes', 'Retro', 'Client kickoff', 'Launch checklist'])
    expect(w.get('[data-testid="doc-template-preview"]').text()).toContain('Attendees')
    // Only a template I manage has a ··· menu.
    expect(w.findAll('[data-testid="doc-template-more"]')).toHaveLength(1)
  })

  it('loads a saved template\'s body for the preview, filters by search, and uses the picked one', async () => {
    const w = picker()
    await flushPromises()
    await w.findAll('[data-testid="doc-template-item"]')[2]!.trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.url.endsWith('/project-templates/01JTPL0000000000000000000A/content'))).toBe(true)
    expect(w.get('[data-testid="doc-template-preview"]').text()).toContain('Goals')

    await w.get('[data-testid="doc-template-search"] input, input[data-testid="doc-template-search"]').setValue('retr')
    expect(w.findAll('[data-testid="doc-template-item"]').map((i) => i.text())).toEqual(['Retro'])
    await w.findAll('[data-testid="doc-template-item"]')[0]!.trigger('click')
    await w.get('[data-testid="doc-template-use"]').trigger('click')
    expect(w.emitted('use')?.[0]).toEqual(['starter:retro', 'Retro'])
  })

  it('says how to save one when there is none saved', async () => {
    list = []
    const w = picker()
    await flushPromises()
    expect(w.get('[data-testid="doc-template-empty"]').text()).toContain('No saved templates yet')
    expect(w.findAll('.tp__group').map((g) => g.text())).toEqual(['Built-in'])
  })

  it('deletes a template at once, with Undo in the toast; a failure puts it back', async () => {
    const w = picker()
    await flushPromises()
    await w.get('[data-testid="doc-template-more"]').trigger('click')
    const menu = useContextMenu()
    const item = menu.state.items.find((i) => i.key === 'delete')
    menu.state.onSelect?.(item!)
    await flushPromises()
    expect(w.findAll('[data-testid="doc-template-item"]').map((i) => i.text())).not.toContain('Client kickoff')
    expect(calls.some((c) => c.method === 'DELETE' && c.url.endsWith('/project-templates/01JTPL0000000000000000000A'))).toBe(true)
    expect(useToast().toasts.at(-1)?.title).toBe('Template deleted')

    answer = (method) => (method === 'DELETE' ? new Response('{}', { status: 500 }) : null)
    const w2 = picker()
    await flushPromises()
    await w2.get('[data-testid="doc-template-more"]').trigger('click')
    menu.state.onSelect?.(menu.state.items.find((i) => i.key === 'delete')!)
    await flushPromises()
    expect(w2.findAll('[data-testid="doc-template-item"]').map((i) => i.text())).toContain('Client kickoff')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })
})

describe('Save as template (dev note 2)', () => {
  const dialog = (over: Partial<{ canProject: boolean; canWorkspace: boolean; projectPrivate: boolean; title: string }> = {}) =>
    mount(SaveTemplateDialog, { props: { api: docsApi('alpha'), docId: 'D1', title: 'Client kickoff', canProject: true, canWorkspace: true, projectPrivate: false, ...over }, global: i18n })

  it('saves for this project by default, or for the whole workspace', async () => {
    const w = dialog()
    await w.get('[data-testid="doc-save-template-workspace"]').trigger('click')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/docs/D1/templates', body: { name: 'Client kickoff', scope: 'workspace' } })
    expect(w.emitted('saved')).toHaveLength(1)
  })

  it('refuses an empty name (1–60) and locks "Whole workspace" for a non-admin', async () => {
    const w = dialog({ canWorkspace: false, title: '' })
    expect(w.get('[data-testid="doc-save-template-workspace"]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-testid="doc-save-template-locked"]').text()).toBe('Only workspace owners and admins can save workspace templates.')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(w.text()).toContain('Give the template a name (1–60 characters).')
    expect(calls).toHaveLength(0)
  })
})

describe('Docs — From template (Figma 157:26454)', () => {
  it('on the empty project opens the picker and makes a new page from the chosen template', async () => {
    answer = (method, url) => {
      if (url.endsWith('/projects/P1/docs') && method === 'GET') return new Response(JSON.stringify({ data: calls.some((c) => c.method === 'POST') ? [{ id: 'D9', parent_id: null, title: 'Retro', position: 0, updated_at: '2026-12-02T10:00:00Z' }] : [], meta: { can_edit: true } }), { status: 200 })
      if (url.endsWith('/projects/P1/docs') && method === 'POST') return new Response(JSON.stringify({ data: { id: 'D9', parent_id: null, title: 'Retro', position: 0, updated_at: '2026-12-02T10:00:00Z', project_id: 'P1', body: body('What went well'), version: 1, updated_by: { sub: 'a', name: 'Anna' }, can_edit: true } }), { status: 201 })
      return null
    }
    const w = mount(DocsView, { attachTo: document.body, props: { slug: 'alpha', projectId: 'P1', people: [], locale: 'en', projectAdmin: true }, global: i18n })
    await flushPromises()
    await w.get('[data-testid="docs-from-template"]').trigger('click')
    await flushPromises()
    const pickerView = w.findComponent(TemplatePicker)
    pickerView.vm.$emit('use', 'starter:retro', 'Retro')
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST')?.body).toEqual({ title: 'Retro', parent_id: null, template: 'starter:retro' })
    expect(w.get('[data-testid="doc-title"]').element).toHaveProperty('value', 'Retro')
    // The opened page is recorded for ⌘K Recent and Jump back in (M7.2 a).
    expect(calls.some((c) => c.method === 'PUT' && c.url === '/api/v1/w/alpha/recent/docs/D9')).toBe(true)
  })
})
