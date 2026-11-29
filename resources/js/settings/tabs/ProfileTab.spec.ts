import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import ProfileTab from './ProfileTab.vue'

/*
 * M6.1 Settings · Profile (Figma 135:15751): saved on blur after 600 ms with If-Match; a ventSSO refusal
 * puts the field back with an error toast; a field ventSSO cannot write is read-only with a link.
 */
const profile = {
  name: 'Ada Lovelace', display_name: null, email: 'ada@example.test', photo_url: null, job_title: null, department: 'IT', bio: null, version: 3,
  writable: ['name', 'bio'], sso: { profile: 'https://sso.example/account/profile?return_to=x', security: 'https://sso.example/account/security?return_to=x', privacy: 'https://sso.example/account/privacy' },
}
let calls: [string, string, unknown, Record<string, string>][]
let answer: (method: string) => Response

enableAutoUnmount(afterEach)
beforeEach(() => {
  vi.useFakeTimers({ shouldAdvanceTime: true })
  calls = []
  answer = (method) => new Response(JSON.stringify({ data: method === 'GET' ? profile : { ...profile, name: 'Ada King', version: 4 } }), { status: 200 })
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push([init.method ?? 'GET', url, init.body ? JSON.parse(String(init.body)) : null, (init.headers ?? {}) as Record<string, string>])
    return answer(init.method ?? 'GET')
  }))
  useToast().clear()
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

const render = () => mount(ProfileTab, { props: { workspace: { id: 'A', slug: 'alpha', name: 'Alpha', role: 'owner' } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })

describe('settings · profile — M6.1', () => {
  it('saves a changed name on blur with If-Match, and says it went to ventSSO', async () => {
    const w = render()
    await flushPromises()
    const input = w.get('[data-field="name"] input')
    await input.setValue('Ada King')
    await input.trigger('focusout')
    await vi.advanceTimersByTimeAsync(600)
    await flushPromises()
    const patch = calls.find(([m]) => m === 'PATCH')!
    expect(patch[1]).toBe('/api/v1/me/profile')
    expect(patch[2]).toEqual({ name: 'Ada King' })
    expect(patch[3]['If-Match']).toBe('"3"')
    expect(w.text()).toContain('Saved to ventSSO')
  })

  it('puts the field back with an error toast when ventSSO refuses', async () => {
    const w = render()
    await flushPromises()
    answer = (method) => (method === 'GET' ? new Response(JSON.stringify({ data: profile })) : new Response(JSON.stringify({ message: 'x', code: 'identity_unavailable' }), { status: 502 }))
    const input = w.get('[data-field="name"] input')
    await input.setValue('Nope')
    await input.trigger('focusout')
    await vi.advanceTimersByTimeAsync(600)
    await flushPromises()
    expect((input.element as HTMLInputElement).value).toBe('Ada Lovelace')
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'ventSSO did not save the change. Try again.' })
  })

  it('shows what ventSSO cannot write read-only, with the way to edit it there', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-field="department"] input').attributes('disabled')).toBeDefined()
    expect(w.get('[data-field="department"] a').attributes('href')).toBe(profile.sso.profile)
    expect(w.get('[data-field="name"] input').attributes('disabled')).toBeUndefined()
  })
})
