import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, ref } from 'vue'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { HttpError } from '@/http'
import type { ProjectExtras } from '@/fields/api'
import type { ProjectBoard, WriteNotify } from '../useProjectBoard'
import type { BoardTask } from '../types'
import { useTableEdits } from './useTableEdits'

const toasts: { variant?: string; title?: string; action?: { label: string; onAction: () => void } }[] = []
vi.mock('@venture-co-group/ui', async (original) => ({ ...(await original<object>()), useToast: () => ({ toast: (t: (typeof toasts)[number]) => toasts.push(t) }) }))

const setLabels = vi.fn()
const setValue = vi.fn()
vi.mock('@/fields/api', async (original) => ({ ...(await original<object>()), fieldsApi: () => ({ setLabels, setValue }) }))

const F1 = '01J0000000000000000000000A'
const task: BoardTask = {
  id: 'a', title: 'A', assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 3, created_at: null, section_id: 'S1', position: 'a', subtasks: { total: 0, done: 0 },
}

function harness() {
  const row = ref<BoardTask>({ ...task })
  const extras = ref<ProjectExtras>({ fields: [], values: { a: { [F1]: 1 } }, labels: { a: ['L1'] }, editable: true })
  const updates: { changes: Record<string, unknown>; notify?: WriteNotify }[] = []
  const reloads = vi.fn(async () => undefined)
  let line = Promise.resolve()
  const board = {
    task: (id: string) => (id === 'a' ? row.value : undefined),
    update: (_id: string, changes: Record<string, unknown>, notify?: WriteNotify) => {
      updates.push({ changes, notify })
      return Promise.resolve()
    },
    applyServer: (data: { version: number; priority?: string }) => Object.assign(row.value, data),
    queued: <T,>(_id: string, write: () => Promise<T>) => {
      const run = line.then(write)
      line = run.then(() => undefined, () => undefined)
      return run
    },
  } as unknown as ProjectBoard
  let edits!: ReturnType<typeof useTableEdits>
  mount(defineComponent({ setup() { edits = useTableEdits({ board, slug: 'acme', extras, columnName: (k) => (k === 'labels' ? 'Labels' : k), reloadExtras: reloads }); return () => null } }), {
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
  return { edits, row, extras, updates, reloads }
}

beforeAll(() => loadNamespace('table'))
beforeEach(() => {
  toasts.length = 0
  setLabels.mockReset()
  setValue.mockReset()
})

describe('useTableEdits (dev note 2)', () => {
  it('a refused task write: the board reverts it, the toast names the column and Retry sends it again', () => {
    const { edits, updates } = harness()
    edits.edit('a', 'priority', 'high')
    expect(updates[0]!.changes).toEqual({ priority: 'high' })
    updates[0]!.notify!('error', new Error('500'))
    expect(toasts[0]).toMatchObject({ variant: 'error', title: 'Couldn’t save “priority”' })
    toasts[0]!.action!.onAction()
    expect(updates[1]!.changes).toEqual({ priority: 'high' })
    updates[1]!.notify!('conflict', new Error('409'))
    expect(toasts[1]).toMatchObject({ variant: 'info' })
  })

  it('labels: shown at once; a refusal puts back only that cell, with Retry', async () => {
    const { edits, extras } = harness()
    setLabels.mockRejectedValueOnce(new HttpError(500, 'server_error', { message: 'x' }))
    edits.edit('a', 'labels', ['L1', 'L2'])
    expect(extras.value.labels.a).toEqual(['L1', 'L2'])
    await vi.waitFor(() => expect(toasts).toHaveLength(1))
    expect(extras.value.labels.a).toEqual(['L1'])
    expect(extras.value.values.a![F1]).toBe(1) // the field value next to it is untouched
    expect(toasts[0]).toMatchObject({ variant: 'error', title: 'Couldn’t save “Labels”' })
  })

  it('two quick ticks go one after another: the second sends the version the first answered (rule 7)', async () => {
    const { edits, row } = harness()
    setLabels.mockResolvedValueOnce({ data: [], meta: { version: 4 } }).mockResolvedValueOnce({ data: [], meta: { version: 5 } })
    edits.edit('a', 'labels', ['L1', 'L2'])
    edits.edit('a', 'labels', ['L1', 'L2', 'L3'])
    await vi.waitFor(() => expect(setLabels).toHaveBeenCalledTimes(2))
    expect(setLabels.mock.calls.map((c) => c[2])).toEqual([3, 4])
    await vi.waitFor(() => expect(row.value.version).toBe(5))
    expect(toasts).toHaveLength(0)
  })

  it('a 409 on a field keeps the newer server state, says so and reads the values again', async () => {
    const { edits, row, reloads } = harness()
    setValue.mockRejectedValueOnce(new HttpError(409, 'version_conflict', { message: 'conflict', current: { ...task, version: 9 } }))
    edits.edit('a', `field:${F1}`, 2)
    await vi.waitFor(() => expect(reloads).toHaveBeenCalled())
    expect(row.value.version).toBe(9)
    expect(toasts[0]).toMatchObject({ variant: 'info' })
  })
})
