import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import DashboardView from './DashboardView.vue'
import type { DashboardData } from './api'

enableAutoUnmount(afterEach)

function payload(over: Partial<DashboardData> = {}): DashboardData {
  return {
    scope: 'project', project_id: 'P1', today: '2026-11-30',
    kpi: { open: 14, open_change: -3, done_this_week: 9, done_change: 4, overdue: 3, overdue_high: 2, total: 24, done: 10, estimate_minutes: null, logged_minutes: null },
    groups: [{ id: 'S1', name: 'To do', open: 4, done: 0 }, { id: null, name: null, open: 1, done: 2 }],
    open_by_assignee: { rows: [{ sub: 'anna', name: 'Anna', count: 6 }, { sub: null, name: null, count: 2 }], others: 0 },
    overdue_by_assignee: { rows: [], others: 0 },
    time_by_assignee: null,
    burnup: [{ day: '2026-11-29', scope: 20, done: 8 }, { day: '2026-11-30', scope: 24, done: 10 }],
    milestones: [
      { id: 'M1', title: 'Design sign-off', due_on: '2026-11-20', due_at: null, state: 'done' },
      { id: 'M2', title: 'Content freeze', due_on: '2026-12-04', due_at: null, state: 'at_risk' },
    ],
    ...over,
  }
}
let answer: DashboardData = payload()
let urls: string[] = []

beforeEach(() => {
  answer = payload()
  urls = []
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    urls.push(url)
    return new Response(JSON.stringify({ data: answer }), { status: 200 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const render = (projectId: string | null = 'P1') =>
  mount(DashboardView, { attachTo: document.body, props: { slug: 'alpha', projectId, locale: 'en' }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('DashboardView — N9 (Figma 141:21924)', () => {
  it('shows the KPIs with their change in words, and the time card empty until time is logged', async () => {
    const w = render()
    await flushPromises()
    expect(urls[0]).toBe('/api/v1/w/alpha/dashboard?project=P1')
    expect(w.get('[data-testid="kpi-open"]').text()).toContain('14')
    expect(w.get('[data-testid="kpi-open"]').text()).toContain('-3 vs last week')
    expect(w.get('[data-testid="kpi-done"]').text()).toContain('+4 vs last week')
    expect(w.get('[data-testid="kpi-overdue"]').text()).toContain('2 high priority')
    expect(w.get('[data-testid="kpi-time"]').text()).toContain('Time tracking is not on yet')
    expect(w.get('[data-testid="time-card"]').text()).toContain('Shows here once time is logged on tasks.')
  })

  it('names the unassigned and the tasks without a section, and marks a milestone at risk', async () => {
    const w = render()
    await flushPromises()
    expect(w.text()).toContain('Unassigned')
    expect(w.text()).toContain('No section')
    expect(w.text()).toContain('1 open · 2 done')
    expect(w.text()).toContain('At risk')
  })

  it('draws the burn-up and offers it as a table', async () => {
    const w = render()
    await flushPromises()
    expect(w.find('svg[role="img"]').attributes('aria-label')).toBe('Last 2 days: 24 tasks in scope, 10 done.')
    expect(w.findAll('polyline')).toHaveLength(2)
    await w.get('[data-testid="burnup-table"]').trigger('click')
    expect(w.findAll('tbody tr')).toHaveLength(2)
    expect(w.find('tbody tr').text()).toContain('20')
  })

  it('says so when there is nothing yet, and groups by project at workspace level', async () => {
    answer = payload({ kpi: { ...payload().kpi, total: 0, open: 0 } })
    const empty = render()
    await flushPromises()
    expect(empty.text()).toContain('No tasks yet')

    answer = payload({ scope: 'workspace', project_id: null })
    const ws = render(null)
    await flushPromises()
    expect(urls.at(-1)).toBe('/api/v1/w/alpha/dashboard')
    expect(ws.text()).toContain('By project')
  })

  it('M6.10 (Figma 154:26144): estimate vs logged per task, an over-run in danger with the numbers', async () => {
    answer = payload({
      time_by_assignee: [],
      time_by_task: [
        { id: 'T1', title: 'Translate landing', estimate_minutes: 960, logged_minutes: 1080 },
        { id: 'T2', title: 'Blog template', estimate_minutes: 840, logged_minutes: 540 },
      ],
    })
    const w = render()
    await flushPromises()
    const rows = w.get('[data-testid="time-by-task"]').findAll('li')
    expect(rows).toHaveLength(2)
    expect(rows[0]!.text()).toContain('Translate landing')
    expect(rows[0]!.text()).toContain('16 h est · 18 h logged')
    expect(rows[0]!.find('.db__time-caption').classes()).toContain('is-over')
    expect(rows[0]!.find('.db__time-bar--over').exists()).toBe(true)
    expect(rows[1]!.find('.db__time-bar--logged').exists()).toBe(true)
    expect(rows[1]!.find('.db__time-caption').classes()).not.toContain('is-over')
  })
})

