import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { HttpError } from '@/http'
import { useProjectBoard, type ProjectBoard } from './useProjectBoard'
import { forgetActors, noteActor } from './assigneeToasts'
import type { ProjectApi, TaskPayload } from './api'
import type { BoardTask, Section } from './types'

/* M7.2a (Figma 182:28746, rules 6 and 7): the assignee list is written optimistically with If-Match. */
const sections: Section[] = [{ id: 'S1', name: 'To do', position: 'F', is_done_column: false, wip_limit: null }]
const task = (id: string, over: Partial<BoardTask> = {}): BoardTask => ({
  id, title: id, assignee_sub: 'anna', assignees: ['anna', 'bence'], priority: 'none', start_on: null, due_on: null, due_at: null,
  completed: false, completed_at: null, version: 4, created_at: null, section_id: 'S1', position: 'F', subtasks: { total: 0, done: 0 }, ...over,
})

function fakeApi(over: Partial<ProjectApi> = {}): ProjectApi {
  return {
    board: vi.fn().mockResolvedValue({ role: 'editor', sections, tasks: [task('A')] }),
    updateTask: vi.fn(), setAssignees: vi.fn(), bulk: vi.fn(),
    ...over,
  } as unknown as ProjectApi
}
async function setup(api: ProjectApi): Promise<ProjectBoard> {
  let board!: ProjectBoard
  mount(defineComponent({ setup: () => ((board = useProjectBoard('P1', api)), () => h('div')) }), {
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
  await board.load()
  return board
}

beforeEach(() => {
  useToast().clear()
  forgetActors()
})

describe('setting the assignee list', () => {
  it('shows the new list and its primary at once, sends it with If-Match, keeps the server version', async () => {
    let resolve!: (v: unknown) => void
    const api = fakeApi({ setAssignees: vi.fn().mockReturnValue(new Promise((r) => (resolve = r))) })
    const board = await setup(api)

    const pending = board.setAssignees('A', ['bence', 'anna', 'kata'])
    expect(board.task('A')).toMatchObject({ assignees: ['bence', 'anna', 'kata'], assignee_sub: 'bence' })
    await vi.waitFor(() => expect(api.setAssignees).toHaveBeenCalled())
    expect(api.setAssignees).toHaveBeenCalledWith('A', 4, ['bence', 'anna', 'kata'], expect.objectContaining({ base: { assignees: ['anna', 'bence'] } }))
    resolve({ data: { ...task('A'), assignee_sub: 'bence', assignees: ['bence', 'anna', 'kata'], version: 5 } as TaskPayload })
    await pending
    expect(board.task('A')?.version).toBe(5)
  })

  it('a refusal puts the list back and offers Retry (danger toast that stays)', async () => {
    const setAssignees = vi.fn().mockRejectedValueOnce(new HttpError(500, null)).mockResolvedValueOnce({ data: { ...task('A'), assignees: ['anna', 'bence', 'kata'], version: 5 } })
    const board = await setup(fakeApi({ setAssignees }))

    await board.setAssignees('A', ['anna', 'bence', 'kata'])
    expect(board.task('A')).toMatchObject({ assignees: ['anna', 'bence'], assignee_sub: 'anna' })
    const toast = useToast().toasts[0]!
    expect(toast).toMatchObject({ variant: 'error', title: 'Couldn’t change assignees', description: 'The list was reverted. Try again.', duration: 0 })
    expect(toast.action?.label).toBe('Retry')

    toast.action!.onAction()
    await vi.waitFor(() => expect(setAssignees).toHaveBeenCalledTimes(2))
    await vi.waitFor(() => expect(board.task('A')?.assignees).toEqual(['anna', 'bence', 'kata']))
  })

  it('a private project’s non-member: back, and the toast says why', async () => {
    const board = await setup(fakeApi({ setAssignees: vi.fn().mockRejectedValue(new HttpError(422, 'assignee_cannot_see')) }))
    await board.setAssignees('A', ['anna', 'bence', 'kata'])
    expect(board.task('A')?.assignees).toEqual(['anna', 'bence'])
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error', description: 'Only members of this private project can be assigned.' })
  })

  it('a 409 keeps the latest list and names who changed it', async () => {
    const current = { ...task('A'), assignee_sub: 'kata', assignees: ['kata', 'anna'], version: 6 }
    const board = await setup(fakeApi({ setAssignees: vi.fn().mockRejectedValue(new HttpError(409, 'version_conflict', { current })) }))
    noteActor('A', 'Bence')

    await board.setAssignees('A', ['bence'])
    expect(board.task('A')).toMatchObject({ assignees: ['kata', 'anna'], assignee_sub: 'kata', version: 6 })
    expect(useToast().toasts[0]).toMatchObject({ variant: 'info', title: 'Assignees changed by Bence', description: 'Showing the latest list — your change wasn’t applied.' })
  })

  it('a 409 without a known author says “someone else”', async () => {
    const current = { ...task('A'), assignees: ['anna'], assignee_sub: 'anna', version: 6 }
    const board = await setup(fakeApi({ setAssignees: vi.fn().mockRejectedValue(new HttpError(409, 'version_conflict', { current })) }))
    await board.setAssignees('A', ['bence'])
    expect(useToast().toasts[0]).toMatchObject({ variant: 'info', title: 'Someone else changed the assignees' })
  })

  it('a second write waits for the first and carries its version (If-Match, rule 7)', async () => {
    const setAssignees = vi.fn()
      .mockResolvedValueOnce({ data: { ...task('A'), assignees: ['anna', 'bence', 'kata'], version: 5 } })
      .mockResolvedValueOnce({ data: { ...task('A'), assignees: ['kata', 'anna', 'bence'], assignee_sub: 'kata', version: 6 } })
    const board = await setup(fakeApi({ setAssignees }))
    void board.setAssignees('A', ['anna', 'bence', 'kata'])
    await board.setAssignees('A', ['kata', 'anna', 'bence'])
    expect(setAssignees.mock.calls.map((c) => c[1])).toEqual([4, 5])
  })

  it('a primary-only change (lanes, the old PATCH) keeps the others on screen', async () => {
    let resolve!: (v: unknown) => void
    const board = await setup(fakeApi({ updateTask: vi.fn().mockReturnValue(new Promise((r) => (resolve = r))) }))
    const pending = board.update('A', { assignee_sub: 'kata' })
    expect(board.task('A')?.assignees).toEqual(['kata', 'bence'])
    resolve({ data: { ...task('A'), assignee_sub: 'kata', assignees: ['kata', 'bence'], version: 5 } })
    await pending
  })

  it('a refused primary-only change puts the whole list back', async () => {
    const board = await setup(fakeApi({ updateTask: vi.fn().mockRejectedValue(new HttpError(500, null)) }))
    await board.update('A', { assignee_sub: null })
    expect(board.task('A')).toMatchObject({ assignee_sub: 'anna', assignees: ['anna', 'bence'] })
  })
})
