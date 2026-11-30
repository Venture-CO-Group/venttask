import { describe, expect, it } from 'vitest'
import { DEFAULT_POMODORO, initialState, nextPhase, progress, remaining, toggleRunning } from './pomodoro'

/** M6.4 U7 (Figma 142:22586, dev note 2): 25 / 5, a long break of 15 after 4 focus rounds — adjustable. */
describe('the Pomodoro', () => {
  const t0 = Date.parse('2026-11-30T14:45:00Z')

  it('counts down only while it runs, and freezes the seconds left on pause', () => {
    const idle = initialState(DEFAULT_POMODORO, t0)
    expect(remaining(idle, t0 + 60_000)).toBe(1500)
    const running = toggleRunning(idle, t0)
    expect(remaining(running, t0 + 418_000)).toBe(1082) // 18:02 left
    const paused = toggleRunning(running, t0 + 418_000)
    expect(paused.running).toBe(false)
    expect(remaining(paused, t0 + 999_000)).toBe(1082)
    expect(progress(paused, DEFAULT_POMODORO, t0)).toBeCloseTo(418 / 1500)
  })

  it('goes focus → short break → focus, and a long break after the last round', () => {
    let s = toggleRunning(initialState(DEFAULT_POMODORO, t0), t0)
    const seen: string[] = []
    for (let i = 0; i < 8; i++) {
      s = nextPhase(s, DEFAULT_POMODORO, t0)
      seen.push(`${s.phase}:${s.round}`)
    }
    expect(seen).toEqual(['short:1', 'focus:2', 'short:2', 'focus:3', 'short:3', 'focus:4', 'long:4', 'focus:1'])
    expect(s.running).toBe(true)
  })

  it('takes the person\'s own lengths, and skips a break when asked', () => {
    const mine = { focus: 50, short: 10, long: 20, rounds: 2 }
    const s = initialState(mine, t0)
    expect(s.leftSeconds).toBe(3000)
    const brk = nextPhase(s, mine, t0)
    expect([brk.phase, brk.leftSeconds]).toEqual(['short', 600])
    expect(nextPhase({ ...s, round: 2 }, mine, t0).phase).toBe('long')
    const skipped = nextPhase(s, mine, t0, true)
    expect([skipped.phase, skipped.round]).toEqual(['focus', 2])
  })
})
