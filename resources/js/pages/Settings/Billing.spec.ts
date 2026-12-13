import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import Billing from './Billing.vue'

vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({ props: { shell: { user: { sub: 'sub-ada', name: 'Ada' }, workspaces: [{ id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }] } } }),
  Head: (await import('vue')).defineComponent({ setup: () => () => null }),
}))

/*
 * M5.1 (spec 16): Settings · Billing — the plan as ventPay last said it, the hosted checkout per plan
 * (with an Idempotency-Key, off to ventPay's address), the card page, and no price anywhere in ventTask.
 */
type Overview = Record<string, unknown>
let overview: Overview
let calls: [string, string, unknown, Record<string, string>][]
let answer: { status: number; body: unknown }
const assign = vi.fn()

enableAutoUnmount(afterEach)
beforeEach(async () => {
  overview = {
    connected: true, plan: null, status: null, access: null, valid_until: null, cancel_at_period_end: false, subscription_state: null,
    has_account: false, synced_at: null, stale: false, plans: [{ key: 'team', available: true }, { key: 'business', available: false }], currencies: ['HUF', 'EUR', 'USD'],
  }
  calls = []
  answer = { status: 201, body: { data: { url: 'https://checkout.stripe.test/c/pay_1' } } }
  await loadNamespace('billing')
  assign.mockReset()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const method = init.method ?? 'GET'
    calls.push([method, url, init.body ? JSON.parse(String(init.body)) : null, (init.headers ?? {}) as Record<string, string>])
    if (method === 'GET') return new Response(JSON.stringify({ data: overview }))
    return new Response(JSON.stringify(answer.body), { status: answer.status })
  }))
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

const goes = () => vi.stubGlobal('location', { ...window.location, search: '', assign })
const render = () => mount(Billing, { props: { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('Settings · Billing — M5.1', () => {
  it('starts the hosted checkout for the chosen plan and currency, then goes to ventPay\'s address', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="billing-current"]').text()).toContain('Current plan: Free')
    expect(w.text()).not.toMatch(/[€$]|Ft\b/)
    expect(w.get('[data-testid="billing-checkout-business"]').attributes('disabled')).toBeDefined()
    goes()
    await w.get('[data-testid="billing-checkout-team"]').trigger('click')
    await flushPromises()
    const post = calls.find(([m]) => m === 'POST')!
    expect(post[1]).toBe('/api/v1/w/alpha/billing/checkout')
    expect(post[2]).toEqual({ plan: 'team', currency: 'EUR' })
    expect(post[3]['Idempotency-Key']).toMatch(/^[0-9a-f-]{36}$/)
    expect(assign).toHaveBeenCalledWith('https://checkout.stripe.test/c/pay_1')
  })

  it('shows the plan ventPay confirmed, and opens the card page', async () => {
    overview = { ...overview, plan: 'team', access: 'full', valid_until: '2027-12-13T00:00:00Z', has_account: true, subscription_state: 'active' }
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="billing-current"]').text()).toContain('Current plan: Team')
    expect(w.get('[data-testid="billing-access"]').text()).toBe('Active')
    expect(w.find('[data-testid="billing-choose"]').exists()).toBe(false)
    answer = { status: 201, body: { data: { url: 'https://billing.stripe.test/p/1' } } }
    goes()
    await w.get('[data-testid="billing-portal"]').trigger('click')
    await flushPromises()
    expect(calls.find(([m]) => m === 'POST')?.[1]).toBe('/api/v1/w/alpha/billing/portal')
    expect(assign).toHaveBeenCalledWith('https://billing.stripe.test/p/1')
  })

  it('says plainly when billing is not connected, and toasts a refusal without leaving the page', async () => {
    overview = { ...overview, connected: false, plans: [{ key: 'team', available: false }, { key: 'business', available: false }] }
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="billing-not-connected"]').text()).toContain('not connected yet')
    overview = { ...overview, connected: true, plans: [{ key: 'team', available: true }] }
    const again = render()
    await flushPromises()
    answer = { status: 409, body: { message: 'x', errors: {}, code: 'subscription_exists' } }
    goes()
    await again.get('[data-testid="billing-checkout-team"]').trigger('click')
    await flushPromises()
    expect(assign).not.toHaveBeenCalled()
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'This workspace already has a subscription.' })
  })
})
