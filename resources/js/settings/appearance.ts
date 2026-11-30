import { reactive } from 'vue'
import type { DateFormat, Density, Theme } from './api'

/**
 * Appearance (M6.1, Figma 135:16061 / 137:18261): the person's theme, density, date format, toast
 * time and reduced motion, applied to <html> (data-theme, data-density, data-motion) and to the
 * `theme-color` meta. The server renders the attributes before the first paint; this keeps them in
 * step after a change (no reload) and resolves "system" (live, as the device switches). The light
 * theme (venture-design 2.5.0, H43) is on by default; the flag venttask.features.light_theme stays
 * as a kill switch — off, "light" reads as dark.
 */
export interface Appearance {
  theme: Theme
  density: Density
  dateFormat: DateFormat
  toastSeconds: number
  reduceMotion: boolean | null
  lightTheme: boolean
}

export const DEFAULT_APPEARANCE: Appearance = { theme: 'dark', density: 'comfortable', dateFormat: 'auto', toastSeconds: 8, reduceMotion: null, lightTheme: true }

export const appearance = reactive<Appearance>({ ...DEFAULT_APPEARANCE })

const DEVICE_KEY = 'vt-appearance'

/** The theme on screen: "system" follows the device, light only while it is switched on. */
export function resolveTheme(theme: Theme, lightTheme: boolean, prefersLight: boolean): 'dark' | 'light' {
  if (!lightTheme) return 'dark'
  if (theme === 'system') return prefersLight ? 'light' : 'dark'
  return theme === 'light' ? 'light' : 'dark'
}

function prefersLight(): boolean {
  return typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia('(prefers-color-scheme: light)').matches
}

/** Puts the appearance on the document (and keeps a copy on this device as the first-paint fallback). */
export function applyAppearance(next: Partial<Appearance> = {}): void {
  Object.assign(appearance, next)
  if (typeof document === 'undefined') return
  const root = document.documentElement
  root.dataset.theme = resolveTheme(appearance.theme, appearance.lightTheme, prefersLight())
  root.dataset.density = appearance.density
  if (appearance.reduceMotion === true) root.dataset.motion = 'reduce'
  else delete root.dataset.motion
  // The browser chrome follows the page background token of the theme on screen.
  const background = getComputedStyle(root).getPropertyValue('--vt-bg-base').trim()
  const meta = document.querySelector<HTMLMetaElement>('meta[name="theme-color"]')
  if (meta && background !== '') meta.content = background
  try {
    localStorage.setItem(DEVICE_KEY, JSON.stringify({ theme: appearance.theme, density: appearance.density }))
  } catch {
    // no storage (private window): the server's copy is enough
  }
}

let watching = false
/** "System": follow the device when it switches between light and dark. */
export function followSystemTheme(): void {
  if (watching || typeof window === 'undefined' || typeof window.matchMedia !== 'function') return
  watching = true
  window.matchMedia('(prefers-color-scheme: light)').addEventListener?.('change', () => applyAppearance())
}

/** How long a toast stays: the person's choice; an undo toast never less than 8 s (rule 4). */
export function toastMs(current: number, hasAction: boolean): number {
  if (current <= 0) return current // errors and loaders stay until dismissed
  const chosen = (Number.isFinite(appearance.toastSeconds) && appearance.toastSeconds > 0 ? appearance.toastSeconds : 8) * 1000
  return hasAction ? Math.max(chosen, current, 8000) : chosen
}
