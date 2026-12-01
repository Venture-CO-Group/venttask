import { describe, expect, it } from 'vitest'
import { barPart, byDay, daysOf, dueDay, moveTo, shift, span, startOfWeek, weekSegments } from './calendar'

const task = (over: object) => ({ id: 'a', start_on: null, due_on: null, due_at: null, ...over })

describe('calendar dates (spec 7.4)', () => {
  it('lays out a month as six whole weeks from the person\'s first weekday', () => {
    const monday = daysOf('month', '2026-11-25', 1)
    expect([monday[0], monday[41], monday.length]).toEqual(['2026-10-26', '2026-12-06', 42])
    expect(daysOf('month', '2026-11-25', 0)[0]).toBe('2026-11-01') // a Sunday
    expect(daysOf('week', '2026-11-25', 1)).toEqual(['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27', '2026-11-28', '2026-11-29'])
    expect(startOfWeek('2026-11-29', 1)).toBe('2026-11-23')
  })
  it('steps by a month or a week, also across the year', () => {
    expect(shift('month', '2026-12-31', 1)).toBe('2027-01-01')
    expect(shift('month', '2026-01-15', -1)).toBe('2025-12-01')
    expect(shift('week', '2026-12-28', 1)).toBe('2027-01-04')
  })
  it('puts a timed due date on the day it has where the person is', () => {
    const t = task({ due_at: '2026-11-25T23:30:00Z' })
    expect(dueDay(t, 'Europe/Budapest')).toBe('2026-11-26')
    expect(dueDay(t, 'America/Mexico_City')).toBe('2026-11-25')
    expect(dueDay(task({ due_on: '2026-11-25' }), 'America/Mexico_City')).toBe('2026-11-25') // a plain date never moves
  })
  it('shows a task with a start date as a bar, clipped to the days on screen; undated tasks nowhere', () => {
    const days = daysOf('week', '2026-11-25', 1)
    const bar = task({ id: 'bar', start_on: '2026-11-20', due_on: '2026-11-24' })
    const one = task({ id: 'one', due_on: '2026-11-27' })
    const map = byDay([bar, one, task({ id: 'none' })], days)
    expect(map['2026-11-23']!.map((t) => t.id)).toEqual(['bar'])
    expect(map['2026-11-24']!.map((t) => t.id)).toEqual(['bar'])
    expect(map['2026-11-25']).toEqual([])
    expect(map['2026-11-27']!.map((t) => t.id)).toEqual(['one'])
    expect(span(task({ start_on: '2026-11-30', due_on: '2026-11-24' }))).toEqual({ from: '2026-11-24', to: '2026-11-24' }) // a start after the due date is no bar
  })
  it('moves a task to another day: the time of day and the length of the bar stay', () => {
    expect(moveTo(task({ due_on: '2026-11-25' }), '2026-11-28')).toEqual({ due_on: '2026-11-28' })
    expect(moveTo(task({ start_on: '2026-11-23', due_on: '2026-11-25' }), '2026-12-01')).toEqual({ due_on: '2026-12-01', start_on: '2026-11-29' })
    expect(moveTo(task({ due_at: '2026-11-25T15:00:00Z' }), '2026-11-27', 'Europe/Budapest')).toEqual({ due_at: '2026-11-27T15:00:00Z' })
    // across the DST change the wall-clock time stays (16:00 in Budapest), the UTC instant shifts
    expect(moveTo(task({ due_at: '2027-03-26T15:00:00Z' }), '2027-03-29', 'Europe/Budapest')).toEqual({ due_at: '2027-03-29T14:00:00Z' })
  })
})

describe('range bars — M6.2 T4', () => {
  const range = { id: 'r', start_on: '2026-11-27', due_on: '2026-12-02', due_at: null }
  it('starts, continues, starts again on a new week row, and ends', () => {
    expect(['2026-11-27', '2026-11-28', '2026-11-30', '2026-12-01', '2026-12-02'].map((d) => barPart(range, d, 1))).toEqual(['start', 'middle', 'start', 'middle', 'end'])
    expect(barPart(range, '2026-12-03', 1)).toBeNull()
    expect(barPart({ id: 'x', start_on: null, due_on: '2026-12-02', due_at: null }, '2026-12-02', 1)).toBeNull()
  })
})

describe('month rows — M6.10 (Figma 153:25888)', () => {
  const week = daysOf('week', '2026-11-30', 1) // Mon 30 Nov … Sun 6 Dec
  const t = (id: string, start_on: string | null, due_on: string | null) => ({ id, start_on, due_on, due_at: null })
  it('draws a range as one bar over its days, cut at the week edges with a continuation either side', () => {
    const [bar] = weekSegments([t('r', '2026-11-27', '2026-12-02')], week)
    expect(bar).toMatchObject({ start: 0, span: 3, lane: 0, continues: true, carries: false })
    const [next] = weekSegments([t('r', '2026-12-04', '2026-12-09')], week)
    expect(next).toMatchObject({ start: 4, span: 3, continues: false, carries: true })
  })
  it('stacks what overlaps in lanes (earlier first, the longer first) and reuses a free lane', () => {
    const segs = weekSegments([t('one', null, '2026-12-01'), t('long', '2026-11-30', '2026-12-03'), t('late', null, '2026-12-05'), t('mid', null, '2026-12-02')], week)
    const lane = Object.fromEntries(segs.map((s) => [s.task.id, s.lane]))
    expect(lane).toEqual({ long: 0, one: 1, mid: 1, late: 0 })
  })
  it('leaves out what is not in the week, or has no date', () => {
    expect(weekSegments([t('a', null, '2026-12-07'), t('b', null, null), t('c', '2026-11-01', '2026-11-29')], week)).toEqual([])
  })
})
