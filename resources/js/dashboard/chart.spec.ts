import { describe, expect, it } from 'vitest'
import { gridLines, linePoints, niceMax } from './chart'

describe('dashboard charts — N9', () => {
  it('rounds the scale up to 1, 2 or 5 × 10ⁿ', () => {
    expect(niceMax(0)).toBe(4)
    expect(niceMax(7)).toBe(10)
    expect(niceMax(14)).toBe(20)
    expect(niceMax(24)).toBe(50)
    expect(niceMax(100)).toBe(100)
    expect(niceMax(101)).toBe(200)
  })

  it('draws a series across the width, the top value at the top', () => {
    expect(linePoints([0, 5, 10], 100, 50, 10)).toBe('0,50 50,25 100,0')
    expect(linePoints([3], 100, 50, 6)).toBe('0,25')
    expect(linePoints([], 100, 50, 6)).toBe('')
  })

  it('spaces the grid lines evenly', () => {
    expect(gridLines(200)).toEqual([0, 50, 100, 150, 200])
  })
})
