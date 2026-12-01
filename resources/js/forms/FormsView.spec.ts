import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { useContextMenu } from '@/composables/useContextMenu'
import FormsView from './FormsView.vue'
import type { ProjectForm } from './api'

enableAutoUnmount(afterEach)

const form = (over: Partial<ProjectForm> = {}): ProjectForm => ({
  id: '01JFORM0000000000000000AAA', project_id: '01JPROJ00000000000000000AA', name: 'Request intake', intro: '',
  questions: [
    { key: 'name', label: 'Your name', help: '', required: true, target: 'name', field_id: null },
    { key: 'email', label: 'Your e-mail', help: '', required: true, target: 'email', field_id: null },
    { key: 'title', label: 'What do you need?', help: '', required: true, target: 'title', field_id: null },
    { key: 'type', label: 'Request type', help: '', required: true, target: 'field', field_id: '01JFIELD000000000000000AAA' },
  ],
  section_id: null, assignee_sub: null, allow_files: true, notify_followers: true, send_receipt: false, enabled: true,
  url: 'https://task.ventureco.app/f/7Qm2abcdefghijklmnopqrstuvwxyzABCDEFGHkP9', responses: 3, version: 2, receipts_available: false, ...over,
})
let calls: { method: string; url: string; headers: Record<string, string>; body: unknown }[]
let patchAnswer: () => Response
let listStatus: number

beforeEach(async () => {
  await loadNamespace('formeditor')
  calls = []
  listStatus = 200
  useToast().clear()
  patchAnswer = () => new Response(JSON.stringify({ data: form({ enabled: false, version: 3 }) }), { status: 200 })
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, headers: Object.fromEntries(new Headers(init?.headers).entries()), body: init?.body ? JSON.parse(String(init.body)) : null })
    if (method === 'PATCH') return patchAnswer()
    if (method === 'POST' && url.endsWith('/duplicate')) return new Response(JSON.stringify({ data: form({ id: '01JFORM0000000000000000BBB', name: 'Copy of Request intake', responses: 0, version: 1 }) }), { status: 201 })
    if (method === 'DELETE') return new Response(JSON.stringify({ undo_token: 'u1' }), { status: 200 })
    if (listStatus !== 200) return new Response(JSON.stringify({ message: 'x', errors: {}, code: 'forbidden' }), { status: listStatus })
    return new Response(JSON.stringify({
      data: [form()],
      meta: { sections: [{ id: '01JSEC00000000000000000AAA', name: 'Requests' }], fields: [{ id: '01JFIELD000000000000000AAA', name: 'Type', type: 'select', options: [] }], limits: { max_files: 5, file_max_mb: 20, per_ip_hour: 10 } },
    }), { status: 200 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const render = () =>
  mount(FormsView, {
    attachTo: document.body,
    props: { slug: 'alpha', projectId: '01JPROJ00000000000000000AA', members: [{ sub: 'ak', name: 'Anna Kovács' }] },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })

describe('FormsView — E3 (Figma 145:23561)', () => {
  it('lists the questions with what each maps to, the files row and the guard line', async () => {
    const w = render()
    await flushPromises()
    const builder = w.get('[data-testid="form-builder"]').text()
    expect(builder).toContain('→ Task title')
    expect(builder).toContain('→ Custom field “Type”')
    expect(builder).toContain('→ Attachments (scanned, max 5 × 20 MB)')
    expect(w.get('[data-testid="form-settings"]').text()).toContain('Rate limit 10 / hour / IP · honeypot · no third-party captcha')
    expect(w.get('[data-testid="form-url"]').text()).toContain('task.ventureco.app/f/7Qm2…kP9')
  })

  it('saves a switch with If-Match at once, and rolls back with a toast when refused', async () => {
    const w = render()
    await flushPromises()
    patchAnswer = () => new Response(JSON.stringify({ message: 'x', errors: {}, code: 'server_error' }), { status: 500 })
    const setup = (w.vm as unknown as { $: { setupState: { save: (c: object) => Promise<void>; form: ProjectForm } } }).$.setupState
    const pending = setup.save({ enabled: false })
    expect(setup.form.enabled).toBe(false)
    await pending
    await flushPromises()
    expect(calls.find((c) => c.method === 'PATCH')?.headers['if-match']).toBe('"2"')
    expect(setup.form.enabled).toBe(true)
    expect(useToast().toasts.some((x) => x.title === 'The form could not be saved')).toBe(true)
  })

  it('takes the other version on 409 and says so', async () => {
    const w = render()
    await flushPromises()
    patchAnswer = () => new Response(JSON.stringify({ message: 'x', errors: {}, code: 'version_conflict', current: form({ name: 'Theirs', version: 5 }) }), { status: 409 })
    const setup = (w.vm as unknown as { $: { setupState: { save: (c: object) => Promise<void>; form: ProjectForm } } }).$.setupState
    await setup.save({ name: 'Mine' })
    await flushPromises()
    expect(setup.form.name).toBe('Theirs')
    expect(useToast().toasts.some((x) => x.title === 'Someone else changed this form; you see their version now.')).toBe(true)
  })

  it('tells a non-admin that only project admins manage forms', async () => {
    listStatus = 403
    const w = render()
    await flushPromises()
    expect(w.text()).toContain('Only project admins can manage forms.')
  })

  it('switches forms from the header: each with its response count, a paused one marked, then "New form" (Figma 159:26237)', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="forms-switcher"]').trigger('click')
    const menu = useContextMenu().state
    expect(menu.items.map((i) => [i.label, i.meta ?? null])).toEqual([['Request intake', '3'], ['New form', null]])
    const setup = (w.vm as unknown as { $: { setupState: { forms: ProjectForm[] } } }).$.setupState
    setup.forms = [form(), form({ id: '01JFORM0000000000000000CCC', name: 'Event signup', enabled: false, responses: 0 })]
    await w.get('[data-testid="forms-switcher"]').trigger('click')
    expect(useContextMenu().state.items.map((i) => i.label)).toContain('Event signup (paused)')
  })

  it('the form ··· menu: Rename, Duplicate (a new form, selected), Pause responses, Copy public link, Delete form', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="form-menu"]').trigger('click')
    const menu = useContextMenu().state
    expect(menu.items.map((i) => i.label)).toEqual(['Rename', 'Duplicate', 'Pause responses', 'Copy public link', 'Delete form'])
    menu.onSelect?.(menu.items.find((i) => i.key === 'duplicate')!)
    await flushPromises()
    const dup = calls.find((c) => c.url.endsWith('/duplicate'))
    expect(dup?.body).toEqual({ name: 'Copy of Request intake' })
    expect(dup?.headers['idempotency-key']).toBeTruthy()
    expect(w.get('[data-testid="forms-switcher"]').text()).toContain('Copy of Request intake')

    await w.get('[data-testid="form-menu"]').trigger('click')
    useContextMenu().state.onSelect?.(useContextMenu().state.items.find((i) => i.key === 'pause')!)
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH').at(-1)?.body).toEqual({ enabled: false })
  })

  it('asks before deleting: the link dies at once, the tasks stay with their source as plain text (Figma 159:26354)', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="form-menu"]').trigger('click')
    useContextMenu().state.onSelect?.(useContextMenu().state.items.find((i) => i.key === 'delete')!)
    await flushPromises()
    expect(document.querySelector('[data-testid="form-delete-confirm"]')?.textContent).toContain('3 tasks created from it stay')
    expect(calls.some((c) => c.method === 'DELETE')).toBe(false)
    ;(document.querySelector('[data-testid="form-delete-yes"]') as HTMLElement).click()
    await flushPromises()
    expect(calls.some((c) => c.method === 'DELETE' && c.url.endsWith('/forms/01JFORM0000000000000000AAA'))).toBe(true)
    expect(w.text()).toContain('No forms yet')
  })

  it('edits a question in place: a single choice with its own options, Add option, Required, delete (Figma 159:26299)', async () => {
    const w = render()
    await flushPromises()
    const setup = (w.vm as unknown as { $: { setupState: { editing: string | null; setKind: (q: unknown, k: string) => void; addOption: (q: unknown) => void; form: ProjectForm } } }).$.setupState
    patchAnswer = () => new Response(JSON.stringify({ data: form({ version: 3, questions: (calls.filter((c) => c.method === 'PATCH').at(-1)?.body as { questions: ProjectForm['questions'] }).questions }) }), { status: 200 })
    setup.form.questions.push({ key: 'page', label: 'Which page?', help: '', required: false, target: 'text', field_id: null, kind: 'short', options: [] })
    setup.editing = 'page'
    await flushPromises()
    const editor = w.get('[data-testid="form-question-editor"]')
    expect(editor.find('[data-testid="form-question-maps"]').exists()).toBe(true)
    setup.setKind(setup.form.questions.find((q) => q.key === 'page'), 'single')
    await flushPromises()
    setup.addOption(setup.form.questions.find((q) => q.key === 'page'))
    await flushPromises()
    const last = calls.filter((c) => c.method === 'PATCH').at(-1)?.body as { questions: { key: string; kind: string; options: { name: string }[] }[] }
    const page = last.questions.find((q) => q.key === 'page')!
    expect(page.kind).toBe('single')
    expect(page.options.map((o) => o.name)).toEqual(['Option 1', 'Option 2'])
    expect(w.findAll('[data-testid="form-question-editor"] .fm__option')).toHaveLength(2)
    // the mapped field question shows its field's type, fixed
    setup.editing = 'type'
    await flushPromises()
    expect(w.get('[data-testid="form-question-type"]').text()).toBe('Single choice')
    expect(w.find('[data-testid="form-question-remove"]').exists()).toBe(true)
    setup.editing = 'title'
    await flushPromises()
    expect(w.find('[data-testid="form-question-remove"]').exists()).toBe(false)
  })
})
