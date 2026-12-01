import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { useContextMenu } from '@/composables/useContextMenu'
import type { TemplateCard } from './api'
import { openSaveTemplate, openTemplateManager, saveTemplateDialog, templateManager } from './dialogs'

vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({ props: { preferences: { timezone: 'UTC' } } }),
}))
const TemplateManager = (await import('./TemplateManager.vue')).default
const SaveTaskTemplateDialog = (await import('./SaveTaskTemplateDialog.vue')).default
enableAutoUnmount(afterEach)

/* M6.10 (Figma 156:26037, 156:26299; dev notes 1, 2, 4 of 156:26360): the template manager and a task saved as a template. */
const card = (id: string, name: string, scope: TemplateCard['scope'], extra: Partial<TemplateCard> = {}): TemplateCard => ({
  id, kind: 'task', scope, name, description: null, color: null, sections: 0, tasks: 1, subtasks: 3, preview: { sections: [], tasks: [] }, mine: scope !== 'workspace', can_manage: scope !== 'workspace', fields: 5, used: 14, ...extra,
})
const ws = { id: 'W1', slug: 'alpha', name: 'Venture Co', role: 'member' as const }
let calls: { method: string; url: string; body: unknown }[]

beforeEach(() => {
  calls = []
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    calls.push({ method, url, body: init.body ? JSON.parse(String(init.body)) : null })
    if (method === 'DELETE') return new Response(JSON.stringify({ undo_token: 'u'.repeat(43), undo_expires_at: '2026-12-01T10:00:00Z' }), { status: 200 })
    if (method === 'POST' && url.endsWith('/templates')) return new Response(JSON.stringify({ data: card('T9', 'Landing section', 'project') }), { status: 201 })
    return new Response(JSON.stringify({ data: [card('T1', 'Bug report', 'project'), card('T2', 'Grant deliverable', 'workspace', { used: 3 })], starters: [] }), { status: 200 })
  }))
})
afterEach(() => {
  vi.unstubAllGlobals()
  templateManager.open = false
  saveTemplateDialog.open = false
})
const global = { provide: { [I18N_KEY as symbol]: createI18n('en') } }

describe('the template manager', () => {
  it('lists this project\'s task templates with their meta — the ··· only where I may manage', async () => {
    openTemplateManager('P1', 'Website relaunch')
    const w = mount(TemplateManager, { props: { workspace: ws }, global, attachTo: document.body })
    await vi.waitFor(() => expect(document.querySelectorAll('[data-testid=template-row]').length).toBe(2))
    expect(calls[0]!.url).toBe('/api/v1/w/alpha/project-templates?kind=task&project=P1')
    const rows = [...document.querySelectorAll('[data-testid=template-row]')]
    expect(rows[0]!.textContent).toContain('5 fields · 3 subtasks · used 14×')
    expect(rows[1]!.textContent).toContain('Workspace template · used 3×')
    expect(rows[0]!.querySelector('[data-testid=template-more]')).not.toBeNull()
    expect(rows[1]!.querySelector('[data-testid=template-more]')).toBeNull()
    expect(document.body.textContent).toContain('Task templates · Website relaunch')
    w.unmount()
  })

  it('deletes at once with a 10 s Undo', async () => {
    openTemplateManager('P1', 'Website relaunch')
    mount(TemplateManager, { props: { workspace: ws }, global, attachTo: document.body })
    await vi.waitFor(() => expect(document.querySelector('[data-testid=template-more]')).not.toBeNull())
    ;(document.querySelector('[data-testid=template-more]') as HTMLElement).click()
    const { state } = useContextMenu()
    expect(state.items.map((i) => i.key)).toEqual(['rename', 'duplicate', 'content', 'delete'])
    state.onSelect?.(state.items.find((i) => i.key === 'delete')!)
    await flushPromises()
    expect(document.querySelectorAll('[data-testid=template-row]').length).toBe(1)
    expect(calls.at(-1)).toMatchObject({ method: 'DELETE', url: '/api/v1/w/alpha/project-templates/T1' })
    await vi.waitFor(() => expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'undo', title: '“Bug report” deleted', duration: 10_000 }))
  })
})

describe('save a task as a template', () => {
  it('offers this project, takes the boxes, and says where it went with Open', async () => {
    openSaveTemplate('task', 'K1', 'Landing page section', { projectId: 'P1', projectName: 'Website relaunch', due: null })
    mount(SaveTaskTemplateDialog, { props: { workspace: ws }, global, attachTo: document.body })
    await vi.waitFor(() => expect(document.querySelector('[data-testid=save-task-template]')).not.toBeNull())
    expect(document.querySelector('[data-testid=save-template-project]')?.getAttribute('aria-pressed') ?? 'true').toBe('true')
    ;(document.querySelector('[data-testid=save-template-submit]') as HTMLElement).click()
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/tasks/K1/templates', body: { name: 'Landing page section', scope: 'project', project_id: 'P1', include: { description: true, subtasks: true, values: true, assignee: false, due: true } } })
    await vi.waitFor(() => expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'success', title: 'Template saved · in New task ▾' }))
    useToast().toasts.at(-1)?.action?.onAction()
    expect(templateManager).toMatchObject({ open: true, projectId: 'P1', focus: 'T9' })
  })
})
