import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'

const post = vi.fn()
vi.mock('@inertiajs/vue3', async (original) => {
  const vue = await import('vue')
  return {
    ...(await original<typeof import('@inertiajs/vue3')>()),
    router: { visit: vi.fn(), post: (...a: unknown[]) => post(...a) },
    usePage: () => ({ props: { shell: { user: { sub: 'me', name: 'Kata' } } } }),
    Head: vue.defineComponent({ setup: () => () => null }),
    Link: vue.defineComponent({
      props: { href: { type: String, required: true } },
      setup: (props, { slots, attrs }) => () => vue.h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
  }
})

const Welcome = (await import('./Welcome.vue')).default
const Accept = (await import('./Accept.vue')).default
const Join = (await import('./Join.vue')).default
const SignInFailed = (await import('../Auth/SignInFailed.vue')).default
enableAutoUnmount(afterEach)

/*
 * M8.0 (invited onboarding): the signed-out invitee's page, the "confirm your address" and "another
 * account" ways out on the accept and join pages, and the friendly page after a cancelled sign-in.
 */
const global = { provide: { [I18N_KEY as symbol]: createI18n('en') } }
const invitation = {
  id: 'I1', for_me: false, state: 'pending', workspace: { name: 'Alpha', slug: 'alpha' }, role: 'member',
  invited_by: { sub: 'anna', name: 'Anna' }, expires_at: new Date(Date.now() + 3 * 86400000).toISOString(),
}

beforeEach(() => {
  post.mockReset()
  useToast().clear()
})
afterEach(() => vi.unstubAllGlobals())

describe('the signed-out invite page — M8.0', () => {
  it('says who invited them where and to which address, and signs in with that address', () => {
    const w = mount(Welcome, {
      props: { kind: 'invitation', valid: true, workspace: 'Alpha', invitedBy: 'Anna', email: 'ka•••@example.test', signInUrl: '/auth/redirect?login_hint=kata%40example.test' },
      global,
    })
    expect(w.text()).toContain('Join Alpha')
    expect(w.text()).toContain('Anna invited you to join Alpha on ventTask.')
    expect(w.text()).toContain('The invitation was sent to ka•••@example.test.')
    const button = w.get('[data-testid="invite-sign-in"]')
    expect(button.element.tagName).toBe('A')
    expect(button.attributes('href')).toBe('/auth/redirect?login_hint=kata%40example.test')
    expect(button.text()).toBe('Sign in or create your account')
  })

  it('names only the workspace for an invite link', () => {
    const w = mount(Welcome, { props: { kind: 'link', valid: true, workspace: 'Alpha', invitedBy: null, email: null, signInUrl: '/auth/redirect' }, global })
    expect(w.text()).toContain('You were invited to join Alpha on ventTask.')
    expect(w.find('[data-testid="invite-address"]').exists()).toBe(false)
    expect(w.get('[data-testid="invite-sign-in"]').attributes('href')).toBe('/auth/redirect')
  })

  it('says nothing about a link that does not work, and still offers to sign in', () => {
    const w = mount(Welcome, { props: { kind: 'invitation', valid: false, workspace: null, invitedBy: null, email: null, signInUrl: '/auth/redirect' }, global })
    expect(w.text()).toContain("This link can't be used")
    expect(w.text()).not.toContain('Alpha')
    expect(w.get('[data-testid="invite-sign-in"]').text()).toBe('Sign in')
  })
})

describe('the accept page ways out — M8.0', () => {
  it('asks an unconfirmed address to confirm and sign in again — not "another account"', async () => {
    const w = mount(Accept, { props: { invitation, emailUnverified: true, signInAgainUrl: '/invite/T/sign-in-again' }, global })
    expect(w.text()).toContain('Confirm your e-mail address, then sign in again')
    expect(w.text()).not.toContain('another account')
    await w.get('[data-testid="invite-sign-in-again"]').trigger('click')
    expect(post).toHaveBeenCalledWith('/invite/T/sign-in-again', { prompt: 'login' }, expect.any(Object))
  })

  it('offers another account when the invitation is for someone else', async () => {
    const w = mount(Accept, { props: { invitation, emailUnverified: false, signInAgainUrl: '/invite/T/sign-in-again' }, global })
    expect(w.text()).toContain('This invitation is for another account')
    expect(w.text()).not.toContain('Alpha')
    await w.get('[data-testid="invite-switch-account"]').trigger('click')
    expect(post).toHaveBeenCalledWith('/invite/T/sign-in-again', { prompt: 'select_account' }, expect.any(Object))
  })

  it('says so with an error toast when signing in again fails — never silently', async () => {
    post.mockImplementation((_url: string, _data: unknown, options: { onNetworkError: () => void }) => options.onNetworkError())
    const w = mount(Accept, { props: { invitation, emailUnverified: false, signInAgainUrl: '/invite/T/sign-in-again' }, global })
    await w.get('[data-testid="invite-switch-account"]').trigger('click')
    expect(useToast().toasts.map((t) => t.title)).toContain('Something went wrong. Try again.')
    expect(w.get('[data-testid="invite-switch-account"]').attributes('disabled')).toBeUndefined()
  })

  it('tells "not added yet" without jargon when accepting is not confirmed', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ message: 'x', errors: {}, code: 'membership_not_confirmed' }), { status: 409 })))
    const w = mount(Accept, { props: { invitation: { ...invitation, for_me: true }, emailUnverified: false, signInAgainUrl: null }, global })
    await w.findAll('button')[0].trigger('click')
    await flushPromises()
    const titles = useToast().toasts.map((t) => t.title)
    expect(titles).toContain('Your account has not been added yet. Try again in a moment.')
    expect(titles.join(' ')).not.toContain('ventSSO')
  })
})

describe('the join page ways out — M8.0', () => {
  it('offers another account after a refusal for another domain', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ message: 'x', errors: {}, code: 'invite_link_domain' }), { status: 403 })))
    const w = mount(Join, { props: { token: 'J'.repeat(32), workspace: { name: 'Alpha', slug: 'alpha' }, emailUnverified: false }, global })
    await w.get('button').trigger('click')
    await flushPromises()
    await w.get('[data-testid="invite-switch-account"]').trigger('click')
    expect(post).toHaveBeenCalledWith(`/join/${'J'.repeat(32)}/sign-in-again`, { prompt: 'select_account' }, expect.any(Object))
  })

  it('asks an unconfirmed address to confirm first', async () => {
    const w = mount(Join, { props: { token: 'J'.repeat(32), workspace: { name: 'Alpha', slug: 'alpha' }, emailUnverified: true }, global })
    expect(w.text()).toContain('Confirm your e-mail address, then sign in again')
    await w.get('[data-testid="invite-sign-in-again"]').trigger('click')
    expect(post).toHaveBeenCalledWith(`/join/${'J'.repeat(32)}/sign-in-again`, { prompt: 'login' }, expect.any(Object))
  })
})

describe('a cancelled sign-in — M8.0', () => {
  it('says so and tries again with the same hint', async () => {
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const w = mount(SignInFailed, { props: { reason: 'denied', retryUrl: '/auth/redirect?login_hint=kata%40example.test' }, global })
    expect(w.text()).toContain('Sign-in was cancelled')
    await w.get('[data-testid="sign-in-retry"]').trigger('click')
    expect(assign).toHaveBeenCalledWith('/auth/redirect?login_hint=kata%40example.test')
  })

  it('tells a sign-in that went stale apart', () => {
    const w = mount(SignInFailed, { props: { reason: 'expired', retryUrl: '/auth/redirect' }, global })
    expect(w.text()).toContain('Sign-in did not finish')
  })
})
