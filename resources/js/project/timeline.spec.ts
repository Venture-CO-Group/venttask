import { afterEach, describe, expect, it } from 'vitest'
import { arrowsOf, bandsOf, changesFor, daysBetween, elbow, isoWeek, lengthOf, moved, placement, resized, scheduleOn, weekTicks, windowOf, type Placed, type TimelineTask } from './timeline'

const task = (id: string, over: Partial<TimelineTask> = {}): TimelineTask => ({ id, start_on: null, due_on: null, due_at: null, ...over })

describe('M7.5 timeline — placement (dev note 1)', () => {
  it('draws start → due as a bar, due only as a dot, a milestone as a diamond; nothing without a due day', () => {
    expect(placement(task('a', { start_on: '2026-12-01', due_on: '2026-12-04' }))).toEqual({ kind: 'bar', from: '2026-12-01', to: '2026-12-04' })
    expect(placement(task('b', { start_on: '2026-12-04', due_on: '2026-12-04' }))).toEqual({ kind: 'bar', from: '2026-12-04', to: '2026-12-04' })
    expect(placement(task('c', { due_on: '2026-12-12' }))).toEqual({ kind: 'dot', from: '2026-12-12', to: '2026-12-12' })
    expect(placement(task('d', { due_on: '2026-12-10', type: 'milestone', start_on: '2026-12-01' }))).toEqual({ kind: 'milestone', from: '2026-12-10', to: '2026-12-10' })
    expect(placement(task('e', { start_on: '2026-12-09' }))).toBeNull() // start only: Unscheduled
    expect(placement(task('f'))).toBeNull()
  })

  it('a start after the due day is no range: a dot', () => {
    expect(placement(task('a', { start_on: '2026-12-08', due_on: '2026-12-04' }))?.kind).toBe('dot')
  })

  const originalTz = process.env.TZ
  afterEach(() => {
    process.env.TZ = originalTz
  })

  // Risk 11 / acceptance: Europe/Budapest, UTC, America/Mexico_City show the very same days.
  it.each(['Europe/Budapest', 'UTC', 'America/Mexico_City'])('keeps an all-day range on its days in %s (browser and person both there)', (zone) => {
    process.env.TZ = zone
    const t = task('a', { start_on: '2026-03-28', due_on: '2026-03-30' })
    const p = placement(t, zone)!
    expect(p).toEqual({ kind: 'bar', from: '2026-03-28', to: '2026-03-30' })
    const w = windowOf('week', [p], '2026-03-25', 1)
    expect(daysBetween(w.from, p.from)).toBe(daysBetween(w.from, '2026-03-28'))
    expect(lengthOf(p)).toBe(3) // across the EU DST change: still three days
    expect(changesFor(t, moved(p, 1), zone)).toEqual({ due_on: '2026-03-31', start_on: '2026-03-29' })
  })

  it('reads a timed due date in the person’s zone (and keeps its time of day when moved)', () => {
    const t = task('a', { due_at: '2026-12-01T03:30:00Z' })
    expect(placement(t, 'UTC')?.to).toBe('2026-12-01')
    expect(placement(t, 'America/Mexico_City')?.to).toBe('2026-11-30')
    expect(changesFor(t, moved(placement(t, 'America/Mexico_City')!, 2), 'America/Mexico_City')).toEqual({ due_at: '2026-12-03T03:30:00Z' })
  })
})

describe('M7.5 timeline — moving and resizing (dev note 3)', () => {
  const bar: Placed = { kind: 'bar', from: '2026-12-08', to: '2026-12-12' }

  it('moves a range by days, keeping its length', () => {
    expect(moved(bar, 1)).toEqual({ kind: 'bar', from: '2026-12-09', to: '2026-12-13' })
    expect(moved(bar, -10)).toEqual({ kind: 'bar', from: '2026-11-28', to: '2026-12-02' })
  })

  it('resizes one end, never past the other; a dot grows into a bar; a milestone does not resize', () => {
    expect(resized(bar, 'to', 2).to).toBe('2026-12-14')
    expect(resized(bar, 'to', -9).to).toBe('2026-12-08')
    expect(resized(bar, 'from', 9).from).toBe('2026-12-12')
    expect(resized({ kind: 'dot', from: '2026-12-12', to: '2026-12-12' }, 'to', 1)).toEqual({ kind: 'bar', from: '2026-12-12', to: '2026-12-13' })
    const diamond: Placed = { kind: 'milestone', from: '2026-12-10', to: '2026-12-10' }
    expect(resized(diamond, 'to', 3)).toBe(diamond)
  })

  it('writes only what changed', () => {
    const t = task('a', { start_on: '2026-12-08', due_on: '2026-12-12' })
    expect(changesFor(t, resized(bar, 'to', 1))).toEqual({ due_on: '2026-12-13' })
    expect(changesFor(t, resized(bar, 'from', 1))).toEqual({ start_on: '2026-12-09' })
    expect(changesFor(task('d', { due_on: '2026-12-12' }), moved({ kind: 'dot', from: '2026-12-12', to: '2026-12-12' }, 1))).toEqual({ due_on: '2026-12-13' })
    expect(changesFor(task('d', { due_on: '2026-12-12' }), { kind: 'bar', from: '2026-12-12', to: '2026-12-13' })).toEqual({ due_on: '2026-12-13', start_on: '2026-12-12' })
  })

  it('schedules a task dropped from Unscheduled on that day (dev note 4)', () => {
    expect(scheduleOn(task('a'), '2026-12-09')).toEqual({ start_on: '2026-12-09', due_on: '2026-12-09' })
    expect(scheduleOn(task('b', { start_on: '2026-12-09' }), '2026-12-11')).toEqual({ due_on: '2026-12-11' })
    expect(scheduleOn(task('c', { start_on: '2026-12-15' }), '2026-12-11')).toEqual({ start_on: '2026-12-11', due_on: '2026-12-11' })
    expect(scheduleOn(task('m', { type: 'milestone' }), '2026-12-11')).toEqual({ due_on: '2026-12-11' })
  })
})

describe('M7.5 timeline — dependencies (dev note 2)', () => {
  it('draws an arrow per visible blocker; a successor starting before its blocker ends is a conflict', () => {
    const tasks = [
      task('wire', { start_on: '2026-12-01', due_on: '2026-12-04' }),
      task('visual', { start_on: '2026-12-03', due_on: '2026-12-09', blocked_by: ['wire'] }),
      task('signoff', { due_on: '2026-12-10', type: 'milestone', blocked_by: ['visual', 'hidden'] }),
      task('qa', { due_on: '2026-12-09', blocked_by: ['visual'] }),
    ]
    const placed = new Map(tasks.map((t) => [t.id, placement(t)!] as const))
    expect(arrowsOf(tasks, placed)).toEqual([
      { from: 'wire', to: 'visual', conflict: true },
      { from: 'visual', to: 'signoff', conflict: false },
      { from: 'visual', to: 'qa', conflict: false }, // the same day is not before
    ])
  })

  it('routes a forward arrow as one elbow and a backward one around', () => {
    expect(elbow(100, 10, 200, 50, 8)).toBe('M 100 10 H 192 V 50 H 200')
    expect(elbow(100, 10, 60, 50, 8)).toBe('M 100 10 H 108 V 30 H 52 V 50 H 60')
  })
})

describe('M7.5 timeline — the grid (dev note 4)', () => {
  it('covers today and every task with a margin, in whole weeks or months, with a least length', () => {
    const p: Placed = { kind: 'bar', from: '2026-12-01', to: '2026-12-14' }
    expect(windowOf('week', [p], '2026-12-05', 1)).toEqual({ from: '2026-11-16', to: '2027-01-17' })
    expect(windowOf('day', [], '2026-12-05', 0)).toEqual({ from: '2026-11-22', to: '2026-12-26' })
    expect(windowOf('month', [p], '2026-12-05', 1)).toEqual({ from: '2026-10-01', to: '2027-05-31' })
  })

  it('never reaches further than about a year and a half from today', () => {
    const far: Placed = { kind: 'dot', from: '2031-01-01', to: '2031-01-01' }
    const w = windowOf('week', [far], '2026-12-05', 1)
    expect(daysBetween('2026-12-05', w.to)).toBeLessThan(600)
  })

  it('numbers ISO weeks and bands the header by week or month', () => {
    expect(isoWeek('2026-12-01')).toBe(49)
    expect(isoWeek('2026-12-28')).toBe(53)
    expect(isoWeek('2027-01-04')).toBe(1)
    expect(bandsOf('week', { from: '2026-12-01', to: '2026-12-14' }, 1).map((b) => [b.from, b.to, b.start, b.span])).toEqual([
      ['2026-12-01', '2026-12-06', 0, 6],
      ['2026-12-07', '2026-12-13', 6, 7],
      ['2026-12-14', '2026-12-14', 13, 1],
    ])
    expect(bandsOf('month', { from: '2026-12-01', to: '2027-02-28' }, 1).map((b) => [b.from, b.span])).toEqual([['2026-12-01', 31], ['2027-01-01', 31], ['2027-02-01', 28]])
    expect(weekTicks({ from: '2026-12-01', to: '2026-12-20' }, 1).map((t) => t.day)).toEqual(['2026-12-07', '2026-12-14'])
  })
})
