import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { VtSelect } from '@venture-co-group/ui'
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

/** M8.1.3: the wizard's first step with a monday.com token. */
describe('the import wizard with a monday.com token', () => {
  afterEach(() => vi.unstubAllGlobals())
  const TOKEN = 'eyJhbGciOi.monday.token'
  const draft = { ...run({}), files: [] }

  function source(answers: Record<string, () => Response>, mondayAvailable = true) {
    const calls: { method: string; url: string; body: unknown }[] = []
    const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      const method = init?.method ?? 'GET'
      calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
      const answer = Object.entries(answers).find(([key]) => `${method} ${url}`.endsWith(key))
      return answer ? answer[1]() : json({ data: draft })
    }))
    const wrapper = mount(Wizard, {
      props: { workspace: { id: 'w', slug: 'alpha', name: 'Alpha' } as never, runId: null, asanaAvailable: true, mondayAvailable },
      global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
    })
    const card = () => wrapper.get('[data-testid="token-monday"]')
    const connect = async () => {
      await card().get('input[type="password"]').setValue(TOKEN)
      await card().findAll('button').find((b) => b.text() === 'Connect')!.trigger('click')
      await flushPromises()
    }
    return { wrapper, calls, card, connect, json }
  }
  const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
  const good = {
    'POST /monday/connect': () => json({ data: { name: 'Tamás', account: 'Venture' } }),
    'GET /monday/boards': () => json({ data: [{ id: '9001', name: 'Launch', workspace: 'Ops' }, { id: '9002', name: 'Hiring', workspace: null }] }),
    'POST /monday/boards': () => json({ data: draft }, 202),
  }
  const answers = (more: Record<string, () => Response> = {}) => Object.fromEntries(Object.entries({ ...good, ...more }).map(([k, v]) => [k.replace(' ', ' /api/v1/w/alpha/imports/r1'), v]))

  it('does not offer the token while it is switched off', () => {
    const { wrapper } = source({}, false)
    expect(wrapper.find('[data-testid="token-monday"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="token-asana"]').exists()).toBe(true)
  })

  it('connects, forgets the token in the browser, and sends only the boards that were ticked', async () => {
    const { wrapper, calls, card, connect } = source(answers())
    await connect()
    expect(calls.find((c) => c.url.endsWith('/monday/connect'))?.body).toEqual({ token: TOKEN })
    expect(card().text()).toContain('Tamás')
    expect(wrapper.html()).not.toContain(TOKEN)
    const choose = () => card().findAll('button').find((b) => b.text().startsWith('Import'))!
    expect(choose().attributes('disabled')).toBeDefined() // nothing is ticked for them: every board costs calls
    expect(card().get('.list__head').text()).toBe('monday.com boards · 20 selected')
    await card().findAll('input[type="checkbox"]')[1]!.setValue(true)
    expect(card().get('.list__head').text()).toBe('monday.com boards · 21 selected')
    expect(choose().text()).toBe('Import 1 board')
    await choose().trigger('click')
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST' && c.url.endsWith('/monday/boards'))?.body).toEqual({ boards: [{ id: '9002', name: 'Hiring' }] })
  })

  it('says why a connection failed', async () => {
    const { card, connect } = source(answers({ 'POST /monday/connect': () => json({ message: 'x', code: 'import_monday_token_rejected' }, 422) }))
    await connect()
    expect(card().get('[role="alert"]').text()).toBe('monday.com did not accept this token')
    expect(card().get('[role="alert"]').classes()).toContain('error')
  })

  it('says when monday asks for a pause', async () => {
    const { card, connect } = source(answers({ 'POST /monday/connect': () => json({ message: 'x', code: 'import_service_busy' }, 429) }))
    await connect()
    expect(card().get('[role="alert"]').text()).toBe('The service asks for a pause. Try again in a minute')
    expect((card().get('input[type="password"]').element as HTMLInputElement).value).toBe(TOKEN) // a retry needs it
  })

  it('goes back to the token field when the token is gone from the server', async () => {
    const { card, connect } = source(answers({ 'POST /monday/boards': () => json({ message: 'x', code: 'import_token_gone' }, 422) }))
    await connect()
    await card().findAll('input[type="checkbox"]')[0]!.setValue(true)
    await card().findAll('button').find((b) => b.text().startsWith('Import'))!.trigger('click')
    await flushPromises()
    expect(card().get('[role="alert"]').text()).toBe('The token is no longer here. Connect again')
    expect((card().get('input[type="password"]').element as HTMLInputElement).value).toBe('')
  })

  describe('and the Asana card beside it', () => {
    const R = '/api/v1/w/alpha/imports/r1/asana'
    const project = (gid: string, name: string, archived = false) => ({ gid, name, archived, team: 'Ops' })
    const asana = (more: Record<string, () => Response> = {}) => source({
      [`POST ${R}/connect`]: () => json({ data: { name: 'Kata', workspaces: [{ gid: 'w1', name: 'Agency' }, { gid: 'w2', name: 'Side' }] } }),
      [`GET ${R}/projects?workspace=w1`]: () => json({ data: [project('p1', 'Launch'), project('p2', 'Old', true)] }),
      [`GET ${R}/projects?workspace=w2`]: () => json({ data: [project('p3', 'Garden'), project('p4', 'House')] }),
      [`POST ${R}/projects`]: () => json({ data: draft }, 202),
      ...more,
    })
    const open = async (made: ReturnType<typeof source>) => {
      const card = () => made.wrapper.get('[data-testid="token-asana"]')
      await card().get('input[type="password"]').setValue('2/120987/secret')
      await card().findAll('button').find((b) => b.text() === 'Connect')!.trigger('click')
      await flushPromises()
      const ticked = () => card().findAll('input[type="checkbox"]').map((c) => (c.element as HTMLInputElement).checked)
      const choose = async () => {
        await card().findAll('button').find((b) => b.text().startsWith('Import'))!.trigger('click')
        await flushPromises()
      }
      return { card, ticked, choose }
    }

    it('ticks what is not archived, follows the workspace, and sends the chosen projects', async () => {
      const made = asana()
      const { card, ticked, choose } = await open(made)
      expect(card().text()).toContain('Kata')
      expect(ticked()).toEqual([true, false])
      card().getComponent(VtSelect).vm.$emit('update:modelValue', 'w2')
      await flushPromises()
      expect(ticked()).toEqual([true, true])
      await card().findAll('input[type="checkbox"]')[0]!.setValue(false)
      await choose()
      expect(made.calls.find((c) => c.method === 'POST' && c.url.endsWith('/asana/projects'))?.body).toEqual({ workspace: 'w2', projects: [{ gid: 'p4', name: 'House' }] })
    })

    it('keeps the token for a retry, and asks for it again when it is gone', async () => {
      const busy = await open(asana({ [`POST ${R}/connect`]: () => json({ message: 'x', code: 'import_service_busy' }, 429) }))
      expect((busy.card().get('input[type="password"]').element as HTMLInputElement).value).toBe('2/120987/secret')
      const gone = await open(asana({ [`POST ${R}/projects`]: () => json({ message: 'x', code: 'import_token_gone' }, 422) }))
      expect(gone.card().find('input[type="password"]').exists()).toBe(false)
      await gone.choose()
      expect((gone.card().get('input[type="password"]').element as HTMLInputElement).value).toBe('')
    })
  })
})
