import { reactive } from 'vue'
import { onOwnHistory } from '@/historyGate'

/**
 * The settings modal (M6.1, Figma 135:15751): one per app, opened from the avatar menu, the sidebar
 * user row, ⌘, and the workspace settings' "My account" links. Each tab has its own URL
 * (/w/{slug}/settings/{tab}) — deep-linkable; opened in the app it only pushes that URL, and Back
 * closes it (historyGate: the page underneath is not re-mounted). A direct visit renders the
 * Settings/Personal page with the modal already open.
 */
export const SETTINGS_TABS = ['profile', 'appearance', 'notifications', 'out-of-office', 'shortcuts', 'integrations', 'my-data'] as const
export type SettingsTab = (typeof SETTINGS_TABS)[number]

export const isSettingsTab = (value: unknown): value is SettingsTab => typeof value === 'string' && (SETTINGS_TABS as readonly string[]).includes(value)

interface State {
  open: boolean
  tab: SettingsTab
  slug: string
  /** Opened from a page of the app (Back closes); false for a direct visit to the settings URL. */
  pushed: boolean
  /** Where the page was when the modal opened (Back returns there). */
  from: string
  /** A direct visit: what closing does (there is no page underneath to go back to). */
  onStandaloneClose: (() => void) | null
}

export const settingsModal = reactive<State>({ open: false, tab: 'profile', slug: '', pushed: false, from: '', onStandaloneClose: null })

const urlOf = (slug: string, tab: SettingsTab) => `/w/${slug}/settings/${tab}`

let release: (() => void) | null = null
function listen(): void {
  release ??= onOwnHistory((event) => {
    const marker = (event.state as { vtSettings?: unknown } | null)?.vtSettings
    if (settingsModal.open && settingsModal.pushed && window.location.pathname === settingsModal.from) {
      settingsModal.open = false // Back from the modal: the page underneath stays as it was
      return true
    }
    if (!settingsModal.open && isSettingsTab(marker) && window.location.pathname === urlOf(settingsModal.slug, marker)) {
      Object.assign(settingsModal, { open: true, tab: marker, pushed: true }) // Forward into it again
      return true
    }
    return false
  })
}

export function openSettings(slug: string, tab: SettingsTab = 'profile'): void {
  if (settingsModal.open) return switchSettingsTab(tab)
  listen()
  const from = window.location.pathname
  window.history.pushState({ ...(window.history.state ?? {}), vtSettings: tab }, '', urlOf(slug, tab))
  Object.assign(settingsModal, { open: true, tab, slug, pushed: true, from, onStandaloneClose: null })
}

/** The Settings/Personal page: the modal is the page. */
export function openStandaloneSettings(slug: string, tab: SettingsTab, onClose: () => void): void {
  Object.assign(settingsModal, { open: true, tab, slug, pushed: false, from: '', onStandaloneClose: onClose })
}

export function switchSettingsTab(tab: SettingsTab): void {
  settingsModal.tab = tab
  if (typeof window !== 'undefined' && settingsModal.slug) {
    window.history.replaceState({ ...(window.history.state ?? {}), vtSettings: tab }, '', urlOf(settingsModal.slug, tab))
  }
}

export function closeSettings(): void {
  if (!settingsModal.open) return
  if (settingsModal.pushed) {
    window.history.back() // the popstate above closes it and restores the URL
    return
  }
  settingsModal.open = false
  settingsModal.onStandaloneClose?.()
}

/** A visit to another page while it is open (a link inside it): it simply closes. */
export function forgetSettings(): void {
  settingsModal.open = false
}
