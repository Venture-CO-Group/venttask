import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import { SHORTCUTS, keycaps } from '@/composables/useHotkeys'
import ShortcutSheet from './ShortcutSheet.vue'

/* M6.1 U1 (Figma 137:17730 + dev note): the ? sheet is generated from the one registry. */
enableAutoUnmount(afterEach)
beforeEach(() => vi.spyOn(navigator, 'platform', 'get').mockReturnValue('Linux x86_64'))
afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

function render(locale = 'en') {
  return mount(ShortcutSheet, { attachTo: document.body, props: { open: true }, global: { provide: { [I18N_KEY as symbol]: createI18n(locale) } } })
}
const rows = () => [...document.querySelectorAll<HTMLElement>('[data-shortcut]')].map((r) => r.dataset.shortcut)

describe('the shortcut sheet — M6.1 U1', () => {
  it('lists every registered shortcut, once — a new shortcut cannot ship without appearing here', async () => {
    render()
    await flushPromises()
    expect(rows().sort()).toEqual(SHORTCUTS.map((s) => s.id).sort())
    expect(document.querySelectorAll('.ks__heading')).toHaveLength(4)
  })

  it('shows Ctrl / Alt / Shift off a Mac, ⌘ ⌥ ⇧ on one', async () => {
    render()
    await flushPromises()
    const search = document.querySelector('[data-shortcut="search"]')!
    expect([...search.querySelectorAll('kbd')].map((k) => k.textContent)).toEqual(['Ctrl', 'K'])
    expect(keycaps('alt+arrowup', false)).toEqual(['Alt', '↑'])
    expect(keycaps('shift+f10', false)).toEqual(['Shift', 'F10'])
    expect(keycaps('alt+arrowup', true)).toEqual(['⌥', '↑'])
  })

  it('filters rows as I type and says so when nothing matches', async () => {
    render()
    await flushPromises()
    const input = document.querySelector<HTMLInputElement>('[data-testid="shortcut-search"]')!
    expect(document.activeElement).toBe(input)
    input.value = 'inbox'
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    expect(rows()).toEqual(['goInbox'])
    input.value = 'zzzz'
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    expect(rows()).toEqual([])
    expect(document.body.textContent).toContain('No shortcut matches your search.')
  })

  it('speaks every language (German row labels from the same registry)', async () => {
    render('de')
    await flushPromises()
    expect([...document.querySelectorAll('.ks__heading')].map((h) => h.textContent)).toContain('Aufgaben')
    expect(document.querySelector('.ks__title')?.textContent).toBe('Tastenkürzel')
  })
})
