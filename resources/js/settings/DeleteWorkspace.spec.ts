import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import type { WorkspaceItem } from '@/shell'
import { nameMatches } from './deletion'

const visit = vi.fn()
vi.mock('@inertiajs/vue3', async (original) => {
  const vue = await import('vue')
  return {
    ...(await original<typeof import('@inertiajs/vue3')>()),
    router: { visit: (...a: unknown[]) => visit(...a) },
    usePage: () => ({ props: { shell: null } }),
    Head: vue.defineComponent({ setup: () => () => null }),
    Link: vue.defineComponent({
      props: { href: { type: String, required: true } },
      setup: (props, { slots, attrs }) => () => vue.h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
  }
})
// The page's frame is tested elsewhere; here only what is inside it.
vi.mock('@/layouts/AppShell.vue', () => ({ default: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }) }))

const DeleteWorkspaceDialog = (await import('./DeleteWorkspaceDialog.vue')).default
const General = (await import('@/pages/Settings/General.vue')).default
enableAutoUnmount(afterEach)

/*
 * M6.12 (spec 5.1, Figma 116:8766 Danger zone): only the owner sees "Delete workspace…"; the confirm
 * dialog (rule 4) says what happens, stays disabled until the exact name is typed, and on success
 * leads to Deleted workspaces; a refusal keeps the dialog with an error toast (no silent failure).
 */
const owner: WorkspaceItem = { id: 'A', slug: 'alpha', name: 'Venture Co Group', role: 'owner' }
let calls: { method: string; url: string; body: Record<string, unknown> | null; headers: Record<string, string> }[]
let status = 200

beforeEach(() => {
  calls = []
  status = 200
  visit.mockReset()
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push({ method: init.method ?? 'GET', url, body: init.body ? JSON.parse(String(init.body)) : null, headers: (init.headers ?? {}) as Record<string, string> })
    if (status !== 200) return new Response(JSON.stringify({ message: 'no', errors: {}, code: status === 422 ? 'workspace_name_mismatch' : 'server_error' }), { status })
    return new Response(JSON.stringify({ data: { purge_after: '2026-12-31T10:00:00Z', redirect: '/me/deleted-workspaces' } }))
  }))
})
afterEach(() => vi.unstubAllGlobals())

const i18n = { provide: { [I18N_KEY as symbol]: createI18n('en') } }
const q = <T extends HTMLElement = HTMLElement>(sel: string) => document.querySelector<T>(sel)
const openDialog = async () => {
  const w = mount(DeleteWorkspaceDialog, { attachTo: document.body, props: { open: true, workspace: owner, days: 30 }, global: i18n })
  await flushPromises()
  return w
}
const type = async (value: string) => {
  const input = q<HTMLInputElement>('[data-testid="delete-workspace-name"] input, input[data-testid="delete-workspace-name"]')!
  input.value = value
  input.dispatchEvent(new Event('input'))
  await flushPromises()
}
const submit = () => q<HTMLButtonElement>('[data-testid="delete-workspace-submit"]')!

describe('deleting a workspace — M6.12', () => {
  it('compares the typed name exactly (spaces around it aside)', () => {
    expect(nameMatches(' Venture Co Group ', 'Venture Co Group')).toBe(true)
    expect(nameMatches('venture co group', 'Venture Co Group')).toBe(false)
    expect(nameMatches('', '')).toBe(false)
  })

  it('says in plain words what happens and keeps Delete off until the exact name is typed', async () => {
    await openDialog()
    const text = q('[data-testid="delete-workspace-dialog"]')!.textContent ?? ''
    expect(text).toContain('loses access right away')
    expect(text).toContain('For 30 days you can still download a full export or restore it')
    expect(text).toContain('After 30 days everything in it, files included, is erased for good.')
    expect(text).toContain('Type Venture Co Group to confirm')
    expect(submit().disabled).toBe(true)
    await type('Venture Co')
    expect(submit().disabled).toBe(true)
    await type('Venture Co Group')
    expect(submit().disabled).toBe(false)
  })

  it('deletes with an Idempotency-Key and leads to Deleted workspaces', async () => {
    await openDialog()
    await type('Venture Co Group')
    submit().click()
    await flushPromises()
    expect(calls).toHaveLength(1)
    expect(calls[0]).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/deletion', body: { name: 'Venture Co Group' } })
    expect(calls[0]!.headers['Idempotency-Key']).toBeTruthy()
    expect(visit).toHaveBeenCalledWith('/me/deleted-workspaces')
  })

  it('stays open with an error toast when the server refuses', async () => {
    status = 422
    await openDialog()
    await type('Venture Co Group')
    submit().click()
    await flushPromises()
    expect(visit).not.toHaveBeenCalled()
    expect(useToast().toasts.map((x) => x.title)).toContain('The workspace could not be deleted.')
    expect(q('[data-testid="delete-workspace-dialog"]')!.textContent).toContain('The name does not match.')
    expect(submit().disabled).toBe(false)
  })
})

describe('Settings · General — the Danger zone (Figma 116:8766)', () => {
  const page = (role: WorkspaceItem['role']) => mount(General, { attachTo: document.body, props: { workspace: { ...owner, role }, retentionDays: 30 }, global: i18n })

  it('shows the Danger zone to the owner only', async () => {
    const w = page('owner')
    await flushPromises()
    expect(w.find('[data-testid="danger-zone"]').text()).toContain('Owner only. 30-day export window, then everything is erased from storage too.')
    for (const role of ['admin', 'member'] as const) {
      const other = page(role)
      await flushPromises()
      expect(other.find('[data-testid="danger-zone"]').exists()).toBe(false)
      expect(other.text()).toContain('These settings apply to everyone in Venture Co Group.')
    }
  })

  it('opens the confirmation dialog from "Delete workspace…"', async () => {
    const w = page('owner')
    await flushPromises()
    await w.get('[data-testid="delete-workspace"]').trigger('click')
    await flushPromises()
    expect(q('[data-testid="delete-workspace-dialog"]')).not.toBeNull()
  })
})
