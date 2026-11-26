import { describe, expect, it } from 'vitest'
import { keyBetween } from './fractional'

describe('keyBetween (mirrors the server FractionalIndex)', () => {
  it('matches the server keys for the common cases', () => {
    expect(keyBetween(null, null)).toBe('V')
    expect(keyBetween('V', null)).toBe('k')
    expect(keyBetween(null, 'V')).toBe('F')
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
})
