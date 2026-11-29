import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { appearance, applyAppearance, DEFAULT_APPEARANCE, followSystemTheme, resolveTheme, toastMs } from './appearance'

/* M6.1 Appearance (Figma 135:16061, 137:18261): <html> attributes, theme-color, light only behind its flag. */
beforeEach(() => {
  document.head.innerHTML = '<meta name="theme-color" content="">'
  document.documentElement.style.setProperty('--vt-bg-base', '#070A10')
  applyAppearance({ ...DEFAULT_APPEARANCE })
})
afterEach(() => localStorage.clear())

describe('appearance — M6.1', () => {
  it('shows light only while the light theme is switched on; system follows the device', () => {
    expect(resolveTheme('light', false, true)).toBe('dark')
    expect(resolveTheme('system', false, true)).toBe('dark')
    expect(resolveTheme('light', true, false)).toBe('light')
    expect(resolveTheme('system', true, true)).toBe('light')
    expect(resolveTheme('system', true, false)).toBe('dark')
  })

  it('puts theme, density and reduced motion on <html>, the theme-color meta follows, and the device keeps a copy', () => {
    applyAppearance({ theme: 'dark', density: 'compact', reduceMotion: true })
    const root = document.documentElement
    expect(root.dataset.theme).toBe('dark')
    expect(root.dataset.density).toBe('compact')
    expect(root.dataset.motion).toBe('reduce')
    expect(document.querySelector<HTMLMetaElement>('meta[name="theme-color"]')?.content).toBe('#070A10')
    expect(JSON.parse(localStorage.getItem('vt-appearance') ?? '{}')).toEqual({ theme: 'dark', density: 'compact' })

    applyAppearance({ reduceMotion: null })
    expect(root.dataset.motion).toBeUndefined()
  })

  it('is on by default (H43) and follows the device live while the choice is "system" (M6.2)', () => {
    expect(DEFAULT_APPEARANCE.lightTheme).toBe(true)
    let light = false
    const listeners: (() => void)[] = []
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('light') ? light : !light, media: query, addEventListener: (_: string, fn: () => void) => listeners.push(fn) }))
    applyAppearance({ theme: 'system', lightTheme: true })
    followSystemTheme()
    expect(document.documentElement.dataset.theme).toBe('dark')
    light = true
    listeners.forEach((fn) => fn())
    expect(document.documentElement.dataset.theme).toBe('light')
    vi.unstubAllGlobals()
  })

  it('times a pop-up as chosen, an undo one never under 8 s, an error stays', () => {
    applyAppearance({ toastSeconds: 4 })
    expect(toastMs(4000, false)).toBe(4000)
    expect(toastMs(6000, true)).toBe(8000)
    expect(toastMs(0, false)).toBe(0)
    applyAppearance({ toastSeconds: 20 })
    expect(toastMs(6000, true)).toBe(20000)
    expect(appearance.toastSeconds).toBe(20)
  })
})
