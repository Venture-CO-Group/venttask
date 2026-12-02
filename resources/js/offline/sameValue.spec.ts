import { describe, expect, it } from 'vitest'
import { sameValue } from './sync'

describe('sameValue (offline rebase, M7.10)', () => {
  it('compares descriptions regardless of key order', () => {
    const a = { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Hi' }] }] }
    const b = { content: [{ content: [{ text: 'Hi', type: 'text' }], type: 'paragraph' }], type: 'doc' }
    expect(sameValue(a, b)).toBe(true)
    expect(sameValue(a, { ...b, type: 'other' })).toBe(false)
    expect(sameValue(null, undefined)).toBe(true)
    expect(sameValue([1, 2], [2, 1])).toBe(false)
  })
})
