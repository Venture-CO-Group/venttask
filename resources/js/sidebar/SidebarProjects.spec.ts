import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { useContextMenu } from '@/composables/useContextMenu'
import type { SidebarProject, SidebarState } from '@/shell'

const reload = vi.fn()
const visit = vi.fn()
vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  router: { reload: (...a: unknown[]) => reload(...a), visit: (...a: unknown[]) => visit(...a) },
}))
const SidebarProjects = (await import('./SidebarProjects.vue')).default
const ContextMenu = (await import('@/components/ContextMenu.vue')).default
// The picker and the folder dialog load on first use: warm them (and the picker's messages) once.
await Promise.all([import('@/projects/mark/FloatingIconPicker.vue'), import('./FolderDialog.vue'), loadNamespace('iconpicker'), loadNamespace('folders')])
enableAutoUnmount(afterEach)

/* M6.1 N3, N4, U6 (Figma 136:17418 + dev notes): favourites, folders, icons, the project menu. */
const project = (id: string, name: string, extra: Partial<SidebarProject> = {}): SidebarProject => ({ id, name, color: 'pay', icon: null, folder_id: null, manage: true, open: 1, ...extra })
let calls: { method: string; url: string; body: unknown }[]
let fail: (url: string, method: string) => boolean

beforeEach(() => {
  useContextMenu().close()
  calls = []
  fail = () => false
  reload.mockReset()
  visit.mockReset()
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push({ method: init.method ?? 'GET', url, body: init.body ? JSON.parse(String(init.body)) : null })
    if (fail(url, init.method ?? 'GET')) return new Response(JSON.stringify({ message: 'no', errors: {}, code: 'forbidden' }), { status: 403 })
    if ((init.method ?? 'GET') === 'GET') return new Response(JSON.stringify({ data: { id: 'P1', version: 3 } }), { status: 200 })
    const body = init.body ? JSON.parse(String(init.body)) : null
    if ((url.endsWith('/folders') || url.includes('/folders/')) && body?.name && String(body.name).toLowerCase() === 'clients') {
      return new Response(JSON.stringify({ message: 'invalid', errors: { name: ['errors.folder_name_taken'] }, code: 'validation_failed' }), { status: 422 })
    }
    if (url.endsWith('/folders') && init.method === 'POST') return new Response(JSON.stringify({ data: { id: 'F9', name: body.name } }), { status: 201 })
    if (url.endsWith('/archive') || url.includes('/folders/')) return new Response(JSON.stringify({ undo_token: 'U1', data: {} }), { status: 200 })
    return new Response(null, { status: 204 })
  }))
})
afterEach(() => {
  vi.unstubAllGlobals()
})

function render(projects: SidebarProject[], state: Partial<SidebarState> = {}) {
  mount(ContextMenu, { attachTo: document.body, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })
  return mount(SidebarProjects, {
    attachTo: document.body,
    props: {
      workspace: { id: 'W1', slug: 'alpha', name: 'Alpha', role: 'owner' },
      projects,
      state: { favorites: [], folders: [], collapsed: [], can_manage_folders: true, ...state },
      isRail: false,
      canCreate: true,
      tip: () => {},
      hideTip: () => {},
    },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') }, stubs: { Link: RouterLinkStub } },
  })
}
const names = (selector: string) => [...document.querySelectorAll(`${selector} .sb__label`)].map((x) => x.textContent)
const menuLabels = () => [...document.querySelectorAll('[data-testid="context-menu"] [role^="menuitem"]')].map((x) => x.textContent?.trim())

describe('the sidebar projects — M6.1', () => {
  it('shows my favourites on top, folders with their projects, then the rest; an emoji replaces the dot', () => {
    render([project('P1', 'Website relaunch', { icon: '🚀' }), project('P2', 'Redrent', { folder_id: 'F1' }), project('P3', 'ventTask launch')], {
      favorites: ['P1'],
      folders: [{ id: 'F1', name: 'Clients' }],
    })
    expect(names('[data-testid="sidebar-favorites"]')).toEqual(['Website relaunch'])
    expect(names('[data-testid="sidebar-projects"]')).toEqual(['Clients', 'Redrent', 'Website relaunch', 'ventTask launch'])
    expect(document.querySelector('[data-fav-row="P1"] [data-mark="emoji"]')?.textContent).toBe('🚀')
    expect(document.querySelector('[data-project-row="P3"] [data-mark="dot"]')).not.toBeNull()
  })

  it('collapses a folder for me (saved), and puts it back with a toast when the server refuses', async () => {
    render([project('P2', 'Redrent', { folder_id: 'F1' })], { folders: [{ id: 'F1', name: 'Clients' }] })
    const folder = document.querySelector<HTMLButtonElement>('[data-testid="sidebar-folder"]')!
    folder.click()
    await flushPromises()
    expect(folder.getAttribute('aria-expanded')).toBe('false')
    expect(calls.at(-1)).toMatchObject({ method: 'PUT', url: '/api/v1/w/alpha/sidebar/preferences', body: { collapsed: ['F1'] } })

    fail = () => true
    folder.click()
    await flushPromises()
    expect(folder.getAttribute('aria-expanded')).toBe('false')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })

  it('reorders with Alt+↓ on a focused project (the keyboard twin of dragging)', async () => {
    render([project('P1', 'A'), project('P2', 'B'), project('P3', 'C')])
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', altKey: true, bubbles: true }))
    await flushPromises()
    expect(names('[data-testid="sidebar-projects"]')).toEqual(['B', 'A', 'C'])
    expect(calls.at(-1)).toMatchObject({ url: '/api/v1/w/alpha/sidebar/preferences', body: { project_order: ['P2', 'P1', 'P3'] } })
  })

  it('stars from the project menu; a refusal takes the star back', async () => {
    render([project('P1', 'Website relaunch')])
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true, clientX: 10, clientY: 10 }))
    await flushPromises()
    expect(menuLabels()).toEqual(['Add to favourites', 'Rename', 'Icon & colour', 'Save as template…', 'Move to folder', 'Copy link', 'Project settings', 'Archive'])
    document.querySelector<HTMLElement>('[data-testid="project-menu-favorite"]')!.click()
    await flushPromises()
    expect(names('[data-testid="sidebar-favorites"]')).toEqual(['Website relaunch'])
    expect(calls.at(-1)).toMatchObject({ method: 'PUT', url: '/api/v1/w/alpha/favorites/P1' })

    fail = () => true
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true, clientX: 10, clientY: 10 }))
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="project-menu-favorite"]')!.click()
    await flushPromises()
    expect(names('[data-testid="sidebar-favorites"]')).toEqual(['Website relaunch'])
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })

  it('offers a member only what they may do: no rename, icon, folder, settings or archive', async () => {
    render([project('P1', 'Shared', { manage: false })], { can_manage_folders: false })
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
    await flushPromises()
    // M6.5 T6: saving a template of one's own is for everyone but a guest.
    expect(menuLabels()).toEqual(['Add to favourites', 'Save as template…', 'Copy link'])
  })

  it('archives undoably from the menu', async () => {
    render([project('P1', 'Old')])
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="project-menu-archive"]')!.click()
    await flushPromises()
    expect(document.querySelector('[data-project-row="P1"]')).toBeNull()
    expect(calls.at(-1)).toMatchObject({ method: 'POST', url: '/api/v1/w/alpha/projects/P1/archive' })
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'undo', title: 'Old archived' })
  })

  it('moves a project into a folder with the version it read (If-Match)', async () => {
    render([project('P1', 'Redrent')], { folders: [{ id: 'F1', name: 'Clients' }] })
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
    await flushPromises()
    const folderItem = document.querySelector<HTMLElement>('[data-testid="project-menu-folder"]')!
    folderItem.click()
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="project-folder-F1"]')!.click()
    await flushPromises()
    expect(names('[data-folder-row="F1"]')).toEqual(['Clients', 'Redrent'])
    const patch = calls.find((c) => c.method === 'PATCH')!
    expect(patch).toMatchObject({ url: '/api/v1/w/alpha/projects/P1', body: { folder_id: 'F1' } })
  })

  it('"Icon & colour" opens the picker beside the row: a glyph and a colour are saved at once (Figma 152:25740)', async () => {
    render([project('P1', 'Website relaunch')])
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="project-menu-icon"]')!.click()
    await flushPromises()
    expect(document.querySelector('[data-testid="floating-icon-picker"]')).not.toBeNull()
    document.querySelector<HTMLElement>('[data-testid="icp-tab-icons"]')!.click()
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="icp-glyph-target"]')!.click()
    await flushPromises()
    expect(document.querySelector('[data-project-row="P1"] [data-mark="glyph"]')).not.toBeNull()
    expect(calls.filter((c) => c.method === 'PATCH').at(-1)).toMatchObject({ url: '/api/v1/w/alpha/projects/P1', body: { icon: 'target' } })
    document.querySelector<HTMLElement>('[data-testid="icp-colour-studio"]')!.click()
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH').at(-1)).toMatchObject({ body: { color: 'studio' } })
    document.querySelector('[data-testid="floating-icon-picker"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await flushPromises()
    expect(document.querySelector('[data-testid="floating-icon-picker"]')).toBeNull()
  })

  it('quick choices in a row are written one after the other, each with the version read just before', async () => {
    render([project('P1', 'Website relaunch')])
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="project-menu-icon"]')!.click()
    await flushPromises()
    calls = []
    document.querySelector<HTMLElement>('[data-testid="icp-emoji-trophy"]')!.click()
    document.querySelector<HTMLElement>('[data-testid="icp-colour-url"]')!.click()
    await flushPromises()
    expect(calls.map((c) => c.method)).toEqual(['GET', 'PATCH', 'GET', 'PATCH'])
  })

  it('a refused icon jumps back with an error toast', async () => {
    render([project('P1', 'Website relaunch', { icon: '🚀' })])
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="project-menu-icon"]')!.click()
    await flushPromises()
    fail = (_url, method) => method === 'PATCH'
    document.querySelector<HTMLElement>('[data-testid="icp-none"]')!.click()
    await flushPromises()
    expect(document.querySelector('[data-project-row="P1"] [data-mark="emoji"]')?.textContent).toBe('🚀')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })

  it('names a new folder in a dialog; a taken name shows under the field, then the project moves in (Figma 152:25801)', async () => {
    render([project('P1', 'Redrent')], { folders: [{ id: 'F1', name: 'Clients' }] })
    document.querySelector('[data-project-row="P1"]')!.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }))
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="project-menu-folder"]')!.click()
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="project-folder-new"]')!.click()
    await flushPromises()
    const dialog = document.querySelector('[data-testid="folder-dialog"]')!
    expect(dialog.closest('[role="dialog"]')?.textContent).toContain('New folder')
    expect(dialog.textContent).toContain('Visible to everyone; private projects inside stay private.')
    const input = document.querySelector<HTMLInputElement>('[data-testid="folder-name"]')!
    input.value = 'clients'
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="folder-save"]')!.click()
    await flushPromises()
    expect(document.querySelector('[data-testid="folder-dialog"]')?.textContent).toContain('A folder with this name exists')
    expect(useToast().toasts.filter((x) => x.variant === 'error')).toHaveLength(0)
    input.value = 'Partners'
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="folder-save"]')!.click()
    await flushPromises()
    expect(document.querySelector('[data-testid="folder-dialog"]')).toBeNull()
    expect(names('[data-folder-row="F9"]')).toEqual(['Partners', 'Redrent'])
    expect(calls.find((c) => c.method === 'PATCH')).toMatchObject({ url: '/api/v1/w/alpha/projects/P1', body: { folder_id: 'F9' } })
  })

  it('the folder ··· menu: Rename (dialog), New project in folder, Delete folder with Undo — projects move to "No folder"', async () => {
    const w = render([project('P1', 'Redrent', { folder_id: 'F1' }), project('P2', 'Grant', { folder_id: 'F1' })], { folders: [{ id: 'F1', name: 'Clients' }] })
    document.querySelector<HTMLElement>('[data-testid="sidebar-folder-more"]')!.click()
    await flushPromises()
    expect(menuLabels()).toEqual(['Rename', 'New project in folder', 'Delete folder'])
    document.querySelector<HTMLElement>('[data-testid="folder-menu-new-project"]')!.click()
    await flushPromises()
    expect(w.emitted('newProject')).toEqual([['F1']])

    document.querySelector<HTMLElement>('[data-testid="sidebar-folder-more"]')!.click()
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="folder-menu-rename"]')!.click()
    await flushPromises()
    const input = document.querySelector<HTMLInputElement>('[data-testid="folder-name"]')!
    expect(input.value).toBe('Clients')
    input.value = 'Key clients'
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="folder-save"]')!.click()
    await flushPromises()
    expect(names('[data-folder-row="F1"]')[0]).toBe('Key clients')
    expect(calls.find((c) => c.method === 'PATCH')).toMatchObject({ url: '/api/v1/w/alpha/folders/F1', body: { name: 'Key clients' } })

    document.querySelector<HTMLElement>('[data-testid="sidebar-folder-more"]')!.click()
    await flushPromises()
    document.querySelector<HTMLElement>('[data-testid="folder-menu-delete"]')!.click()
    await flushPromises()
    expect(document.querySelector('[data-folder-row="F1"]')).toBeNull()
    expect(names('[data-testid="sidebar-projects"]')).toEqual(['Redrent', 'Grant'])
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'undo', title: 'Folder “Key clients” deleted', description: '2 projects moved to “No folder”.' })
  })

  it('shows no folder ··· button to a member', () => {
    render([project('P1', 'Redrent', { folder_id: 'F1', manage: false })], { folders: [{ id: 'F1', name: 'Clients' }], can_manage_folders: false })
    expect(document.querySelector('[data-testid="sidebar-folder-more"]')).toBeNull()
  })
})
