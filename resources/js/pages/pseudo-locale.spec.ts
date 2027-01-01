import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, type Component } from 'vue'
import { I18N_KEY, createI18n } from '../i18n'
const titles = vi.hoisted((): string[] => [])

vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  // The shell reads the shared `shell` prop; its user content is listed in userContent below.
  usePage: () => ({ props: { shell: { user: { sub: 'sub-ada', name: 'Ada' }, workspaces: [{ id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }] } } }),
  // <Head> needs a running Inertia app: record its title so it is checked like any other text.
  Head: (await import('vue')).defineComponent({
    props: { title: { type: String, default: '' } },
    setup: (props) => () => {
      titles.push(props.title)
      return null
    },
  }),
}))

const modules = import.meta.glob<{ default: Component }>('./**/*.vue', { eager: true })

/**
 * Pseudo-localisation crawl at component level: with ?locale=xx every visible string must come
 * out pseudo-localised. A string that is not wrapped in ⟦…⟧ did not come from a message key.
 * (The browser crawl with Playwright needs a signed-in session — blocked by HUMAN-QUEUE H2.)
 */
/** Props per page. A new page without an entry here fails the suite, so none escapes the crawl. */
const fixtures: Record<string, Record<string, unknown>> = {
  MyDay: { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Workspace/Create': {},
  // M6.3 N8, N9: the workspace-level Workload and Dashboard (their data loads after mount).
  'Workspace/Workload': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Workspace/Dashboard': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  // M6.4 U7: focus mode (today's tasks load after mount).
  Focus: { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }, session: { phase: 'focus', round: 2, running: true, left_seconds: 1082, at: '2026-11-30T14:45:00Z', task_id: null }, now: '2026-11-30T14:45:00Z' },
  Inbox: { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Settings/Personal': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }, tab: 'shortcuts' },
  'Settings/Members': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Settings/Labels': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Settings/Trash': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Settings/Integrations': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Settings/Webhooks': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Settings/Billing': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Settings/Ai': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Settings/ApiKeys': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  // M6.12: Settings · General with the owner's Danger zone, and the owner's deleted workspaces.
  'Settings/General': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }, retentionDays: 30 },
  'Workspace/Deleted': { deleted: [{ id: '01K', slug: 'alpha', name: 'Alpha', deleted_at: '2026-12-01T10:00:00Z', purge_after: '2026-12-31T10:00:00Z' }], retentionDays: 30, maxFree: 3 },
  'Settings/ImportExport': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Onboarding/Welcome': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Errors/Status': { status: 500, reference: '01J' },
  'Auth/SignedOut': { cookieSettings: true },
  // M8.0: a cancelled sign-in, and the signed-out invitee's page.
  'Auth/SignInFailed': { reason: 'denied', retryUrl: '/auth/redirect' },
  'Invite/Welcome': { kind: 'invitation', valid: true, workspace: 'Alpha', invitedBy: 'Kata', email: 'ka•••@example.test', signInUrl: '/auth/redirect' },
  'Project/Index': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } },
  'Import/Wizard': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }, runId: null, asanaAvailable: true, mondayAvailable: true },
  'Invite/Accept': {
    invitation: { id: '01I', for_me: true, state: 'pending', workspace: { name: 'Alpha', slug: 'alpha' }, role: 'member', invited_by: { sub: 's', name: 'Kata' }, expires_at: '2099-01-01T00:00:00Z' },
  },
  'Project/Settings': {
    workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' },
    project: { id: '01P', name: 'Alpha', description: null, color: null, icon: null, visibility: 'workspace', default_view: 'list', member_default_role: 'editor', archived: false, role: 'admin', version: 1 },
  },
  'Invite/Join': { token: 'x', workspace: { name: 'Alpha', slug: 'alpha' } },
  // M6.10 extra 4: the printable project (its words load with the projectops namespace).
  // M7.8: a project's automations (the list loads after mount).
  'Project/Automations': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }, project: { id: '01P', name: 'Alpha' }, canManage: true },
  'Project/Print': { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' }, project: { id: '01P', name: 'Alpha' }, tasks: [] },
  'Project/Show': {
    workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' },
    project: { id: '01P', name: 'Alpha', color: null, icon: null, visibility: 'workspace', default_view: 'list', archived: false, role: 'admin', version: 1 },
    view: 'list',
  },
}

const pages: [string, Component, Record<string, unknown>][] = Object.entries(modules).map(([path, module]) => {
  const name = path.replace(/^\.\//, '').replace(/\.vue$/, '')
  return [name, module.default, fixtures[name]]
})

const userContent = ['Ada', 'Alpha']
// Avatars and workspace marks show the first letter of a name: user content too.
const initials = userContent.map((c) => c[0]!)

function visibleStrings(root: Element): string[] {
  const strings: string[] = []
  const walker = root.ownerDocument.createTreeWalker(root, 4 /* NodeFilter.SHOW_TEXT */)
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    // Key caps (⌘ / Ctrl / Shift / W) are key names, not messages; VtKbd is hidden from AT here.
    if (node.parentElement?.closest('.vt-kbd')) continue
    const text = node.textContent?.trim() ?? ''
    if (/\p{L}/u.test(text)) strings.push(text)
  }
  for (const el of root.querySelectorAll('[placeholder],[title],[aria-label],[alt]')) {
    for (const attr of ['placeholder', 'title', 'aria-label', 'alt']) {
      const value = el.getAttribute(attr)
      if (value && /\p{L}/u.test(value)) strings.push(value)
    }
  }
  return strings
}

describe('pseudo-localisation (?locale=xx)', () => {
  it.each(pages)('%s shows only pseudo-localised text', (name, page, props) => {
    expect(props, `add ${name} to the fixtures of this crawl`).toBeDefined()
    titles.length = 0
    const wrapper = mount(page, {
      props,
      global: {
        provide: { [I18N_KEY as symbol]: createI18n('xx') },
      },
      attachTo: document.body,
    })

    const offenders = [...visibleStrings(wrapper.element.parentElement ?? wrapper.element), ...titles]
      .map((s) => userContent.reduce((acc, c) => acc.replaceAll(c, ''), s).trim())
      .filter((s) => !initials.includes(s))
      .filter((s) => /\p{L}/u.test(s) && !(s.includes('⟦') && s.includes('⟧')))

    expect(offenders).toEqual([])
    wrapper.unmount()
  })

  it('needs a real page to fail on: a literal string is reported', () => {
    const Literal = defineComponent({ render: () => h('p', 'Hard-coded') })
    const wrapper = mount(Literal, { attachTo: document.body })
    expect(visibleStrings(wrapper.element.parentElement ?? wrapper.element)).toContain('Hard-coded')
    wrapper.unmount()
  })
})
