import { onBeforeUnmount, ref, watch, type Ref } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { onTimerChanged } from './timer'
import { formatDuration } from './duration'
import { timeApi, type EntryInput, type TaskTimeSummary, type TimeEntry } from './api'

/**
 * M6.4 T5: the open task's time (panel rows + time section). Changes show at once and jump back with
 * an error toast when refused (rule 6); deleting one's entry offers Undo (rule 4).
 */
export function useTaskTime(slug: () => string, taskId: Ref<string | null>) {
  const { t } = useI18n()
  const { toast } = useToast()
  const undo = useUndo()
  const summary = ref<TaskTimeSummary | null>(null)
  let asked = ''
  // Closing review (m6-time mobile flake): every local change bumps this; a reload that started
  // before the latest change is stale (an edit's reload answering after a delete brought it back).
  let changes = 0

  async function load(): Promise<void> {
    const id = taskId.value
    if (!id) return void (summary.value = null)
    asked = id
    const seen = changes
    try {
      const { data } = await timeApi.summary(slug(), id)
      if (asked === id && seen === changes) summary.value = data
    } catch (error) {
      if (asked !== id) return
      summary.value = null
      if (!(error instanceof HttpError && error.status === 404)) toast({ variant: 'error', title: t('time.toast.loadFailed') })
    }
  }
  watch(taskId, () => void load(), { immediate: true })
  onBeforeUnmount(onTimerChanged(() => void load()))

  /** A future day is said plainly (422 future_date); anything else is the general failure. */
  function refusal(error: unknown): string {
    return error instanceof HttpError && error.code === 'future_date' ? t('timetrack.form.future') : t('toast.saveFailed')
  }

  function applyTotals(delta: number): void {
    if (!summary.value) return
    summary.value.total_minutes += delta
    summary.value.task_minutes += delta
    summary.value.my_minutes += delta
  }

  async function log(input: EntryInput, minutes: number): Promise<boolean> {
    const id = taskId.value
    if (!id || !summary.value) return false
    changes++
    const temp: TimeEntry = { id: `tmp-${Date.now()}`, task_id: id, sub: '', name: '', mine: true, source: 'manual', spent_on: input.spent_on ?? '', started_at: input.started_at ?? null, ended_at: input.ended_at ?? null, minutes, running: false, note: input.note ?? null }
    summary.value.entries = [temp, ...summary.value.entries]
    applyTotals(minutes)
    try {
      await timeApi.log(slug(), id, input)
      await load()
      return true
    } catch (error) {
      if (summary.value) {
        summary.value.entries = summary.value.entries.filter((e) => e.id !== temp.id)
        applyTotals(-minutes)
      }
      toast({ variant: 'error', title: refusal(error) })
      return false
    }
  }

  async function update(entry: TimeEntry, input: EntryInput, minutes: number | null): Promise<boolean> {
    const id = taskId.value
    if (!id || !summary.value) return false
    changes++
    const before = { ...entry }
    const delta = minutes === null || entry.minutes === null ? 0 : minutes - entry.minutes
    Object.assign(entry, { ...input, minutes: minutes ?? entry.minutes })
    applyTotals(delta)
    try {
      await timeApi.update(slug(), id, entry.id, input)
      await load()
      return true
    } catch (error) {
      Object.assign(entry, before)
      applyTotals(-delta)
      toast({ variant: 'error', title: refusal(error) })
      return false
    }
  }

  async function remove(entry: TimeEntry): Promise<void> {
    const id = taskId.value
    if (!id || !summary.value) return
    changes++
    const list = summary.value.entries
    summary.value.entries = list.filter((e) => e.id !== entry.id)
    applyTotals(-(entry.minutes ?? 0))
    try {
      const { undo_token } = await timeApi.remove(slug(), id, entry.id)
      // M6.10 (Figma 155:26037, dev note 1 of 155:26242): "Time entry deleted (4 h 00 m)", Undo for 10 s.
      undo.offer({ token: undo_token, title: t('timetrack.deleted', { time: formatDuration(entry.minutes ?? 0, t) }), duration: 10_000, onUndone: () => void load() })
      if (entry.running) await load()
    } catch {
      if (summary.value) {
        summary.value.entries = list
        applyTotals(entry.minutes ?? 0)
      }
      toast({ variant: 'error', title: t('toast.saveFailed') })
    }
  }

  return { summary, load, log, update, remove }
}
