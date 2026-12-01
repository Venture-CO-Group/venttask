import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import CardDefaultsSettings from './CardDefaultsSettings.vue'

enableAutoUnmount(afterEach)

let mine: Record<string, unknown> = {}
let puts: unknown[] = []

beforeEach(() => {
  mine = { group: 'section', card: null }
  puts = []
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit = {}) => {
    const json = (b: unknown) => new Response(JSON.stringify(b), { status: 200 })
    if (url.includes('/view-preferences') && init.method === 'PUT') {
      puts.push(JSON.parse(String(init.body)))
      return json({ data: JSON.parse(String(init.body)) })
    }
    if (url.includes('/view-preferences')) return json({ data: mine })
    return json({ data: { fields: [], labels: [] } })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const render = (defaults: object | null = null) =>
  mount(CardDefaultsSettings, {
    props: { slug: 'alpha', projectId: 'P1', defaults },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })

describe('CardDefaultsSettings — M6.10 (Figma 154:25786)', () => {
  it('saves a switch as the project default', async () => {
    const w = render()
    await flushPromises()
    expect(w.text()).toContain('Default for everyone in this project.')
    await w.get('[data-switch="subtasks"] input, [data-switch="subtasks"] [role="switch"]').trigger('click')
    const saved = w.emitted('save')?.[0]?.[0] as Record<string, unknown>
    expect(saved.subtasks).toBe(false)
    expect(saved.cover).toBe(true)
    expect(w.find('[data-testid="card-own-layout"]').exists()).toBe(false)
  })

  it('tells a person with their own layout, and resets it to the project default', async () => {
    mine = { group: 'section', card: { cover: false, assignee: true, due: true, priority: true, labels: true, subtasks: true, files: true, fields: [] } }
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="card-own-layout"]').text()).toContain('You use your own card layout')
    await w.get('[data-testid="card-defaults-reset"]').trigger('click')
    await flushPromises()
    expect((puts[0] as { card: unknown }).card).toBeNull()
    expect(w.find('[data-testid="card-own-layout"]').exists()).toBe(false)
  })
})
