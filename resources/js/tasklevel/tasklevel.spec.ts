import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { HttpError } from '@/http'
import { useTaskDetail } from '@/project/useTaskDetail'
import type { ProjectApi, TaskPayload } from '@/project/api'
import TaskLead from './TaskLead.vue'
import ApprovalBar from './ApprovalBar.vue'
import ApprovalBadge from './ApprovalBadge.vue'
import { useTaskLevel, type TaskLevel } from './useTaskLevel'

enableAutoUnmount(afterEach)
const global = { provide: { [I18N_KEY as symbol]: createI18n('en') } }
beforeEach(() => useToast().clear())

const base: TaskPayload = {
  id: 'T', title: 'Sign off', assignee_sub: 'me', priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 3, created_at: null, position: 'V', type: 'approval', approval_status: 'pending', created_by: 'anna',
}

describe('TaskLead (Figma 138:18615 dev note 1)', () => {
  it('completes a task and a milestone, but an approval opens its decision', async () => {
    const milestone = mount(TaskLead, { props: { task: { title: 'Beta', completed: false, type: 'milestone' } }, global })
    expect(milestone.find('.lead__diamond').exists()).toBe(true)
    expect(milestone.attributes('aria-label')).toBe('Complete milestone “Beta”')
    await milestone.trigger('click')
    expect(milestone.emitted('toggle')).toHaveLength(1)

    const approval = mount(TaskLead, { props: { task: { title: 'Sign off', completed: false, type: 'approval' } }, global })
    expect(approval.attributes('role')).toBeUndefined()
    await approval.trigger('click')
    expect(approval.emitted('decide')).toHaveLength(1)
    expect(approval.emitted('toggle')).toBeUndefined()
  })

  it('shows "Waiting for you" to the assignee and the status to others', () => {
    expect(mount(ApprovalBadge, { props: { task: base, me: 'me' }, global }).text()).toBe('Waiting for you')
    expect(mount(ApprovalBadge, { props: { task: base, me: 'other' }, global }).text()).toBe('Waiting for approval')
    expect(mount(ApprovalBadge, { props: { task: { ...base, approval_status: 'rejected' }, me: 'me' }, global }).attributes('data-tone')).toBe('danger')
  })
})

describe('ApprovalBar (Figma 138:18792)', () => {
  it('asks for an optional one-line comment, then posts the decision', async () => {
    const w = mount(ApprovalBar, { props: { requester: 'Anna Kovács', due: 'Nov 28' }, global, attachTo: document.body })
    expect(w.text()).toContain('Anna Kovács asked you to approve this · due Nov 28')
    await w.get('[data-testid=approval-changes]').trigger('click')
    await w.get('[data-testid=approval-comment]').setValue('Shorter, please.')
    await w.get('form').trigger('submit')
    expect(w.emitted('decide')).toEqual([['changes_requested', 'Shorter, please.']])
  })
})

function setup(api: Partial<ProjectApi>): { level: TaskLevel; detail: ReturnType<typeof useTaskDetail>; reload: ReturnType<typeof vi.fn> } {
  let level!: TaskLevel
  let detail!: ReturnType<typeof useTaskDetail>
  const reload = vi.fn()
  mount(defineComponent({
    setup: () => {
      detail = useTaskDetail({ getTask: vi.fn().mockResolvedValue({ data: base }), subtasks: vi.fn().mockResolvedValue({ data: [], next_cursor: null }), ...api } as unknown as ProjectApi, () => undefined, reload)
      level = useTaskLevel({ getTask: vi.fn().mockResolvedValue({ data: base }), ...api } as unknown as ProjectApi, detail, { reload, open: vi.fn() })
      return () => h('div')
    },
  }), { global })
  return { level, detail, reload }
}

describe('useTaskLevel (rule 6: optimistic, back on a refusal)', () => {
  it('shows the decision at once and puts it back with an error toast when refused', async () => {
    const decideApproval = vi.fn().mockRejectedValue(new HttpError(403, 'forbidden'))
    const { level, detail } = setup({ decideApproval })
    await detail.open('T')
    const pending = level.decide('approved')
    expect(detail.task.value).toMatchObject({ approval_status: 'approved', completed: true })
    await pending
    expect(decideApproval).toHaveBeenCalledWith('T', 3, 'approved', undefined)
    expect(detail.task.value).toMatchObject({ approval_status: 'pending', completed: false })
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error' })
  })

  it('converts with If-Match and offers an Undo', async () => {
    const convertTask = vi.fn().mockResolvedValue({ data: { ...base, type: 'milestone', approval_status: null }, undo_token: 'u1' })
    const { level, detail, reload } = setup({ convertTask })
    await detail.open('T')
    expect(await level.convert('milestone')).toBe(true)
    expect(convertTask).toHaveBeenCalledWith('T', 3, 'milestone', undefined)
    expect(reload).toHaveBeenCalled()
    await nextTick()
    expect(useToast().toasts.some((x) => x.title === 'Converted to a milestone')).toBe(true)
  })

  it('names a known refusal (a parent from another project)', async () => {
    const { level, detail } = setup({ convertTask: vi.fn().mockRejectedValue(new HttpError(422, 'parent_not_shared')) })
    await detail.open('T')
    await level.convert('subtask', 'P')
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error', title: 'The parent must be a task of the same project.' })
  })

  it('adds a reminder at once and takes it away when the server refuses', async () => {
    const { level, detail } = setup({ addReminder: vi.fn().mockRejectedValue(new HttpError(422, 'reminder_in_past')) })
    await detail.open('T')
    const pending = level.remind('2026-11-27T08:00:00Z')
    expect(detail.task.value?.reminders).toHaveLength(1)
    await pending
    expect(detail.task.value?.reminders).toHaveLength(0)
    expect(useToast().toasts[0]).toMatchObject({ title: 'Pick a moment in the future.' })
  })
})
