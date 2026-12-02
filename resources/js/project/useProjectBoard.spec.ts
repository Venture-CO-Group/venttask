import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { HttpError } from '@/http'
import { useProjectBoard, type ProjectBoard } from './useProjectBoard'
import type { ProjectApi, TaskPayload } from './api'
import type { BoardTask, Section } from './types'

const sections: Section[] = [
  { id: 'S1', name: 'To do', position: 'F', is_done_column: false, wip_limit: null },
  { id: 'S2', name: 'Done', position: 'V', is_done_column: true, wip_limit: null },
]
const task = (id: string, over: Partial<BoardTask> = {}): BoardTask => ({
  id, title: id, assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 1, created_at: null, section_id: 'S1', position: id === 'A' ? 'F' : id === 'B' ? 'V' : 'k',
  subtasks: { total: 0, done: 0 }, ...over,
})
const payload = (t: BoardTask, over: Partial<TaskPayload> = {}): { data: TaskPayload } => ({ data: { ...t, ...over } as TaskPayload })

function fakeApi(over: Partial<ProjectApi> = {}): ProjectApi {
  return {
    board: vi.fn().mockResolvedValue({ role: 'editor', sections, tasks: [task('A'), task('B'), task('C')] }),
    updateTask: vi.fn(), moveTask: vi.fn(), createTask: vi.fn(), deleteTask: vi.fn(), bulk: vi.fn(),
    createSection: vi.fn(), updateSection: vi.fn(), deleteSection: vi.fn(),
    preferences: vi.fn().mockResolvedValue({ data: {} }), savePreferences: vi.fn(), members: vi.fn().mockResolvedValue({ data: [] }),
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

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))
beforeEach(() => useToast().clear())

describe('useProjectBoard — optimistic changes (rule 6)', () => {
  it('shows a change at once and keeps the server version', async () => {
    let resolve!: (v: unknown) => void
    const api = fakeApi({ updateTask: vi.fn().mockReturnValue(new Promise((r) => (resolve = r))) })
    const board = await setup(api)

    const pending = board.update('A', { title: 'Renamed' })
    expect(board.task('A')?.title).toBe('Renamed')
    resolve(payload(task('A'), { title: 'Renamed', version: 2 }))
    await pending
    expect(board.task('A')?.version).toBe(2)
    expect(api.updateTask).toHaveBeenCalledWith('A', 1, { title: 'Renamed' }, expect.objectContaining({ label: expect.any(Object) }))
  })

  it('jumps back and says so when the server refuses', async () => {
    const board = await setup(fakeApi({ updateTask: vi.fn().mockRejectedValue(new HttpError(500, null)) }))

    await board.update('A', { title: 'Lost' })
    expect(board.task('A')?.title).toBe('A')
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error', title: 'Could not save. Your change was rolled back.' })
  })

  it('takes the current state on a 409 and tells the user', async () => {
    const current = { ...task('A'), title: 'Their title', version: 3 }
    const board = await setup(fakeApi({ updateTask: vi.fn().mockRejectedValue(new HttpError(409, 'version_conflict', { current })) }))

    await board.update('A', { title: 'Mine' })
    expect(board.task('A')).toMatchObject({ title: 'Their title', version: 3 })
    expect(useToast().toasts[0]).toMatchObject({ variant: 'info', title: 'Someone else changed this task. You see the latest version.' })
  })

  it('M7.5: with a notify of its own the write says nothing itself and tells the caller how it ended', async () => {
    const ok = await setup(fakeApi({ updateTask: vi.fn().mockResolvedValue(payload(task('A'), { due_on: '2026-12-09', version: 2 })) }))
    expect(await ok.update('A', { due_on: '2026-12-09' }, () => undefined)).toBe('ok')
    const refused = await setup(fakeApi({ updateTask: vi.fn().mockRejectedValue(new HttpError(500, null)) }))
    expect(await refused.update('A', { due_on: '2026-12-09' }, () => undefined)).toBe('failed')
    expect(refused.task('A')?.due_on).toBeNull()
    const current = { ...task('A'), due_on: '2026-12-20', version: 3 }
    const conflict = await setup(fakeApi({ updateTask: vi.fn().mockRejectedValue(new HttpError(409, 'version_conflict', { current })) }))
    expect(await conflict.update('A', { due_on: '2026-12-09' }, () => undefined)).toBe('conflict')
    expect(conflict.task('A')?.due_on).toBe('2026-12-20')
    expect(useToast().toasts).toHaveLength(0)
  })

  it('M7.5: a failed first read is a state a view can show (with Retry)', async () => {
    const api = fakeApi({ board: vi.fn().mockRejectedValueOnce(new HttpError(500, null)).mockResolvedValue({ role: 'editor', sections, tasks: [] }) })
    const board = await setup(api)
    expect(board.failed.value).toBe(true)
    await board.load()
    expect(board.failed.value).toBe(false)
  })

  it('moves a task at once into its new place, then takes the server key', async () => {
    const api = fakeApi({ moveTask: vi.fn().mockImplementation(async (id: string) => payload(task(id), { projects: [{ project_id: 'P1', section_id: 'S1', position: 'Q' }], version: 1 })) })
    const board = await setup(api)

    const pending = board.move('C', 'S1', { afterId: 'A' })
    expect(board.ordered('S1').map((t) => t.id)).toEqual(['A', 'C', 'B'])
    await pending
    expect(board.task('C')?.position).toBe('Q')
    expect(api.moveTask).toHaveBeenCalledWith('C', { project_id: 'P1', section_id: 'S1', after_id: 'A', before_id: null }, expect.objectContaining({ label: expect.any(Object) }))
  })

  it('completes a task dropped into the done column at once, and rolls the move back on failure', async () => {
    let reject!: (e: unknown) => void
    const board = await setup(fakeApi({ moveTask: vi.fn().mockReturnValue(new Promise((_, r) => (reject = r))) }))

    const pending = board.move('A', 'S2', {})
    expect(board.task('A')).toMatchObject({ section_id: 'S2', completed: true })
    reject(new TypeError('offline'))
    await pending
    expect(board.task('A')).toMatchObject({ section_id: 'S1', completed: false, position: 'F' })
    expect(useToast().toasts[0]?.variant).toBe('error')
  })

  it('adds a task at the end of its section at once and swaps in the saved one', async () => {
    const created = task('NEW', { title: 'Fresh', position: 'z' })
    const board = await setup(fakeApi({ createTask: vi.fn().mockResolvedValue(payload(created, { projects: [{ project_id: 'P1', section_id: 'S1', position: 'z' }] })) }))

    const pending = board.create('S1', 'Fresh')
    expect(board.ordered('S1').at(-1)?.title).toBe('Fresh')
    await pending
    expect(board.ordered('S1').map((t) => t.id)).toEqual(['A', 'B', 'C', 'NEW'])
  })

  it('deletes at once and offers an Undo', async () => {
    const board = await setup(fakeApi({ deleteTask: vi.fn().mockResolvedValue({ undo_token: 'tok' }) }))

    await board.remove('B')
    expect(board.task('B')).toBeUndefined()
    expect(useToast().toasts[0]).toMatchObject({ variant: 'undo', title: 'Task deleted', duration: 8000 })
  })

  it('applies a bulk change at once, one toast with one Undo; rolls every task back on failure', async () => {
    const ok = await setup(fakeApi({ bulk: vi.fn().mockResolvedValue({ data: { count: 2 }, undo_token: 'tok' }) }))
    await ok.bulk('priority', ['A', 'B'], { priority: 'high' })
    expect([ok.task('A')?.priority, ok.task('B')?.priority]).toEqual(['high', 'high'])
    expect(useToast().toasts).toHaveLength(1)
    expect(useToast().toasts[0]).toMatchObject({ variant: 'undo', title: '2 tasks changed' })

    useToast().clear()
    const failing = await setup(fakeApi({ bulk: vi.fn().mockRejectedValue(new HttpError(404, 'not_found')) }))
    await failing.bulk('delete', ['A', 'B'])
    expect(failing.task('A')).toBeDefined()
    expect(useToast().toasts[0]?.variant).toBe('error')
  })

  it('counts open tasks against a WIP limit', async () => {
    const board = await setup(fakeApi())
    board.sections.value[0]!.wip_limit = 2
    expect(board.overLimit('S1')).toBe(true)
    board.sections.value[0]!.wip_limit = 3
    expect(board.overLimit('S1')).toBe(false)
    await flush()
  })

  it('sends quick successive edits one after the other, each with the version the last answer gave', async () => {
    const calls: [string, number, unknown][] = []
    let version = 1
    const api = fakeApi({
      updateTask: vi.fn(async (id: string, v: number, changes: Record<string, unknown>) => {
        calls.push([id, v, changes])
        version++
        return payload(task('A'), { ...(changes as object), version })
      }),
    })
    const board = await setup(api)

    const first = board.update('A', { priority: 'high' })
    const second = board.update('A', { assignee_sub: 'ann' })
    await Promise.all([first, second])

    expect(calls.map((c) => c[1])).toEqual([1, 2])
    expect(useToast().toasts).toHaveLength(0)
  })

  it('gives a freshly created task its saved id on the reactive row', async () => {
    const created = task('NEW', { title: 'Fresh', position: 'z' })
    const board = await setup(fakeApi({ createTask: vi.fn().mockResolvedValue(payload(created, { projects: [{ project_id: 'P1', section_id: 'S1', position: 'z' }] })) }))
    await board.create('S1', 'Fresh')
    expect(board.task('NEW')?.title).toBe('Fresh')
    expect(board.tasks.value.some((x) => x.id.startsWith('tmp-'))).toBe(false)
  })

  it('B5: “New task” right after opening — a board read already on its way does not make it vanish, once', async () => {
    const created = task('NEW', { title: 'Untitled task', position: '0' })
    let answer!: (v: unknown) => void
    const api = fakeApi({ createTask: vi.fn().mockResolvedValue(payload(created, { projects: [{ project_id: 'P1', section_id: 'S1', position: '0' }] })) })
    const board = await setup(api)
    ;(api.board as ReturnType<typeof vi.fn>).mockImplementationOnce(() => new Promise((r) => (answer = r)))
    const reading = board.load(true)
    await board.create('S1', 'Untitled task', { before_id: 'A' })
    answer({ role: 'editor', sections, tasks: [task('A'), task('B'), task('C')] }) // read before the create
    await reading
    expect(board.task('NEW')?.title).toBe('Untitled task')
    expect(board.ordered('S1').map((x) => x.id)).toEqual(['NEW', 'A', 'B', 'C'])
    await board.load(true) // the next read is the truth
    expect(board.task('NEW')).toBeUndefined()
  })
})

describe('useProjectBoard — someone else’s change (M1.5, ADR-0012)', () => {
  const change = (id: string, over: Record<string, string> = {}) => ({ type: 'task' as const, id, change: 'updated', actor: 'anna', workspace_id: 'W', ...over })
  const placed = (t: BoardTask, over: Partial<TaskPayload> = {}) => payload(t, { projects: [{ project_id: 'P1', section_id: t.section_id, position: t.position }], ...over } as Partial<TaskPayload>)

  it('reads a changed task again and shows it — once for a burst', async () => {
    const getTask = vi.fn().mockResolvedValue(placed(task('A', { title: 'Theirs', version: 3 })))
    const board = await setup(fakeApi({ getTask }))
    await Promise.all([board.remote(change('A')), board.remote(change('A'))])
    expect(board.task('A')).toMatchObject({ title: 'Theirs', version: 3 })
    expect(getTask).toHaveBeenCalledTimes(1)
  })

  it('adds a task that arrived here, drops one that left, was deleted or became invisible', async () => {
    const getTask = vi.fn(async (id: string) => {
      if (id === 'N') return placed(task('N', { title: 'New one' }))
      if (id === 'A') return payload(task('A'), { projects: [{ project_id: 'P9', section_id: null, position: 'k' }] } as Partial<TaskPayload>)
      throw new HttpError(404, 'not_found')
    })
    const board = await setup(fakeApi({ getTask }))
    await Promise.all([board.remote(change('N', { change: 'created' })), board.remote(change('A')), board.remote(change('B', { change: 'deleted' }))])
    expect(board.tasks.value.map((x) => x.id).sort()).toEqual(['C', 'N'])
  })

  it('updates the parent’s counter when a subtask changes', async () => {
    const getTask = vi.fn(async (id: string) => (id === 'S' ? payload(task('S'), { parent_id: 'A' }) : placed(task('A', { subtasks: { total: 1, done: 1 } }))))
    const board = await setup(fakeApi({ getTask }))
    await board.remote(change('S'))
    expect(board.task('A')?.subtasks).toEqual({ total: 1, done: 1 })
  })

  it('reads the board again quietly when the sections changed', async () => {
    const api = fakeApi()
    const board = await setup(api)
    await board.remote({ type: 'project', id: 'P1', change: 'sections', actor: 'anna', workspace_id: 'W' })
    expect(api.board).toHaveBeenCalledTimes(2)
    expect(board.loading.value).toBe(false)
  })
})

describe('useProjectBoard — offline edits stay on top (M1.5)', () => {
  it('does not let a late re-read undo an edit that waits in the offline queue', async () => {
    const { queued } = await import('@/offline/queue')
    queued.value = [{ id: 'q', method: 'PATCH', url: '/api/v1/w/a/tasks/A', body: { completed: true }, headers: {}, label: { key: 'x' }, queuedAt: '', owner: 'me' }]
    const getTask = vi.fn().mockResolvedValue({ data: { ...task('A'), projects: [{ project_id: 'P1', section_id: 'S1', position: 'F' }] } })
    const board = await setup(fakeApi({ getTask }))
    expect(board.task('A')?.completed).toBe(true) // after load
    await board.remote({ type: 'task', id: 'A', change: 'updated', actor: 'anna', workspace_id: 'W' })
    expect(board.task('A')?.completed).toBe(true) // after a re-read
    queued.value = []
  })
})
