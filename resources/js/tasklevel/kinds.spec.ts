import { describe, expect, it } from 'vitest'
import { approvalKey, approvalTone, rangeLabel, reminderLabel, reminderPresets } from './kinds'

const t = (key: string, params?: Record<string, string>) => `${key}${params ? JSON.stringify(params) : ''}`

describe('M6.2 task kinds', () => {
  it('says “waiting for you” to the assignee and the status to everyone else', () => {
    expect(approvalKey({ type: 'approval', approval_status: 'pending', assignee_sub: 'me' }, 'me')).toBe('tasklevel.approval.status.waitingForYou')
    expect(approvalKey({ type: 'approval', approval_status: 'pending', assignee_sub: 'you' }, 'me')).toBe('tasklevel.approval.status.pending')
    expect(approvalKey({ type: 'approval', approval_status: 'rejected' }, 'me')).toBe('tasklevel.approval.status.rejected')
    expect(approvalKey({ type: 'task' }, 'me')).toBeNull()
    expect(approvalTone('changes_requested')).toBe('warning')
  })

  it('writes a range with an arrow, compact within one month', () => {
    expect(rangeLabel('2026-12-01', '2026-12-05', 'en')).toBe('Dec 1 → Dec 5')
    expect(rangeLabel('2026-12-01', '2026-12-05', 'en', true)).toBe('Dec 1 → 5')
    expect(rangeLabel('2026-11-30', '2026-12-05', 'en', true)).toBe('Nov 30 → Dec 5')
  })

  it.each([
    ['Europe/Budapest', '2026-11-27T08:00:00Z', '2026-11-30T08:00:00Z'],
    ['UTC', '2026-11-27T09:00:00Z', '2026-11-30T09:00:00Z'],
    ['America/Mexico_City', '2026-11-27T15:00:00Z', '2026-11-30T15:00:00Z'],
  ])('puts “tomorrow” and “next Monday” at 09:00 in %s', (zone, tomorrow, monday) => {
    const presets = reminderPresets(new Date('2026-11-26T12:00:00Z'), '2026-11-26', zone)
    expect(presets.map((p) => p.at)).toEqual(['2026-11-26T13:00:00Z', tomorrow, monday])
  })

  it('names a reminder by its day where the person is', () => {
    expect(reminderLabel('2026-11-27T08:00:00Z', '2026-11-26', 'en-GB', t, 'Europe/Budapest')).toBe('tasklevel.reminder.tomorrowAt{"time":"09:00"}')
    // 23:30 UTC on the 26th is already the 27th in Budapest, still the 26th in Mexico City.
    expect(reminderLabel('2026-11-26T23:30:00Z', '2026-11-26', 'en-GB', t, 'Europe/Budapest')).toContain('tomorrowAt')
    expect(reminderLabel('2026-11-26T23:30:00Z', '2026-11-26', 'en-GB', t, 'America/Mexico_City')).toContain('todayAt')
  })
})
