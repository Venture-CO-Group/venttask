import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import WorkloadGrid from './WorkloadGrid.vue'
import type { WorkloadData } from './api'

enableAutoUnmount(afterEach)

const cell = (over: object = {}) => ({ minutes: 0, count: 0, unestimated: 0, capacity_minutes: 2400, away: null, tasks: [], ...over })
function payload(): WorkloadData {
  return {
    from: '2026-11-30',
    weeks: [{ start: '2026-11-30', end: '2026-12-06' }, { start: '2026-12-07', end: '2026-12-13' }],
    default_mode: 'hours', default_hours: 40, capacity_edit: 'all', project_role: 'admin',
    people: [
      { sub: 'anna', name: 'Anna Kovács', guest: false, hours_per_week: 40, working_days: [1, 2, 3, 4, 5], task_limit: null, cells: [cell({ minutes: 2760, count: 1, tasks: ['T1'] }), cell({ away: 'full', capacity_minutes: 0 })] },
      { sub: 'bence', name: 'Bence Nagy', guest: false, hours_per_week: 40, working_days: [1, 2, 3, 4, 5], task_limit: null, cells: [cell(), cell()] },
    ],
    tasks: [{ id: 'T1', title: 'Translate landing', assignee_sub: 'anna', project_id: 'P1', start_on: null, due_on: '2026-12-02', due_at: null, estimate_minutes: 2760, version: 3, can_edit: true }],
  }
}
let fail = false
let loadFails = false
let noEstimates = false
let calls: { method: string; url: string; headers: Record<string, string>; body: unknown }[] = []

beforeEach(() => {
  fail = false
  loadFails = false
  noEstimates = false
  calls = []
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push({ method: init.method ?? 'GET', url, headers: (init.headers ?? {}) as Record<string, string>, body: init.body ? JSON.parse(String(init.body)) : null })
    const json = (b: unknown, s = 200) => new Response(JSON.stringify(b), { status: s })
    if (url.includes('/workload?')) {
      if (loadFails) return json({ message: 'down', code: 'server_error' }, 500)
      const data = payload()
      if (noEstimates) data.tasks = data.tasks.map((task) => ({ ...task, estimate_minutes: null }))
      return json({ data })
    }
    if (init.method === 'PATCH') return fail ? json({ message: 'no', code: 'forbidden' }, 403) : json({ data: { id: 'T1', version: 4 } })
    return json({ data: {} })
  }))
})
afterEach(() => vi.unstubAllGlobals())

function render() {
  return mount(WorkloadGrid, {
    attachTo: document.body,
    props: { slug: 'alpha', projectId: 'P1', me: 'anna', locale: 'en', timeZone: 'UTC' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}

describe('WorkloadGrid — N8 (Figma 141:21436)', () => {
  it('prints load of capacity in every cell, flags overload, and shows out-of-office', async () => {
    const w = render()
    await flushPromises()
    const anna = w.findAll('[data-cell^="0:"]')
    expect(anna[0]!.text()).toContain('46 h / 40 h')
    expect(anna[0]!.attributes('data-level')).toBe('over')
    expect(anna[0]!.attributes('aria-label')).toMatch(/^Anna Kovács, Nov 30\s*–\s*Dec 6: 46 h \/ 40 h, over capacity$/)
    expect(anna[1]!.text()).toBe('Out of office')
    expect(w.text()).toContain('Capacity: 40 h / week · out-of-office removed')
  })

  it('switches to task counts', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="workload-count"]').trigger('click')
    expect(w.find('[data-cell="0:0"]').text()).toContain('1 task')
  })

  it('moves a task a week later from its menu: shown at once, PATCH with If-Match, an Undo', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-cell="0:0"]').trigger('click')
    expect(w.get('[data-testid="workload-side"]').text()).toContain('Translate landing')
    const vm = w.vm as unknown as { $: { setupState: { onMenu: (t: unknown, k: string) => void; data: WorkloadData } } }
    vm.$.setupState.onMenu(vm.$.setupState.data.tasks[0], 'week:1')
    await flushPromises()
    const patch = calls.find((c) => c.method === 'PATCH')!
    expect(patch.url).toBe('/api/v1/w/alpha/tasks/T1')
    expect(patch.headers['If-Match']).toBe('"3"')
    expect(patch.body).toEqual({ due_on: '2026-12-09' })
    expect(w.find('[data-cell="0:0"]').text()).toContain('0 h / 40 h')
    expect(useToast().toasts.at(-1)?.variant).toBe('undo')
  })

  it('puts the task back with an error toast when the server refuses', async () => {
    fail = true
    const w = render()
    await flushPromises()
    const vm = w.vm as unknown as { $: { setupState: { onMenu: (t: unknown, k: string) => void; data: WorkloadData } } }
    vm.$.setupState.onMenu(vm.$.setupState.data.tasks[0], 'to:bence')
    await flushPromises()
    expect(w.find('[data-cell="0:0"]').text()).toContain('46 h / 40 h')
    expect(w.find('[data-cell="1:0"]').text()).toContain('0 h / 40 h')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })

  it('M6.10 (Figma 154:26077): a failed load says the tasks are fine and retries', async () => {
    loadFails = true
    const w = render()
    await flushPromises()
    const error = w.get('[data-testid="view-load-error"]')
    expect(error.text()).toContain('Couldn’t load the numbers')
    expect(error.text()).toContain('Your tasks are fine — only this view failed.')
    loadFails = false
    await error.get('button').trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="view-load-error"]').exists()).toBe(false)
    expect(w.findAll('[data-cell^="0:"]').length).toBeGreaterThan(0)
  })

  it('M6.10 (Figma 154:26060): hours mode without any estimate offers the task count', async () => {
    noEstimates = true
    const w = render()
    await flushPromises()
    const empty = w.get('[data-testid="workload-no-estimates"]')
    expect(empty.text()).toContain('No estimates yet')
    await empty.get('button').trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="workload-no-estimates"]').exists()).toBe(false)
    expect(w.findAll('[data-cell^="0:"]').length).toBeGreaterThan(0)
  })

  it('M6.10 (Figma 154:25930): the capacity popover saves the hours and the working days', async () => {
    const w = render()
    await flushPromises()
    await w.get('.wl__name--edit').trigger('click')
    await flushPromises()
    const pop = document.body
    expect(pop.textContent).toContain('Anna Kovács · capacity')
    expect(pop.textContent).toContain('Working days')
    ;(pop.querySelector('[data-testid="capacity-day-5"]') as HTMLElement).click() // Friday off
    await flushPromises()
    const input = pop.querySelector('[data-testid="capacity-input"] input, input[data-testid="capacity-input"]') as HTMLInputElement
    input.value = '32'
    input.dispatchEvent(new Event('input'))
    ;(pop.querySelector('[data-testid="capacity-save"]') as HTMLElement).click()
    await flushPromises()
    const put = calls.find((c) => c.method === 'PUT')
    expect(put?.url).toContain('/capacity/anna')
    expect(put?.body).toEqual({ hours_per_week: 32, working_days: [1, 2, 3, 4], task_limit: null })
  })

  it('M6.13 (H54 (3)): a weekly task limit flags overload in task-count mode; refused — back with a toast', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="workload-count"]').trigger('click')
    // No limit: no signal, as before.
    expect(w.find('[data-cell="0:0"]').attributes('data-level')).toBe('ok')

    await w.get('.wl__name--edit').trigger('click')
    await flushPromises()
    const limit = document.body.querySelector('[data-testid="capacity-limit"] input, input[data-testid="capacity-limit"]') as HTMLInputElement
    expect(document.body.textContent).toContain('Task limit per week')
    limit.value = '1'
    limit.dispatchEvent(new Event('input'))
    ;(document.body.querySelector('[data-testid="capacity-save"]') as HTMLElement).click()
    await flushPromises()
    expect(calls.find((c) => c.method === 'PUT')?.body).toEqual({ hours_per_week: 40, working_days: [1, 2, 3, 4, 5], task_limit: 1 })
    // 1 task of 1: at the limit — the warning, as at 100 % of the hours.
    expect(w.find('[data-cell="0:0"]').attributes('data-level')).toBe('warn')
    expect(w.find('[data-cell="0:0"]').text()).toContain('1 / 1 task')
  })

  it('M6.13: a refused task limit goes back, with an error toast (rule 6)', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
      const json = (b: unknown, s = 200) => new Response(JSON.stringify(b), { status: s })
      if (url.includes('/workload?')) {
        const data = payload()
        data.people[0]!.cells[0]!.count = 3
        return json({ data })
      }
      return init.method === 'PUT' ? json({ message: 'no', code: 'server_error' }, 500) : json({ data: {} })
    }))
    const w = render()
    await flushPromises()
    await w.get('[data-testid="workload-count"]').trigger('click')
    await w.get('.wl__name--edit').trigger('click')
    await flushPromises()
    const limit = document.body.querySelector('[data-testid="capacity-limit"] input, input[data-testid="capacity-limit"]') as HTMLInputElement
    limit.value = '2'
    limit.dispatchEvent(new Event('input'))
    ;(document.body.querySelector('[data-testid="capacity-save"]') as HTMLElement).click()
    await flushPromises()
    expect(w.find('[data-cell="0:0"]').attributes('data-level')).toBe('ok')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })
})

