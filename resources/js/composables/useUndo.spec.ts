import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo, type UndoApi } from './useUndo'

function setup(post: (url: string) => Promise<unknown>): UndoApi {
  let api!: UndoApi
  mount(defineComponent({ setup: () => ((api = useUndo(post)), () => h('div')) }), {
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
  return api
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

beforeEach(() => useToast().clear())
afterEach(() => vi.useRealTimers())

describe('useUndo', () => {
  it('offers an 8 s Undo toast and redeems the token through the API', async () => {
    const post = vi.fn().mockResolvedValue({ undone: true })
    const onUndone = vi.fn()
    const undo = setup(post)
    const { toasts, act } = useToast()

    undo.offer({ token: 'tok_1', title: 'Task deleted', onUndone })

    expect(toasts).toHaveLength(1)
    expect(toasts[0]).toMatchObject({ title: 'Task deleted', variant: 'undo', duration: 8000 })
    expect(toasts[0]!.action?.label).toBe('Undo')
    act(toasts[0]!.id)
    await flush()
    expect(post).toHaveBeenCalledWith('/api/v1/undo/tok_1')
    expect(onUndone).toHaveBeenCalledOnce()
  })

  it('merges undo offers of the same kind, one Undo redeems every token', async () => {
    const post = vi.fn().mockResolvedValue({ undone: true })
    const undo = setup(post)
    const { toasts, act } = useToast()
    const moved = (count: number) => ({ title: `${count} tasks moved` })

    undo.offer({ token: 'a', title: '1 task moved', coalesce: { key: 'tasks.moved', render: moved } })
    undo.offer({ token: 'b', title: '1 task moved', coalesce: { key: 'tasks.moved', render: moved } })

    expect(toasts).toHaveLength(1)
    expect(toasts[0]!.title).toBe('2 tasks moved')
    act(toasts[0]!.id)
    await flush()
    expect(post.mock.calls.map((c) => c[0])).toEqual(['/api/v1/undo/b', '/api/v1/undo/a'])
  })

  it('says so when the undo window has passed (410), never silently', async () => {
    const undo = setup(vi.fn().mockRejectedValue(new HttpError(410, 'undo_expired')))
    const { toasts, act } = useToast()
    undo.offer({ token: 'old', title: 'Task deleted' })
    act(toasts[0]!.id)
    await flush()
    expect(toasts).toHaveLength(1)
    expect(toasts[0]).toMatchObject({ variant: 'error', title: 'Too late to undo. The change is kept.' })
  })

  it('offers Retry when the undo request fails for another reason', async () => {
    const post = vi.fn().mockRejectedValueOnce(new TypeError('network')).mockResolvedValueOnce({ undone: true })
    const undo = setup(post)
    const { toasts, act } = useToast()
    undo.offer({ token: 't', title: 'Task deleted' })
    act(toasts[0]!.id)
    await flush()
    expect(toasts[0]).toMatchObject({ variant: 'error', title: 'Could not undo. Check your connection and try again.' })
    expect(toasts[0]!.action?.label).toBe('Retry')
    act(toasts[0]!.id)
    await flush()
    expect(post).toHaveBeenCalledTimes(2)
    expect(toasts).toHaveLength(0)
  })

  it('asks for a reload when the session expired (419), instead of a Retry that cannot work', async () => {
    const undo = setup(vi.fn().mockRejectedValue(new HttpError(419, null)))
    const { toasts, act } = useToast()
    undo.offer({ token: 't', title: 'Task deleted' })
    act(toasts[0]!.id)
    await flush()
    expect(toasts[0]).toMatchObject({ variant: 'error', title: 'Your session expired. Reload the page to continue.' })
    expect(toasts[0]!.action?.label).toBe('Reload')
  })

  it('undoes the latest offer from the keyboard while its toast is visible', async () => {
    const post = vi.fn().mockResolvedValue({ undone: true })
    const undo = setup(post)
    undo.offer({ token: 'kbd', title: 'Task deleted' })
    expect(undo.undoLatest()).toBe(true)
    await flush()
    expect(post).toHaveBeenCalledWith('/api/v1/undo/kbd')
    expect(undo.undoLatest()).toBe(false)
  })

  it('does nothing from the keyboard once the toast is gone', () => {
    vi.useFakeTimers()
    const post = vi.fn()
    const undo = setup(post)
    undo.offer({ token: 'gone', title: 'Task deleted' })
    vi.advanceTimersByTime(8001)
    expect(undo.undoLatest()).toBe(false)
    expect(post).not.toHaveBeenCalled()
  })
})
