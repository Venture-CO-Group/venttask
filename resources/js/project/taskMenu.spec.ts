import { describe, expect, it } from 'vitest'
import { createI18n } from '@/i18n'
import { dueFor, readChoice, taskMenuItems, type MenuTask, type TaskMenuPlace } from './taskMenu'

const i18n = createI18n('en')
const t = (key: string, params?: Record<string, unknown>) => i18n.t(key, params as never)
const all = { open: true, newTab: true, copyLink: true, complete: true, subtask: true, duplicate: true, followUp: true, convert: true, section: true, project: true, assign: true, due: true, priority: true, remind: true, delete: true }
const place = (over: Partial<TaskMenuPlace> = {}): TaskMenuPlace => ({
  canEdit: true,
  members: [{ sub: 's1', name: 'Anna' } as never],
  sections: [{ id: 'S1', name: 'To do', position: 'a', is_done_column: false, wip_limit: null }],
  projects: [{ id: 'P2', name: 'Marketing' }],
  today: '2026-11-26',
  timeZone: 'Europe/Budapest',
  can: all,
  ...over,
})
const task: MenuTask = { id: 'T1', title: 'Design pricing page', completed: false, type: 'task', section_id: 'S1', priority: 'high' }
const keys = (items: { key: string }[]) => items.map((i) => i.key)

describe('the task context menu (Figma 129:12777)', () => {
  it('lists the Figma items in order, with the submenus', () => {
    const items = taskMenuItems(task, place(), t)
    expect(keys(items)).toEqual(['open', 'newTab', 'copyLink', 'complete', 'subtask', 'duplicate', 'followUp', 'convert', 'section', 'project', 'assign', 'due', 'priority', 'remind', 'delete'])
    const convert = items.find((i) => i.key === 'convert')!
    expect(keys(convert.children!)).toEqual(['convert:task', 'convert:milestone', 'convert:approval', 'convert:subtask'])
    expect(convert.children![0]!.checked).toBe(true)
    expect(items.find((i) => i.key === 'priority')!.children!.find((c) => c.checked)?.key).toBe('priority:high')
    expect(items.find((i) => i.key === 'delete')!.danger).toBe(true)
    expect(items.filter((i) => i.divider).map((i) => i.key)).toEqual(['complete', 'duplicate', 'section', 'delete'])
  })

  it('hides — never disables — what does not apply: a viewer gets open, links and reminders only', () => {
    expect(keys(taskMenuItems(task, place({ canEdit: false }), t))).toEqual(['open', 'newTab', 'copyLink', 'remind'])
    // An approval is decided, never ticked; a subtask is not moved between sections.
    expect(keys(taskMenuItems({ ...task, type: 'approval' }, place(), t))).not.toContain('complete')
    expect(keys(taskMenuItems({ ...task, parent_id: 'T0' }, place(), t))).not.toContain('section')
    // A place that cannot do something does not offer it.
    expect(keys(taskMenuItems(task, place({ can: { open: true, copyLink: true } }), t))).toEqual(['open', 'copyLink'])
  })

  it('acts on the whole selection when the row is one of several selected (the bulk bar\'s actions)', () => {
    const items = taskMenuItems(task, place({ selection: ['T1', 'T2', 'T3'] }), t)
    expect(keys(items)).toEqual(['complete:all', 'section', 'assign', 'due', 'priority', 'delete'])
    expect(items[0]!.label).toBe('Complete 3 tasks')
    // A row outside the selection gets its own menu.
    expect(keys(taskMenuItems({ ...task, id: 'T9' }, place({ selection: ['T1', 'T2'] }), t))).toContain('duplicate')
  })

  it('starts my timer on the task — or stops it where it runs (M6.4 T5, dev note 2)', () => {
    const items = taskMenuItems(task, place({ can: { ...all, timer: true } }), t)
    expect(keys(items).slice(3, 5)).toEqual(['complete', 'timer'])
    expect(items.find((i) => i.key === 'timer')).toMatchObject({ label: 'Start timer', shortcut: 'T', icon: 'timer' })
    expect(taskMenuItems(task, place({ can: { ...all, timer: true }, timerTask: 'T1' }), t).find((i) => i.key === 'timer')?.label).toBe('Stop timer')
    expect(readChoice('timer', task, '2026-11-26')).toEqual({ kind: 'timer' })
    // A place that does not offer it (a viewer, another workspace's row) hides it.
    expect(keys(taskMenuItems(task, place(), t))).not.toContain('timer')
  })

  it('reads a choice back, a reminder time with its colons included', () => {
    expect(readChoice('remind:2026-11-27T08:00:00Z', task, '2026-11-26')).toEqual({ kind: 'remind', at: '2026-11-27T08:00:00Z' })
    expect(readChoice('assign:', task, '2026-11-26')).toEqual({ kind: 'update', changes: { assignee_sub: null }, bulk: 'assign' })
    expect(readChoice('complete', { ...task, completed: true }, '2026-11-26')).toEqual({ kind: 'complete', completed: false })
    expect(readChoice('priority:bogus', task, '2026-11-26')).toBeNull()
  })

  it('offers plain all-day dates: today, tomorrow, the coming Monday, none', () => {
    expect(dueFor('today', '2026-11-26')).toBe('2026-11-26')
    expect(dueFor('tomorrow', '2026-11-26')).toBe('2026-11-27')
    expect(dueFor('nextWeek', '2026-11-26')).toBe('2026-11-30') // a Thursday → Monday
    expect(dueFor('nextWeek', '2026-11-30')).toBe('2026-12-07') // a Monday → the next one
    expect(dueFor('none', '2026-11-26')).toBeNull()
  })
})

describe('Move to lane (M6.3 N1 dev note 2)', () => {
  it('lists the lanes beside the sections when the board has swimlanes, the current one checked', () => {
    const lanes = { items: [{ key: 'u1', label: 'Anna' }, { key: 'none', label: 'Unassigned' }], of: () => 'none' }
    const items = taskMenuItems(task, place({ lanes, can: { ...all, lane: true } }), t)
    const lane = items.find((i) => i.key === 'lane')!
    expect(keys(items).indexOf('lane')).toBe(keys(items).indexOf('section') + 1)
    expect(lane.children!.map((c) => [c.key, c.checked])).toEqual([['lane:u1', false], ['lane:none', true]])
    expect(readChoice('lane:u1', task, '2026-11-26')).toEqual({ kind: 'lane', lane: 'u1' })
    expect(keys(taskMenuItems(task, place({ can: { ...all, lane: true } }), t))).not.toContain('lane')
  })
})
