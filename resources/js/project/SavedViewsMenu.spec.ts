import { afterEach, describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import SavedViewsMenu from './SavedViewsMenu.vue'
import ManageViewsDialog from './ManageViewsDialog.vue'
import SaveViewDialog from './SaveViewDialog.vue'
import type { SavedView } from './savedViews'

enableAutoUnmount(afterEach)
const global = { provide: { [I18N_KEY as symbol]: createI18n('en') } }
const view = (id: string, shared: boolean, name: string, can_edit = true): SavedView => ({
  id, project_id: 'P', name, view_type: 'list', config: {}, shared, mine: !shared, can_edit, position: 'a0', version: 1, created_at: null, updated_at: null,
})
const list = [view('A', false, 'My overdue'), view('B', false, 'Design review'), view('C', true, 'Sprint board'), view('D', true, 'Launch checklist')]

async function openMenu(props: Partial<InstanceType<typeof SavedViewsMenu>['$props']> = {}) {
  const w = mount(SavedViewsMenu, {
    attachTo: document.body,
    props: { views: list, meta: { can_save_personal: true, can_save_shared: true }, activeId: 'C', activeName: 'Sprint board', modified: false, canUpdate: true, loadFailed: false, guest: false, locale: 'en', ...props },
    global,
  })
  await w.get('[data-testid="saved-views-pill"]').trigger('click')
  await flushPromises()
  return w
}

describe('Views menu (Figma 168:26612)', () => {
  it('names the open view on the pill, checks it, groups personal and shared, and searches', async () => {
    const w = await openMenu()
    expect(w.get('[data-testid="saved-views-pill"]').text()).toBe('Sprint board')
    expect(w.findAll('.sv-group').map((g) => g.text())).toEqual(['Personal', 'Shared with project'])
    expect(w.get('[aria-current="true"]').text()).toBe('Sprint board')
    // Clean: Update is there but disabled, with "No changes".
    const update = w.get('[data-testid="saved-views-update"]')
    expect(update.attributes('disabled')).toBeDefined()
    expect(update.text()).toContain('No changes')

    await w.get('[data-testid="saved-views-search"] input, input[data-testid="saved-views-search"]').setValue('review')
    expect(w.findAll('[data-testid="saved-view-item"]').map((i) => i.text())).toEqual(['Design review'])
    await w.get('input').trigger('keydown', { key: 'Enter' })
    expect(w.emitted('select')).toEqual([['B']])
  })

  it('offers the default view back, and Update once the view is modified', async () => {
    const w = await openMenu({ modified: true })
    expect(w.get('[data-testid="saved-views-update"]').attributes('disabled')).toBeUndefined()
    await w.get('[data-testid="saved-view-default"]').trigger('click')
    expect(w.emitted('select')).toEqual([[null]])
  })

  it('a guest sees the shared views read-only: no save or manage entries, the lock note', async () => {
    const w = await openMenu({ views: [list[2]!, list[3]!], meta: { can_save_personal: false, can_save_shared: false }, guest: true, canUpdate: false })
    expect(w.find('[data-testid="saved-views-save-as"]').exists()).toBe(false)
    expect(w.find('[data-testid="saved-views-manage"]').exists()).toBe(false)
    expect(w.get('[data-testid="saved-views-readonly"]').text()).toBe('Guests can use shared views but cannot save or change them.')
  })

  it('shows skeleton rows while loading and the empty state with “Save current view”', async () => {
    const loading = await openMenu({ views: null, activeId: null, activeName: null })
    expect(loading.findAll('[data-testid="saved-views-loading"]')).toHaveLength(3)
    loading.unmount()
    const empty = await openMenu({ views: [], activeId: null, activeName: null })
    expect(empty.get('[data-testid="saved-views-pill"]').text()).toBe('Default')
    await empty.get('[data-testid="saved-views-save-current"]').trigger('click')
    expect(empty.emitted('saveAs')).toHaveLength(1)
  })
})

describe('Manage views (Figma 168:26899)', () => {
  const mountDialog = () => mount(ManageViewsDialog, { attachTo: document.body, props: { open: true, views: list }, global })

  it('lists shared views first, moves with ↑ / ↓ inside the group only, renames on Enter, deletes', async () => {
    const w = mountDialog()
    await nextTick()
    const rows = () => [...document.querySelectorAll('[data-testid="manage-view-row"]')].map((r) => r.querySelector('.mv__name')?.textContent)
    expect(rows()).toEqual(['Sprint board', 'Launch checklist', 'My overdue', 'Design review'])
    const handle = (id: string) => document.querySelector<HTMLElement>(`[data-sv-handle="${id}"]`)!
    handle('B').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }))
    handle('A').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true })) // the top of its group: no move
    expect(w.emitted('move')).toEqual([['B', { before_id: 'A' }]])

    ;(document.querySelectorAll<HTMLElement>('[data-testid="manage-view-rename"]')[2]!).click()
    await nextTick()
    const input = document.querySelector<HTMLInputElement>('[data-testid="manage-view-input"]')!
    input.value = '  Overdue · mine  '
    input.dispatchEvent(new Event('input'))
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    expect(w.emitted('rename')).toEqual([['A', 'Overdue · mine']])

    ;(document.querySelectorAll<HTMLElement>('[data-testid="manage-view-delete"]')[0]!).click()
    expect(w.emitted('remove')).toEqual([['C']])
  })

  it('Esc cancels a rename', async () => {
    const w = mountDialog()
    await nextTick()
    ;(document.querySelectorAll<HTMLElement>('[data-testid="manage-view-rename"]')[0]!).click()
    await nextTick()
    const input = document.querySelector<HTMLInputElement>('[data-testid="manage-view-input"]')!
    input.value = 'Other'
    input.dispatchEvent(new Event('input'))
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await nextTick()
    expect(w.emitted('rename')).toBeUndefined()
    expect(document.querySelector('[data-testid="manage-view-input"]')).toBeNull()
  })
})

describe('Save as view (Figma 168:26710, 168:26754)', () => {
  it('needs a name of 1–60 characters and locks sharing for a non-editor', async () => {
    const w = mount(SaveViewDialog, { attachTo: document.body, props: { open: true, initialName: '', canShare: false, summary: 'List · No filters' }, global })
    await nextTick()
    const submit = document.querySelector<HTMLButtonElement>('[data-testid="save-view-submit"]')!
    expect(submit.disabled).toBe(true)
    expect(document.querySelector('[data-testid="save-view-lock"]')?.textContent).toContain('Only project editors can create shared views.')
    const input = document.querySelector<HTMLInputElement>('[data-testid="save-view-name"]')!
    input.value = 'x'.repeat(61)
    input.dispatchEvent(new Event('input'))
    input.dispatchEvent(new Event('blur'))
    await nextTick()
    expect(document.querySelector('[data-testid="save-view-error"]')?.textContent).toContain('Enter a name (1–60 characters).')
    input.value = 'Overdue · design'
    input.dispatchEvent(new Event('input'))
    await nextTick()
    expect(document.querySelector('[data-testid="save-view-count"], #save-view-count')?.textContent).toBe('16 / 60')
    ;(document.querySelector<HTMLButtonElement>('[data-testid="save-view-submit"]')!).click()
    expect(w.emitted('save')).toEqual([['Overdue · design', false]])
  })
})
