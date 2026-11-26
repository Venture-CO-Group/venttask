import { describe, expect, it } from 'vitest'
import { addDaysIso, utcToZoned, zonedToUtc } from './dates'

describe('time-zone conversions for a timed due date (stored UTC, shown in the user zone)', () => {
  it.each([
    ['Europe/Budapest', '2026-11-27', '00:30', '2026-11-26T23:30:00Z'],
    ['UTC', '2026-11-27', '00:30', '2026-11-27T00:30:00Z'],
    ['America/Mexico_City', '2026-11-27', '00:30', '2026-11-27T06:30:00Z'],
    ['Europe/Budapest', '2026-07-01', '09:00', '2026-07-01T07:00:00Z'],
  ])('%s %s %s', (zone, date, time, utc) => {
    expect(zonedToUtc(date, time, zone)).toBe(utc)
    expect(utcToZoned(utc, zone)).toEqual({ date, time })
  })

  it('adds days across month ends', () => {
    expect(addDaysIso('2026-11-30', 1)).toBe('2026-12-01')
    expect(addDaysIso('2026-11-26', 7)).toBe('2026-12-03')
  })

  it('handles the daylight-saving switches in Budapest (2026-03-29 gap, 2026-10-25 overlap)', () => {
    // 02:30 does not exist on 29 March: it lands an hour later, 03:30 CEST.
    expect(zonedToUtc('2026-03-29', '02:30', 'Europe/Budapest')).toBe('2026-03-29T01:30:00Z')
    expect(utcToZoned('2026-03-29T01:30:00Z', 'Europe/Budapest')).toEqual({ date: '2026-03-29', time: '03:30' })
    // 02:30 happens twice on 25 October: the second one (CET) is chosen.
    expect(zonedToUtc('2026-10-25', '02:30', 'Europe/Budapest')).toBe('2026-10-25T01:30:00Z')
    expect(utcToZoned('2026-10-25T01:30:00Z', 'Europe/Budapest')).toEqual({ date: '2026-10-25', time: '02:30' })
  })
})
