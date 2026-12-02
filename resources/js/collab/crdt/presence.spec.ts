import { describe, expect, it } from 'vitest'
import { CARET_COLORS, caretElement, presenceText, selectionAttrs } from './presence'

/** A stand-in for t(): the key and its values, so the test sees which sentence was chosen. */
const t = (key: string, values: Record<string, string | number | Date> = {}) => `${key}${JSON.stringify(values)}`

describe('presence row (M7.11, Figma 167:26638)', () => {
  it('names one, two, or two and "N others", in the locale\'s list form', () => {
    expect(presenceText(t, 'en', ['Anna'])).toBe('collab.crdt.editing{"count":1,"names":"Anna"}')
    expect(presenceText(t, 'en', ['Anna', 'Bence'])).toBe('collab.crdt.editing{"count":2,"names":"Anna and Bence"}')
    expect(presenceText(t, 'en', ['Anna', 'Bence', 'Cili', 'Dani'])).toBe('collab.crdt.editing{"count":4,"names":"Anna, Bence, and collab.crdt.others{\\"count\\":2}"}')
    expect(presenceText(t, 'hu', ['Anna', 'Bence'])).toContain('Anna és Bence')
  })

  it('says when they were last seen while reconnecting', () => {
    expect(presenceText(t, 'en', ['Anna', 'Bence'], 20)).toBe('collab.crdt.lastSeen{"names":"Anna and Bence","ago":"20 seconds ago"}')
  })

  it('is empty when nobody else is there', () => {
    expect(presenceText(t, 'en', [])).toBe('')
  })
})

describe('carets (M7.11)', () => {
  it('colours come from design tokens only', () => {
    expect(CARET_COLORS.length).toBeGreaterThanOrEqual(4)
    for (const c of CARET_COLORS) expect(c).toMatch(/^var\(--vt-[a-z0-9-]+\)$/)
    expect(new Set(CARET_COLORS).size).toBe(CARET_COLORS.length)
  })

  it('draws the caret in the person\'s colour with their name as text (never HTML)', () => {
    const el = caretElement({ name: '<img src=x onerror=alert(1)>', color: 'var(--vt-accent)' })
    expect(el.classList.contains('crdt-caret')).toBe(true)
    expect(el.style.getPropertyValue('--crdt-caret')).toBe('var(--vt-accent)')
    expect(el.querySelector('img')).toBeNull()
    expect(el.querySelector('.crdt-caret__label')!.textContent).toBe('<img src=x onerror=alert(1)>')
  })

  it('refuses a colour that is not one of the tokens', () => {
    const el = caretElement({ name: 'Anna', color: 'red; background: url(x)' })
    expect(el.style.getPropertyValue('--crdt-caret')).toBe(CARET_COLORS[0])
  })

  it('tints a selection with 28 % of the same colour', () => {
    expect(selectionAttrs({ name: 'Anna', color: 'var(--vt-status-success)' })).toEqual({
      class: 'crdt-selection',
      style: 'background-color: color-mix(in srgb, var(--vt-status-success) 28%, transparent)',
    })
  })
})
