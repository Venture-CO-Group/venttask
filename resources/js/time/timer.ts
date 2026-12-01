import { onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { useUndo } from '@/composables/useUndo'
import { formatDuration } from './duration'
import { HttpError } from '@/http'
import { timeApi, type RunningTimer } from './api'

/**
 * M6.4 T5 (Figma 142:21718, dev note 2): my one running timer, shared by the topbar pill, the task
 * panel, the context menu and focus mode. Its start is the server's (the shell prop on every page,
 * after a reload or on another device), so it keeps running across page changes. Every change is
 * shown at once and jumps back with an error toast when refused (rule 6).
 */
export const timer = reactive<{
  current: RunningTimer | null
  /** M6.10 (Figma 155:26137): a start refused because my timer runs in another workspace — the panel shows the warning block for this task. */
  conflict: { taskId: string; title: string; slug: string } | null
  /** M6.10 (Figma 155:26239): the phone pill's pause — the time is booked, the pill stays to resume. */
  paused: { taskId: string; title: string; slug: string } | null
}>({ current: null, conflict: null, paused: null })

/** The shell gives the timer on every page load. */
export function setTimer(value: RunningTimer | null): void {
  timer.current = value
}

const listeners = new Set<() => void>()
/** Someone (another component) started or stopped the timer: read your totals again. */
export function onTimerChanged(listener: () => void): () => void {
  listeners.add(listener)
  return () => listeners.delete(listener)
}
function changed(): void {
  for (const listener of listeners) listener()
}

// One clock for everyone that shows a running time.
const now = ref(Date.now())
let users = 0
let handle: ReturnType<typeof setInterval> | null = null
/** The current time, ticking every second while a component shows it. */
export function useNow() {
  onMounted(() => {
    users++
    now.value = Date.now()
    handle ??= setInterval(() => (now.value = Date.now()), 1000)
  })
  onBeforeUnmount(() => {
    users--
    if (users <= 0 && handle) {
      clearInterval(handle)
      handle = null
      users = 0
    }
  })
  return now
}

export function elapsedSeconds(startedAt: string, nowMs: number): number {
  return Math.max(0, Math.floor((nowMs - Date.parse(startedAt)) / 1000))
}

export function useTimer() {
  const { t } = useI18n()
  const { toast } = useToast()
  const undo = useUndo()

  /**
   * Starts my timer on a task of this workspace (the one running here stops: dev note 2). `inline`:
   * the caller shows the "running elsewhere" block itself (the panel), so no toast.
   */
  async function start(slug: string, task: { id: string; title: string }, inline = false): Promise<boolean> {
    const before = timer.current
    timer.conflict = null
    timer.paused = null
    timer.current = { id: null, task_id: task.id, title: task.title, started_at: new Date().toISOString(), elsewhere: false }
    try {
      const { data } = await timeApi.start(slug, task.id)
      timer.current = { id: data.id, task_id: task.id, title: task.title, started_at: data.started_at ?? timer.current.started_at, elsewhere: false }
      changed()
      return true
    } catch (error) {
      timer.current = before
      if (error instanceof HttpError && error.code === 'timer_running_elsewhere') {
        timer.conflict = { taskId: task.id, title: task.title, slug }
        // The refusal says nothing of where; the block (or this toast) offers to switch.
        if (!inline) {
          toast({
            variant: 'error',
            title: t('time.timer.elsewhere'),
            action: { label: t('time.timer.stopAndStart'), onAction: () => void takeOver(slug, task) },
          })
        }
      } else {
        toast({ variant: 'error', title: t('time.timer.startFailed') })
      }
      return false
    }
  }

  /**
   * "Stop it & start here" (M6.10, Figma 155:26137): one call stops my timer in my other workspace
   * and starts it on this task; the toast says how long it ran and where, with an Undo.
   */
  async function takeOver(slug: string, task: { id: string; title: string }): Promise<boolean> {
    const before = timer.current
    timer.current = { id: null, task_id: task.id, title: task.title, started_at: new Date().toISOString(), elsewhere: false }
    try {
      const res = await timeApi.takeOver(slug, task.id)
      timer.current = { id: res.data.id, task_id: task.id, title: task.title, started_at: res.data.started_at ?? timer.current.started_at, elsewhere: false }
      timer.conflict = null
      changed()
      if (res.stopped && res.undo_token) {
        await loadNamespace('timetrack').catch(() => undefined)
        undo.offer({
          token: res.undo_token,
          title: t('timetrack.elsewhere.switched', { time: formatDuration(res.stopped.minutes, t), workspace: res.stopped.workspace }),
          onUndone: () => {
            timer.current = before
            changed()
          },
        })
      }
      return true
    } catch {
      timer.current = before
      toast({ variant: 'error', title: t('time.timer.startFailed') })
      return false
    }
  }

  /** Stops my timer wherever it runs. */
  async function stop(): Promise<boolean> {
    const before = timer.current
    timer.current = null
    try {
      await timeApi.stop()
      changed()
      return true
    } catch {
      timer.current = before
      toast({ variant: 'error', title: t('time.timer.stopFailed') })
      return false
    }
  }

  /** T, the panel's button, the context menu: start on this task, or stop when it runs on it. */
  function toggle(slug: string, task: { id: string; title: string }): Promise<boolean> {
    return timer.current?.task_id === task.id ? stop() : start(slug, task)
  }

  return { start, stop, toggle, takeOver }
}
