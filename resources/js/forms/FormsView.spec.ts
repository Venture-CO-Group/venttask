import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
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
})
