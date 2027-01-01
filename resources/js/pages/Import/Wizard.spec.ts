import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent } from 'vue'
import { I18N_KEY, createI18n } from '@/i18n'
import { acceptable, type ImportRun } from '@/import/api'
import Wizard from './Wizard.vue'

vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  Head: (await import('vue')).defineComponent({ render: () => null }),
  usePage: () => ({ props: {} }),
}))
vi.mock('@/layouts/AppShell.vue', () => ({ default: defineComponent({ template: '<div><slot /></div>' }) }))

const run = (columns: Record<string, string>): ImportRun => ({
  id: 'r1', status: 'draft', progress: null, cancel_requested: false, has_log: false, undo_until: null, error_code: null, report: null,
  files: [{
    id: 'f1', status: 'ready', name: 'Launch.xlsx', bytes: 10, format: 'monday_xlsx', error_code: null, columns,
    counts: { tasks: 2, subtasks: 1, sections: 1, people: 1, fields: 1, completed: 1, tags: 0 },
    detection: {
      format: 'monday_xlsx', encoding: 'utf-8', delimiter: null, rows: 2, columns: ['Name', 'Status', 'Stage'],
      labels: { Status: ['Stuck', 'Shipped'], Stage: ['Draft'] },
      preview: { columns: ['#section', 'Name', 'Status', 'Stage'], rows: [{ '#section': 'This month', Name: 'Hero', Status: 'Shipped', Stage: 'Draft' }] },
    },
  }],
})

/** M8.1: the wizard's second step for a monday.com board. */
describe('the import wizard with a monday.com board', () => {
  afterEach(() => vi.unstubAllGlobals())

  async function detect(columns: Record<string, string>) {
    const calls: { method: string; url: string; body: unknown }[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      calls.push({ method: init?.method ?? 'GET', url, body: init?.body ? JSON.parse(String(init.body)) : null })
      return new Response(JSON.stringify({ data: run(columns) }), { status: 200, headers: { 'Content-Type': 'application/json' } })
    }))
    const wrapper = mount(Wizard, {
      props: { workspace: { id: 'w', slug: 'alpha', name: 'Alpha' } as never, runId: 'r1' },
      global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
    })
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text() === 'Continue with 1 file')!.trigger('click')
    return { wrapper, calls }
  }

  it('takes .xlsx files', () => {
    expect(acceptable('Board.XLSX')).toBe(true)
    expect(acceptable('Board.xls')).toBe(false)
  })

  it('names the group column and offers the labels of the chosen status column', async () => {
    const { wrapper } = await detect({ status: 'Status' })
    expect(wrapper.find('th').text()).toBe('Group')
    expect(wrapper.text()).toContain('What the board\'s columns mean')
    const done = wrapper.findAll('.roles__item').find((r) => r.text().includes('Label that means done'))!
    expect(done.text()).toContain('Shipped')
    expect(done.text()).not.toContain('Draft')
  })

  it('drops the done label when another status column is chosen', async () => {
    const { wrapper, calls } = await detect({ status: 'Status', done: 'Shipped' })
    await wrapper.findAll('.roles__item').find((r) => r.text().startsWith('Status'))!.find('select').setValue('Stage')
    await flushPromises()
    expect(calls.find((c) => c.method === 'PUT')?.body).toEqual({ columns: { status: 'Stage' }, skip: [] })
  })
})
