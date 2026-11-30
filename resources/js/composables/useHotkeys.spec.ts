import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { matchesCombo, shortcutById, useHotkeys, useShortcuts, type Hotkeys } from './useHotkeys'

const press = (init: KeyboardEventInit, target: EventTarget = document.body) => {
  const event = new KeyboardEvent('keydown', { bubbles: true, cancelable: true, ...init })
  target.dispatchEvent(event)
  return event
}

function host(map: Hotkeys) {
  return mount(defineComponent({ setup: () => (useHotkeys(map), () => h('div')) }), { attachTo: document.body })
}

beforeEach(() => {
  // jsdom reports no platform: pin "not macOS", so mod = Ctrl.
  vi.spyOn(navigator, 'platform', 'get').mockReturnValue('Linux x86_64')
})

afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

describe('matchesCombo', () => {
  it('reads mod as ⌘ on macOS and Ctrl elsewhere', () => {
    const cmd = new KeyboardEvent('keydown', { key: 'W', code: 'KeyW', metaKey: true, shiftKey: true })
    const ctrl = new KeyboardEvent('keydown', { key: 'W', code: 'KeyW', ctrlKey: true, shiftKey: true })
    expect(matchesCombo(cmd, 'mod+shift+w', true)).toBe(true)
    expect(matchesCombo(ctrl, 'mod+shift+w', true)).toBe(false)
    expect(matchesCombo(ctrl, 'mod+shift+w', false)).toBe(true)
  })

  it('needs the exact modifiers', () => {
    const plain = new KeyboardEvent('keydown', { key: 'w', code: 'KeyW', metaKey: true })
    expect(matchesCombo(plain, 'mod+shift+w', true)).toBe(false)
    expect(matchesCombo(new KeyboardEvent('keydown', { key: 'q', code: 'KeyQ', shiftKey: true }), 'q', true)).toBe(false)
  })

  it('matches ? by the character, typed with Shift or without (M6.1 U1)', () => {
    expect(matchesCombo(new KeyboardEvent('keydown', { key: '?', code: 'Slash', shiftKey: true }), '?', false)).toBe(true)
    expect(matchesCombo(new KeyboardEvent('keydown', { key: '?', code: 'Minus' }), '?', false)).toBe(true)
    expect(matchesCombo(new KeyboardEvent('keydown', { key: '?', code: 'Slash', ctrlKey: true }), '?', false)).toBe(false)
    expect(matchesCombo(new KeyboardEvent('keydown', { key: '/', code: 'Slash' }), '?', false)).toBe(false)
  })

  it('matches letters by physical key, so Option on macOS does not change them', () => {
    const optionW = new KeyboardEvent('keydown', { key: '∑', code: 'KeyW', altKey: true })
    expect(matchesCombo(optionW, 'alt+w', true)).toBe(true)
  })
})

describe('useHotkeys', () => {
  it('runs the handler and claims the key', () => {
    const run = vi.fn()
    host({ 'mod+shift+w': run })
    const event = press({ key: 'W', code: 'KeyW', ctrlKey: true, shiftKey: true })
    expect(run).toHaveBeenCalledOnce()
    expect(event.defaultPrevented).toBe(true)
  })

  it('ignores single-letter shortcuts while typing, but keeps modifier combos', () => {
    const letter = vi.fn()
    const combo = vi.fn()
    host({ q: letter, 'mod+k': combo })
    const input = document.body.appendChild(document.createElement('input'))
    press({ key: 'q', code: 'KeyQ' }, input)
    press({ key: 'k', code: 'KeyK', ctrlKey: true }, input)
    expect(letter).not.toHaveBeenCalled()
    expect(combo).toHaveBeenCalledOnce()
    press({ key: 'q', code: 'KeyQ' })
    expect(letter).toHaveBeenCalledOnce()
  })

  it('leaves text undo to the text field (mod+z in an input)', () => {
    const undo = vi.fn()
    host({ 'mod+z': { handler: undo, inInputs: false } })
    const input = document.body.appendChild(document.createElement('textarea'))
    const event = press({ key: 'z', code: 'KeyZ', ctrlKey: true }, input)
    expect(undo).not.toHaveBeenCalled()
    expect(event.defaultPrevented).toBe(false)
    press({ key: 'z', code: 'KeyZ', ctrlKey: true })
    expect(undo).toHaveBeenCalledOnce()
  })

  it('ignores keys during IME composition and keys someone else claimed', () => {
    const run = vi.fn()
    host({ q: run })
    press({ key: 'q', code: 'KeyQ', isComposing: true })
    const claimed = new KeyboardEvent('keydown', { key: 'q', code: 'KeyQ', bubbles: true, cancelable: true })
    claimed.preventDefault()
    document.body.dispatchEvent(claimed)
    expect(run).not.toHaveBeenCalled()
  })

  it('stops listening when the component unmounts', () => {
    const run = vi.fn()
    host({ q: run }).unmount()
    press({ key: 'q', code: 'KeyQ' })
    expect(run).not.toHaveBeenCalled()
  })

  it('runs a two-key sequence (g then w) typed within a second, outside text fields', () => {
    vi.useFakeTimers()
    const run = vi.fn()
    host({ 'g w': run })
    press({ key: 'g', code: 'KeyG' })
    press({ key: 'w', code: 'KeyW' })
    expect(run).toHaveBeenCalledOnce()

    press({ key: 'g', code: 'KeyG' })
    vi.advanceTimersByTime(1500)
    press({ key: 'w', code: 'KeyW' })
    expect(run).toHaveBeenCalledOnce()

    const input = document.body.appendChild(document.createElement('input'))
    press({ key: 'g', code: 'KeyG' }, input)
    press({ key: 'w', code: 'KeyW' }, input)
    expect(run).toHaveBeenCalledOnce()
    vi.useRealTimers()
  })

  it('does not let a plain w fire the sequence, nor g followed by another key', () => {
    const run = vi.fn()
    host({ 'g w': run })
    press({ key: 'w', code: 'KeyW' })
    press({ key: 'g', code: 'KeyG' })
    press({ key: 'x', code: 'KeyX' })
    press({ key: 'w', code: 'KeyW' })
    expect(run).not.toHaveBeenCalled()
  })
})

describe('M6.4 U7: F opens focus mode (the registry)', () => {
  it('is registered as F in the navigation group, and T for the timer is listed', () => {
    expect(shortcutById('focusMode')).toMatchObject({ group: 'navigation', keys: ['f'] })
    expect(shortcutById('timer')).toMatchObject({ group: 'tasks', keys: ['t'], bind: false })
  })

  it('fires on F, never while typing or with a modifier', () => {
    const open = vi.fn()
    mount(defineComponent({ setup: () => (useShortcuts({ focusMode: open }), () => h('div')) }), { attachTo: document.body })
    const input = document.body.appendChild(document.createElement('input'))
    press({ key: 'f', code: 'KeyF' }, input)
    press({ key: 'f', code: 'KeyF', ctrlKey: true })
    expect(open).not.toHaveBeenCalled()
    press({ key: 'f', code: 'KeyF' })
    expect(open).toHaveBeenCalledOnce()
  })
})
