import { afterEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'

/*
 * M6.13 (H42, owner 2026-12-01): ventSSO owns the language and the time zone. When they come from
 * there, the Appearance tab shows them locked, marked as ventSSO's, with the "Edit in ventSSO" link;
 * otherwise they are the person's own and can be changed here.
 */
const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }))
vi.mock('@inertiajs/vue3', async (original) => ({ ...(await original<typeof import('@inertiajs/vue3')>()), usePage: () => page }))

const AppearanceTab = (await import('./AppearanceTab.vue')).default
enableAutoUnmount(afterEach)

function render(sso: { locale: boolean; timezone: boolean } | undefined) {
  page.props = reactive({ locale: 'en', ssoBase: 'https://sso.example/', preferences: { timezone: 'Europe/Budapest', weekStart: null, ...(sso ? { sso } : {}) } })
  return mount(AppearanceTab, { props: { workspace: { id: 'A', slug: 'alpha', name: 'Alpha', role: 'owner' } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })
}

describe('settings · appearance — language and time zone from ventSSO (M6.13)', () => {
  it('locks both and links to ventSSO when they come from there', () => {
    const w = render({ locale: true, timezone: true })
    expect(w.get('[data-testid="appearance-language"]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-testid="appearance-timezone"]').attributes('disabled')).toBeDefined()
    const hint = w.get('[data-testid="appearance-timezone-sso"]')
    expect(hint.text()).toContain('From your Venture account (ventSSO).')
    expect(hint.get('a').attributes('href')).toMatch(/^https:\/\/sso\.example\/account\/profile\?return_to=/)
  })

  it('leaves them editable while ventSSO gives none (the local value is the fallback)', () => {
    const w = render(undefined)
    expect(w.get('[data-testid="appearance-language"]').attributes('disabled')).toBeUndefined()
    expect(w.get('[data-testid="appearance-timezone"]').attributes('disabled')).toBeUndefined()
    expect(w.find('[data-testid="appearance-language-sso"]').exists()).toBe(false)
  })

  it('locks only what comes from ventSSO', () => {
    const w = render({ locale: false, timezone: true })
    expect(w.get('[data-testid="appearance-language"]').attributes('disabled')).toBeUndefined()
    expect(w.find('[data-testid="appearance-timezone-sso"]').exists()).toBe(true)
  })
})
