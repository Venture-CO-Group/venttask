import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { setTimer, timer, useTimer } from './timer'

/** M6.4 T5 (dev note 2): one timer, shown at once, back with an error toast when refused (rule 6). */
let answer: (url: string, init: RequestInit) => Response
const calls: string[] = []
beforeEach(() => {
  calls.length = 0
  useToast().clear()
  setTimer(null)
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push(`${init.method} ${url}`)
    return answer(url, init)
  }))
})
afterEach(() => vi.unstubAllGlobals())
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status })

function api() {
  let result!: ReturnType<typeof useTimer>
  mount(defineComponent({ setup: () => ((result = useTimer()), () => h('div')) }), { global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })
  return result
}

describe('useTimer', () => {
  it('starts at once on the task and keeps the server\'s start', async () => {
    answer = () => json({ data: { id: 'E1', started_at: '2026-11-30T10:00:00Z' } }, 201)
    const pending = api().start('alpha', { id: 'T1', title: 'Hero copy' })
    expect(timer.current?.task_id).toBe('T1')
    expect(await pending).toBe(true)
    expect(timer.current).toMatchObject({ id: 'E1', task_id: 'T1', title: 'Hero copy', started_at: '2026-11-30T10:00:00Z', elsewhere: false })
    expect(calls).toEqual(['POST /api/v1/w/alpha/tasks/T1/timer'])
  })

  it('jumps back and says only "running elsewhere" — "Stop it & start here" switches in one call (M6.10)', async () => {
    setTimer({ id: null, task_id: null, title: null, started_at: '2026-11-30T09:00:00Z', elsewhere: true })
    answer = (url) => (url.endsWith('/timer') ? json({ message: 'A timer is running elsewhere.', code: 'timer_running_elsewhere' }, 409) : json({ data: { stopped: true } }))
    const timers = api()
    expect(await timers.start('alpha', { id: 'T1', title: 'Hero copy' })).toBe(false)
    expect(timer.current?.elsewhere).toBe(true)
    const toast = useToast().toasts.at(-1)
    expect(toast?.title).toBe('A timer is running elsewhere.')
    expect(timer.conflict).toMatchObject({ taskId: 'T1', slug: 'alpha' })
    answer = () => json({ data: { id: 'E2', task_id: 'T1', started_at: '2026-11-30T10:00:00Z' }, stopped: { minutes: 72, workspace: 'Venture Co' }, undo_token: 'U1' }, 201)
    toast?.action?.onAction()
    await flushPromises()
    expect(calls.at(-1)).toBe('POST /api/v1/w/alpha/tasks/T1/timer/take-over')
    expect(timer.current?.task_id).toBe('T1')
    expect(timer.conflict).toBeNull()
    // The toast says how long and where, with an Undo.
    await vi.waitFor(() => expect(useToast().toasts.at(-1)?.variant).toBe('undo'))
  })

  it('stops at once and comes back when the stop is refused', async () => {
    setTimer({ id: 'E1', task_id: 'T1', title: 'Hero copy', started_at: '2026-11-30T10:00:00Z', elsewhere: false })
    answer = () => json({ message: 'no' }, 500)
    const timers = api()
    const pending = timers.toggle('alpha', { id: 'T1', title: 'Hero copy' })
    expect(timer.current).toBeNull()
    expect(await pending).toBe(false)
    expect(timer.current?.id).toBe('E1')
    expect(useToast().toasts.at(-1)?.variant).toBe('error')
  })
})
