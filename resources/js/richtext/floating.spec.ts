import { describe, expect, it } from 'vitest'
import { placeNear } from './floating'

const viewport = { width: 1000, height: 800 }
const panel = { width: 300, height: 200 }

describe('placeNear (B3, B4)', () => {
  it('opens above the anchor, 8 px away', () => {
    expect(placeNear({ top: 500, bottom: 520, left: 100 }, panel, viewport)).toEqual({ top: 292, left: 100, side: 'top' })
  })

  it('flips below when there is no room above', () => {
    expect(placeNear({ top: 50, bottom: 70, left: 100 }, panel, viewport)).toEqual({ top: 78, left: 100, side: 'bottom' })
  })

  it('prefers below for the caret list when asked, and flips up at the bottom edge', () => {
    expect(placeNear({ top: 100, bottom: 120, left: 10 }, panel, viewport, { prefer: 'bottom' }).side).toBe('bottom')
    expect(placeNear({ top: 700, bottom: 720, left: 10 }, panel, viewport, { prefer: 'bottom' }).side).toBe('top')
  })

  it('never leaves the viewport sideways', () => {
    expect(placeNear({ top: 500, bottom: 520, left: 900 }, panel, viewport).left).toBe(692)
    expect(placeNear({ top: 500, bottom: 520, left: -40 }, panel, viewport).left).toBe(8)
  })
})
