import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { HttpError } from '@/http'
import AutomationsPanel from './AutomationsPanel.vue'
import type { AutomationsState, Catalogue, Rule } from './api'
import { needsValue, ruleErrors, ruleSummary, runBadge } from './summary'

vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({ props: { shell: { user: { sub: 'sub-tamas', name: 'Tamás' }, workspaces: [] }, preferences: { timezone: 'Europe/Budapest' } } }),
}))

/*
 * M7.8 Project · Automations (Figma 167:26630, dev notes 1–5): the list with its readable summary, the
 * runs badge and the paused badges; the switch optimistic with rollback + toast; the editor's 5 / 5
 * limits and inline "Pick a value."; the read-only note; the empty state; Delete with Undo.
 */
const catalogue: Catalogue = {
  sections: [{ id: '01S1', name: 'To do', is_done_column: false }, { id: '01S2', name: 'Done', is_done_column: true }],
  labels: [{ id: '01L1', name: 'bug', color: 'task' }],
  people: [{ sub: 'sub-anna', name: 'Anna', assignable: true }],
  fields: [],
}
const rule = (over: Partial<Rule> = {}): Rule => ({
  id: '01R1', project_id: '01P', name: 'Done → mark complete', enabled: true,
  trigger: { type: 'task.moved_to_section', section_id: '01S2' }, conditions: [], actions: [{ type: 'complete' }],
  schema_version: 1, status: 'active', paused_reason: null, paused_at: null, created_by: { sub: 'sub-tamas', name: 'Tamás' },
  runs_24h: 12, version: 1, updated_at: '2026-12-02T10:00:00Z', ...over,
})
let state: AutomationsState
let calls: [string, string, unknown][]
let answer: (method: string, url: string, body: unknown) => Response | null

enableAutoUnmount(afterEach)
beforeEach(async () => {
  state = { rules: [rule()], can_manage: true, catalogue, limits: { conditions: 5, actions: 5 } }
  calls = []
  answer = () => null
  await loadNamespace('automations')
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    const body = init.body ? JSON.parse(String(init.body)) : null
    calls.push([method, url, body])
    const custom = answer(method, url, body)
    if (custom) return custom
    if (url.includes('/runs')) return new Response(JSON.stringify({ data: { items: [], counts: { failed: 0, conflict: 0 }, next_cursor: null } }))
    if (method === 'GET') return new Response(JSON.stringify({ data: state }))
    return new Response(JSON.stringify({ data: rule() }))
  }))
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

const render = () => mount(AutomationsPanel, { props: { slug: 'alpha', projectId: '01P' }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } }, attachTo: document.body })
const t = (key: string, params?: Record<string, string | number | Date>) => createI18n('en').t(key, params)

describe('summary — M7.8', () => {
  it('reads a rule as "When … → …"', () => {
    expect(ruleSummary(rule(), catalogue, t, 'en')).toBe('When a task moves to Done → complete the task')
    expect(ruleSummary(rule({ trigger: { type: 'task.created' }, conditions: [{ field: 'label', op: 'contains', value: '01L1' }], actions: [{ type: 'assign', sub: 'sub-anna' }, { type: 'add_label', label_id: '01L1' }] }), catalogue, t, 'en'))
      .toBe('When a task is created, if 1 condition matches → assign Anna and add label bug')
  })

  it('labels a run and reads the server\'s 422 by path', () => {
    expect(runBadge({ status: 'stopped', depth: 3 } as never, t)).toEqual({ label: 'Stopped · depth 3', tone: 'danger' })
    expect(runBadge({ status: 'skipped', depth: 1 } as never, t).tone).toBe('neutral')
    expect(ruleErrors(new HttpError(422, 'validation_failed', { errors: { 'conditions.1.value': ['automations.errors.value'], name: ['The name is required.'] } })))
      .toEqual({ 'conditions.1.value': 'automations.errors.value', name: 'automations.errors.value' })
    expect(needsValue({ op: 'is_empty' })).toBe(false)
  })
})

describe('Project · Automations — M7.8', () => {
  it('lists the rule with its summary and runs badge; a paused rule shows its reason and the card', async () => {
    state.rules.push(rule({ id: '01R2', name: 'Ping-pong', enabled: true, status: 'paused', paused_reason: 'rate', runs_24h: 0 }))
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="automation-row-01R1"]').text()).toContain('When a task moves to Done → complete the task')
    expect(w.get('[data-testid="automation-badge-01R1"]').text()).toBe('12 runs · 24 h')
    expect(w.get('[data-testid="automation-badge-01R2"]').text()).toBe('Paused · loop')
    expect(w.get('[data-testid="automation-paused-01R2"]').text()).toContain('“Ping-pong” is paused')
  })

  it('switches a rule off at once and jumps back with an error toast when the server refuses', async () => {
    answer = (method) => (method === 'PUT' ? new Response(JSON.stringify({ message: 'x', code: 'server_error' }), { status: 500 }) : null)
    const w = render()
    await flushPromises()
    await w.get('[data-testid="automation-toggle-01R1"] button').trigger('click')
    await flushPromises()
    expect(calls.some(([m, u, b]) => m === 'PUT' && u.endsWith('/automations/01R1/enabled') && (b as { enabled: boolean }).enabled === false)).toBe(true)
    expect(useToast().toasts.some((x) => x.title === 'That didn\'t work. Nothing was changed.')).toBe(true)
    expect(w.get('[data-testid="automation-badge-01R1"]').text()).toBe('12 runs · 24 h')
  })

  it('disables "Add condition" at 5 / 5 and shows "Pick a value." under an empty row', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="automation-new"]').trigger('click')
    await flushPromises()
    const add = () => document.querySelector('[data-testid="automation-add-condition"]') as HTMLButtonElement
    for (let i = 0; i < 5; i++) {
      add().click()
      await flushPromises()
    }
    expect(add().disabled).toBe(true)
    expect(document.body.textContent).toContain('5 / 5 — maximum reached.')
    ;(document.querySelector('[data-testid="automation-name"] input, input[data-testid="automation-name"]') as HTMLInputElement).value = 'Rule'
    ;(document.querySelector('[data-testid="automation-save"]') as HTMLButtonElement).click()
    await flushPromises()
    expect(document.body.textContent).toContain('Pick a value.')
    expect(calls.some(([m]) => m === 'POST')).toBe(false)
  })

  it('reads only for someone who is not a project admin: no New rule, no menu, a lock note', async () => {
    state.can_manage = false
    const w = render()
    await flushPromises()
    expect(w.find('[data-testid="automation-new"]').exists()).toBe(false)
    expect(w.find('[data-testid="automation-menu-01R1"]').exists()).toBe(false)
    expect(w.get('[data-testid="automations-readonly"]').text()).toContain('Only project admins can create or change automations.')
  })

  it('shows the empty state with New rule', async () => {
    state.rules = []
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="automations-empty"]').text()).toContain('No automations yet')
    expect(w.find('[data-testid="automation-new"]').exists()).toBe(true)
  })

  it('deletes at once with an Undo offer, and puts the rule back when the server refuses', async () => {
    answer = (method) => (method === 'DELETE' ? new Response(JSON.stringify({ message: 'x', code: 'server_error' }), { status: 500 }) : null)
    const w = render()
    await flushPromises()
    await w.get('[data-testid="automation-menu-01R1"]').trigger('click')
    await flushPromises()
    const del = [...document.querySelectorAll('[role="menuitem"]')].find((e) => e.textContent?.includes('Delete')) as HTMLElement
    del.click()
    await flushPromises()
    expect(calls.some(([m, u]) => m === 'DELETE' && u.endsWith('/automations/01R1'))).toBe(true)
    expect(w.find('[data-testid="automation-row-01R1"]').exists()).toBe(true)
    expect(useToast().toasts.some((x) => x.variant === 'error')).toBe(true)
  })
})
