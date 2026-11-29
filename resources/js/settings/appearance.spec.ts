import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { appearance, applyAppearance, DEFAULT_APPEARANCE, resolveTheme, toastMs } from './appearance'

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
