import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { keycaps, SHORTCUT_GROUPS, SHORTCUTS } from '@/composables/useHotkeys'
import { installHistoryGate } from '@/historyGate'
import { openSettings, settingsModal, switchSettingsTab } from './modal'

/* M6.1: one shortcut registry (U1) — the settings tab and the ? sheet read it; the modal's URLs. */
const LOCALES = ['en', 'hu', 'de', 'ru', 'es']
const lookup = (catalog: Record<string, unknown>, key: string) => key.split('.').reduce<unknown>((node, part) => (node as Record<string, unknown> | undefined)?.[part], catalog)

describe('shortcut registry — M6.1', () => {
  it('lists every shortcut once, in a known group, with a label in all five languages', () => {
    const ids = SHORTCUTS.map((s) => s.id)
    expect(new Set(ids).size).toBe(ids.length)
    for (const locale of LOCALES) {
      const catalog = JSON.parse(readFileSync(`lang/${locale}/app.json`, 'utf8')) as Record<string, unknown>
      for (const s of SHORTCUTS) {
        expect(SHORTCUT_GROUPS).toContain(s.group)
        expect(lookup(catalog, `shortcuts.${s.id}`), `${locale}: shortcuts.${s.id}`).toBeTypeOf('string')
      }
    }
  })

  it('draws keycaps for macOS and the rest', () => {
    expect(keycaps('mod+,', true)).toEqual(['⌘', ','])
    expect(keycaps('mod+k', false)).toEqual(['Ctrl', 'K'])
    expect(keycaps('g m', true)).toEqual(['G', 'M'])
    expect(keycaps('shift+f10', true)).toEqual(['⇧', 'F10'])
  })
})

describe('settings modal URLs — M6.1', () => {
  it('pushes the tab URL, switches tabs in place, and Back closes it with the page as it was', () => {
    installHistoryGate()
    window.history.replaceState({}, '', '/w/alpha/p/01P')
    openSettings('alpha', 'appearance')
    expect(window.location.pathname).toBe('/w/alpha/settings/appearance')
    switchSettingsTab('profile')
    expect(window.location.pathname).toBe('/w/alpha/settings/profile')

    window.history.replaceState({}, '', '/w/alpha/p/01P') // what Back does to the URL
    window.dispatchEvent(new PopStateEvent('popstate', { state: {} }))
    expect(settingsModal.open).toBe(false)
  })
})
