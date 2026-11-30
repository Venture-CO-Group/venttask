import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { filterTemplates, type TemplateCard } from './api'
import { newProjectDialog, openSaveTemplate, saveTemplateDialog } from './dialogs'
import { readChoice, taskMenuItems, type TaskMenuPlace } from '@/project/taskMenu'

const visit = vi.fn()
vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  router: { visit: (...a: unknown[]) => visit(...a), reload: vi.fn() },
}))
const NewProjectModal = (await import('@/sidebar/NewProjectModal.vue')).default
const SaveTemplateDialog = (await import('./SaveTemplateDialog.vue')).default
enableAutoUnmount(afterEach)

/* M6.5 T6 (Figma 143:22216, 143:22557, 143:22798 + dev notes): the gallery, saving, the task menu item. */
const card = (id: string, name: string, scope: TemplateCard['scope'], extra: Partial<TemplateCard> = {}): TemplateCard => ({
  id, kind: 'project', scope, name, description: null, color: null, sections: 2, tasks: 3, subtasks: 1, preview: { sections: ['Design', 'Go live'], tasks: ['Sitemap'] }, mine: scope === 'personal', can_manage: false, ...extra,
})
const ws = { id: 'W1', slug: 'alpha', name: 'Venture Co', role: 'member' as const }
let calls: { method: string; url: string; body: unknown }[]
let fail: (url: string) => { status: number; code: string } | null

beforeEach(() => {
  calls = []
  fail = () => null
  visit.mockReset()
  useToast().clear()
  newProjectDialog.open = false
  saveTemplateDialog.open = false
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    calls.push({ method, url, body: init.body ? JSON.parse(String(init.body)) : null })
    const refused = fail(url)
    if (refused) return new Response(JSON.stringify({ message: 'no', errors: {}, code: refused.code }), { status: refused.status })
    if (url.includes('/project-templates')) {
      return new Response(JSON.stringify({ data: [card('T1', 'Website launch', 'workspace'), card('T2', 'Client onboarding', 'personal')], starters: [card('starter:kanban', 'Kanban', 'starter', { description: 'To do, in progress, done' })] }), { status: 200 })
    }
    if (url.includes('/template-summary')) return new Response(JSON.stringify({ data: { sections: 4, tasks: 24, subtasks: 31, last_day: 34, private: false, can_share: false } }), { status: 200 })
    if (url.endsWith('/projects/from-template')) return new Response(JSON.stringify({ data: { id: 'P9', name: 'Website launch' }, undo_token: 'U1', undo_expires_at: '' }), { status: 201 })
    return new Response(JSON.stringify({ data: card('T3', 'Saved', 'personal') }), { status: 201 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const i18n = () => ({ global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('the template gallery — M6.5', () => {
  it('filters by source and by search text in names, sections and first tasks', () => {
    const cards = [card('T1', 'Website launch', 'workspace'), card('T2', 'Client onboarding', 'personal', { preview: { sections: ['Kick-off'], tasks: [] } }), card('starter:kanban', 'Kanban', 'starter')]
    expect(filterTemplates(cards, 'all', '').map((c) => c.id)).toEqual(['T1', 'T2', 'starter:kanban'])
    expect(filterTemplates(cards, 'mine', '').map((c) => c.id)).toEqual(['T2'])
    expect(filterTemplates(cards, 'workspace', '').map((c) => c.id)).toEqual(['T1'])
    expect(filterTemplates(cards, 'starters', '').map((c) => c.id)).toEqual(['starter:kanban'])
    expect(filterTemplates(cards, 'all', 'kick').map((c) => c.id)).toEqual(['T2'])
  })

  it('applies the chosen template with the start date, opens the project and offers an Undo', async () => {
    newProjectDialog.open = true
    mount(NewProjectModal, { attachTo: document.body, props: { workspace: ws, timeZone: 'UTC' }, ...i18n() })
    await flushPromises()
    const cards = [...document.querySelectorAll('[role="radio"]')].map((c) => c.getAttribute('data-testid'))
    expect(cards).toEqual(['template-card-T1', 'template-card-T2', 'template-card-starter:kanban'])
    document.querySelector<HTMLElement>('[data-testid="new-project-source-starters"]')!.click()
    await flushPromises()
    expect(document.querySelectorAll('[role="radio"]')).toHaveLength(1)
    expect(document.querySelector('[data-testid="template-card-starter:kanban"]')?.getAttribute('aria-checked')).toBe('true')
    const date = document.querySelector<HTMLInputElement>('[data-testid="template-start"] input, input[data-testid="template-start"]')!
    date.value = '2027-01-04'
    date.dispatchEvent(new Event('input'))
    document.querySelector<HTMLElement>('[data-testid="template-use"]')!.click()
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/projects/from-template', body: { template: 'starter:kanban', start_on: '2027-01-04' } })
    expect(visit).toHaveBeenCalledWith('/w/alpha/p/P9')
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'undo' })
    expect(newProjectDialog.open).toBe(false)
  })

  it('says so when using a template fails, and stays open', async () => {
    fail = (url) => (url.endsWith('/from-template') ? { status: 500, code: 'server_error' } : null)
    newProjectDialog.open = true
    mount(NewProjectModal, { attachTo: document.body, props: { workspace: ws }, ...i18n() })
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="template-use"]')!.click()
    await flushPromises()
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'The template could not be used. Try again.' })
    expect(newProjectDialog.open).toBe(true)
    expect(visit).not.toHaveBeenCalled()
  })
})

describe('save as template — M6.5', () => {
  it('shows the counts, keeps assignees and comments out, and saves for me when the workspace may not have it', async () => {
    openSaveTemplate('project', 'P1', 'Website relaunch')
    mount(SaveTemplateDialog, { attachTo: document.body, props: { workspace: ws }, ...i18n() })
    await flushPromises()
    const text = document.querySelector('[data-testid="save-template"]')!.textContent ?? ''
    expect(text).toContain('4 · 24')
    expect(text).toContain('day 0 … day 34')
    expect(text).toContain('not kept — pick on use')
    expect(document.querySelector('[data-testid="save-template-workspace"]')?.hasAttribute('disabled')).toBe(true)
    document.querySelector<HTMLElement>('[data-testid="save-template-descriptions"] input, [data-testid="save-template-descriptions"]')!.click()
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="save-template-submit"]')!.click()
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/projects/P1/templates', body: { name: 'Website relaunch', scope: 'personal', include: { descriptions: false, tasks: true } } })
    expect(saveTemplateDialog.open).toBe(false)
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'success' })
  })

  it('tells why a private task cannot go to the workspace', async () => {
    fail = (url) => (url.includes('/tasks/') ? { status: 422, code: 'template_private_source' } : null)
    openSaveTemplate('task', 'K1', 'Bug report')
    mount(SaveTemplateDialog, { attachTo: document.body, props: { workspace: { ...ws, role: 'owner' } }, ...i18n() })
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="save-template-submit"]')!.click()
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ url: '/api/v1/w/alpha/tasks/K1/templates', body: { scope: 'workspace' } })
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'Private content stays private: it can only be saved for you.' })
    expect(saveTemplateDialog.open).toBe(true)
  })
})

describe('the task menu — M6.5', () => {
  const place = (can: TaskMenuPlace['can']): TaskMenuPlace => ({ canEdit: false, today: '2026-12-01', can })
  const t = (key: string) => key
  it('offers "Save as task template…" where the place allows it, even without edit rights', () => {
    const task = { id: 'K1', title: 'Bug', completed: false }
    expect(taskMenuItems(task, place({ template: true }), t).map((i) => i.key)).toEqual(['template'])
    expect(taskMenuItems(task, place({}), t).map((i) => i.key)).toEqual([])
    expect(readChoice('template', task, '2026-12-01')).toEqual({ kind: 'template' })
  })
})
