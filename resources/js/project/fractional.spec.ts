import { describe, expect, it } from 'vitest'
import { keyBetween } from './fractional'

describe('keyBetween (mirrors the server FractionalIndex)', () => {
  it('matches the server keys for the common cases', () => {
    expect(keyBetween(null, null)).toBe('a0')
    expect(keyBetween('a0', null)).toBe('a1')
    expect(keyBetween(null, 'a0')).toBe('Zz')
    expect(keyBetween('a0', 'a1')).toBe('a0V')
    expect(keyBetween('az', null)).toBe('b00')
  })

  it('always sorts strictly between its neighbours (byte order)', () => {
    let lo = keyBetween(null, null)
    const hi = keyBetween(lo, null)
    for (let i = 0; i < 500; i++) {
      const mid = keyBetween(lo, hi)
      expect(lo < mid && mid < hi).toBe(true)
      lo = mid
    }
  })

  it('stays short when appending 10 000 times', () => {
    let key = keyBetween(null, null)
    for (let i = 0; i < 10000; i++) key = keyBetween(key, null)
    expect(key.length).toBeLessThanOrEqual(4)
  })

  it('never fails for display, even with odd neighbours', () => {
    expect(keyBetween('V', 'F') > 'V').toBe(true)
  })
})
