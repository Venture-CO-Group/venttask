import { describe, expect, it } from 'vitest'
import { choiceOf, repeatChoices } from './repeat'

describe('repeat choices (spec 8.4)', () => {
  it('offers the presets of a Wednesday the 25th — the last Wednesday of November 2026', () => {
    const choices = repeatChoices('2026-11-25', 'en')
    expect(choices.map((c) => c.rule)).toEqual(['FREQ=DAILY', 'FREQ=WEEKLY;BYDAY=WE', 'FREQ=MONTHLY;BYMONTHDAY=25', 'FREQ=MONTHLY;BYDAY=-1WE', 'FREQ=YEARLY', 'FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR'])
    expect(choices[1]!.values.weekday).toBe('Wednesday')
    expect(choices[4]!.values.date).toBe('November 25')
  })
  it('does not offer "last weekday" in the middle of a month, and names days in the person\'s language', () => {
    const choices = repeatChoices('2026-11-11', 'hu')
    expect(choices.some((c) => c.key === 'monthlyLast')).toBe(false)
    expect(choices[1]!.values.weekday).toBe('szerda')
  })
  it('recognises a stored rule, and tells a rule it does not offer apart', () => {
    const choices = repeatChoices('2026-11-25', 'en')
    expect(choiceOf('FREQ=YEARLY', choices)?.key).toBe('yearly')
    expect(choiceOf('FREQ=DAILY;INTERVAL=3', choices)).toBeNull()
    expect(choiceOf(null, choices)).toBeNull()
  })
})
