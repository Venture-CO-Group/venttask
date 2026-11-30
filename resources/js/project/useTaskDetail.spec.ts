import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { HttpError } from '@/http'
import { useTaskDetail, type TaskDetail } from './useTaskDetail'
import type { ProjectApi, TaskPayload } from './api'

const base: TaskPayload = {
  id: 'T', title: 'Hero copy', assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 1, created_at: null, position: 'V', subtasks: { total: 0, done: 0 },
  projects: [{ project_id: 'P1', project_name: 'Launch', section_id: 'S1', section_name: 'To do', position: 'V' }, { project_id: 'P2', project_name: 'Q4', section_id: null, position: 'k' }],
}

function setup(api: Partial<ProjectApi>, changed = vi.fn(), reload = vi.fn()): TaskDetail {
  let detail!: TaskDetail
  mount(defineComponent({ setup: () => ((detail = useTaskDetail({ getTask: vi.fn().mockResolvedValue({ data: base }), subtasks: vi.fn().mockResolvedValue({ data: [], next_cursor: null }), ...api } as unknown as ProjectApi, changed, reload)), () => h('div')) }), {
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
  return detail
}

beforeEach(() => useToast().clear())

describe('useTaskDetail (M1.3)', () => {
  it('says the task is gone (404) instead of showing a stale one, without an error toast', async () => {
    const d = setup({ getTask: vi.fn().mockRejectedValue(new HttpError(404, 'not_found')) })
    await d.open('T')
    expect(d.task.value).toBeNull()
    expect(d.missing.value).toBe(true)
    expect(useToast().toasts).toHaveLength(0)
  })

  it('saves a field at once and tells the board; a refusal puts it back with an error toast', async () => {
    const changed = vi.fn()
    const ok = setup({ updateTask: vi.fn().mockResolvedValue({ data: { ...base, priority: 'high', version: 2 } }) }, changed)
    await ok.open('T')
    const pending = ok.update({ priority: 'high' })
    expect(ok.task.value?.priority).toBe('high')
    await pending
    expect(changed).toHaveBeenCalledWith(expect.objectContaining({ priority: 'high', version: 2 }))

    const failing = setup({ updateTask: vi.fn().mockRejectedValue(new TypeError('offline')) })
    await failing.open('T')
    await failing.update({ title: 'Lost' })
    expect(failing.task.value?.title).toBe('Hero copy')
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error' })
  })

  it('sends quick edits one after the other with the newest version', async () => {
    const versions: number[] = []
    let server: TaskPayload = { ...base }
    const d = setup({ updateTask: vi.fn(async (_id: string, version: number, changes: object) => {
      versions.push(version)
      server = { ...server, ...changes, version: server.version + 1 }
      return { data: server }
    }) })
    await d.open('T')
    await Promise.all([d.update({ priority: 'high' }), d.update({ title: 'New' })])
    expect(versions).toEqual([1, 2])
    expect(d.task.value).toMatchObject({ priority: 'high', title: 'New', version: 3 })
  })

  it('removes the task from one project with an Undo toast, and explains when it is the last one', async () => {
    const d = setup({ removeFromProject: vi.fn().mockResolvedValue({ data: { ...base, projects: [base.projects![0]] }, undo_token: 'tok' }) })
    await d.open('T')
    await d.removeFromProject('P2')
    expect(d.task.value?.projects).toHaveLength(1)
    expect(useToast().toasts[0]).toMatchObject({ variant: 'undo', title: 'Removed from the project' })

    useToast().clear()
    const last = setup({ removeFromProject: vi.fn().mockRejectedValue(new HttpError(422, 'last_project')) })
    await last.open('T')
    await last.removeFromProject('P1')
    expect(last.task.value?.projects).toHaveLength(2)
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error', title: 'A task stays in at least one project you can see. Delete it instead.' })
  })

  it('when a queued save fails, only its own field jumps back — a later pending change stays, and fails on its own', async () => {
    let rejectA!: (e: unknown) => void
    let rejectB!: (e: unknown) => void
    const calls: unknown[] = []
    const d = setup({ updateTask: vi.fn((_id: string, _v: number, changes: object) => {
      calls.push(changes)
      return new Promise<{ data: TaskPayload }>((_, reject) => (calls.length === 1 ? (rejectA = reject) : (rejectB = reject)))
    }) })
    await d.open('T')
    const a = d.update({ priority: 'high' })
    const b = d.update({ title: 'New title' })
    expect(d.task.value).toMatchObject({ priority: 'high', title: 'New title' })
    await vi.waitFor(() => expect(calls).toHaveLength(1))

    rejectA(new TypeError('offline'))
    await vi.waitFor(() => expect(calls).toHaveLength(2))
    expect(d.task.value).toMatchObject({ priority: 'none', title: 'New title' })

    rejectB(new TypeError('offline'))
    await Promise.all([a, b])
    expect(d.task.value).toMatchObject({ priority: 'none', title: 'Hero copy' })
  })

  it('keeps a pending change on screen when an earlier save succeeds', async () => {
    let resolveA!: (v: unknown) => void
    let calls = 0
    const d = setup({ updateTask: vi.fn((_id: string, v: number, changes: object) => {
      calls++
      return calls === 1 ? new Promise<{ data: TaskPayload }>((r) => (resolveA = r as (v: unknown) => void)) : Promise.resolve({ data: { ...base, priority: 'high', ...changes, version: v + 1 } as TaskPayload })
    }) })
    await d.open('T')
    const a = d.update({ priority: 'high' })
    const b = d.update({ title: 'Typed meanwhile' })
    await vi.waitFor(() => expect(calls).toBe(1))
    resolveA({ data: { ...base, priority: 'high', version: 2 } })
    await a
    expect(d.task.value?.title).toBe('Typed meanwhile')
    await b
    expect(d.task.value).toMatchObject({ priority: 'high', title: 'Typed meanwhile', version: 3 })
  })

  it('queues subtask saves and takes the server state on 409', async () => {
    const { HttpError: E } = await import('@/http')
    const sub = { ...base, id: 'S', title: 'Sub', version: 4 }
    const d = setup({
      subtasks: vi.fn().mockResolvedValue({ data: [sub], next_cursor: null }),
      updateTask: vi.fn().mockRejectedValueOnce(new E(409, 'version_conflict', { current: { ...sub, title: 'Theirs', version: 5 } })),
    })
    await d.open('T')
    await d.updateSubtask('S', { completed: true })
    expect(d.subtasks.value[0]).toMatchObject({ title: 'Theirs', version: 5 })
    expect(useToast().toasts[0]?.variant).toBe('info')
  })
})

describe('useTaskDetail — someone else’s change (M1.5)', () => {
  it('shows their version, keeps my pending edit on top, and says who changed what', async () => {
    let calls = 0
    const getTask = vi.fn(async () => ({ data: calls++ === 0 ? base : { ...base, due_on: '2026-11-27', version: 2 } }))
    const d = setup({ getTask })
    await d.open('T')
    const fields = await d.refresh('Anna', true)
    expect(fields).toEqual(['due'])
    expect(d.task.value?.due_on).toBe('2026-11-27')
    expect(useToast().toasts[0]).toMatchObject({ variant: 'info', title: 'Anna changed the due date', description: 'Your edit was kept.' })
  })

  it('stays quiet when nothing a person sees changed, and says the task is gone when it was deleted', async () => {
    let calls = 0
    const getTask = vi.fn(async () => {
      if (calls++ < 2) return { data: base }
      throw new HttpError(404, 'not_found')
    })
    const d = setup({ getTask })
    await d.open('T')
    expect(await d.refresh('Anna')).toEqual([])
    expect(useToast().toasts).toHaveLength(0)
    await d.refresh('Anna')
    expect(d.missing.value).toBe(true)
  })

  it('sends a label / field write with the version my edits left, and adopts the version it answers (rule 7, M6.3)', async () => {
    const changed = vi.fn()
    const d = setup({ updateTask: vi.fn().mockResolvedValue({ data: { ...base, title: 'New', version: 2 } }) }, changed)
    await d.open('T')
    void d.update({ title: 'New' })
    const seen: number[] = []
    await d.versioned(async (version) => {
      seen.push(version)
      return { result: null, version: version + 1 }
    })
    // Queued after the title: it went with version 2, and the panel holds 3 now.
    expect(seen).toEqual([2])
    expect(d.task.value?.version).toBe(3)
    expect(changed).toHaveBeenLastCalledWith(expect.objectContaining({ version: 3 }))
  })

  it('takes the server\'s task on a 409 of such a write, says so, and lets the caller roll back', async () => {
    const d = setup({})
    await d.open('T')
    const conflict = new HttpError(409, 'version_conflict', { current: { ...base, title: 'Theirs', version: 5 } })
    await expect(d.versioned(async () => Promise.reject(conflict))).rejects.toBe(conflict)
    expect(d.task.value?.title).toBe('Theirs')
    expect(useToast().toasts[0]).toMatchObject({ variant: 'info' })
    // The queue goes on.
    await d.versioned(async (version) => ({ result: version, version }))
  })
})
