import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import type { ProjectApi, TaskPayload } from '@/project/api'
import type { TaskDetail } from '@/project/useTaskDetail'
import type { Decision, Reminder, TaskType } from './kinds'
import { dropUndo, keepUndo } from './approvalUndo'

/**
 * M6.2 part A actions of the open task (spec 23.2): convert, the approval decision, duplicate,
 * follow-up, my reminders. Optimistic where the answer is predictable (rule 6): the panel shows the
 * change at once and jumps back with an error toast on a refusal; a 409 takes the server's task.
 * Part B's context menu calls the same API (project/api.ts).
 */
export function useTaskLevel(api: ProjectApi, detail: TaskDetail, hooks: { reload: () => void; open: (id: string) => void; me?: () => string }) {
  const { t } = useI18n()
  const { toast } = useToast()
  const undo = useUndo()

  function failed(error: unknown, fallback = 'toast.saveFailed'): void {
    if (error instanceof HttpError && error.status === 409) {
      toast({ variant: 'info', title: t('project.toast.conflict') })
      return
    }
    const code = error instanceof HttpError ? error.code : undefined
    const known = code && ['parent_not_shared', 'parent_in_subtree', 'start_after_due', 'reminder_in_past', 'too_many_reminders', 'not_an_approval', 'cover_not_allowed', 'approval_already_decided'].includes(code)
    // M7.2a: another assignee decided first — said as news, not as a failure (the panel reads it again).
    toast({ variant: code === 'approval_already_decided' ? 'info' : 'error', title: t(known ? `tasklevel.errors.${code}` : fallback) })
  }

  /** Puts the server's task in the panel (a 409 answer carries it too). */
  async function settle(id: string, error?: unknown): Promise<void> {
    if (error instanceof HttpError && (error.status === 409 || error.code === 'approval_already_decided')) {
      await detail.open(id)
      return
    }
    if (error === undefined) await detail.open(id)
  }

  async function convert(to: TaskType | 'subtask', parentId?: string): Promise<boolean> {
    const task = detail.task.value
    if (!task) return false
    const before = task
    if (to !== 'subtask') {
      detail.task.value = { ...task, type: to === 'task' && task.parent_id ? task.type : to, approval_status: to === 'approval' ? (task.approval_status ?? 'pending') : null }
    }
    try {
      const result = await api.convertTask(task.id, task.version, to, parentId)
      await settle(task.id)
      hooks.reload()
      undo.offer({ token: result.undo_token, title: t(`tasklevel.convert.done.${to}`), onUndone: () => void detail.open(task.id).then(hooks.reload) })
      return true
    } catch (error) {
      detail.task.value = before
      failed(error)
      await settle(task.id, error)
      return false
    }
  }

  async function decide(decision: Decision, comment?: string): Promise<boolean> {
    const task = detail.task.value
    if (!task) return false
    const before = task
    detail.task.value = { ...task, approval_status: decision, completed: decision === 'approved', approval_decided_by: hooks.me?.() || task.assignee_sub || null, approval_decided_at: new Date().toISOString(), approval_comment: comment || null }
    try {
      const { undo_token } = await api.decideApproval(task.id, task.version, decision, comment)
      await settle(task.id)
      hooks.reload()
      // M6.10 (Figma 153:25790): Undo in the toast, and on the decision line for the server's 60 s.
      keepUndo(task.id, undo_token)
      undo.offer({ token: undo_token, title: t(`tasklevel.approval.decided.${decision}`), onUndone: () => { dropUndo(task.id); void detail.open(task.id).then(hooks.reload) } })
      return true
    } catch (error) {
      detail.task.value = before
      failed(error)
      await settle(task.id, error)
      return false
    }
  }

  /** M6.10: the decision line's Undo (the token kept for the server's 60 s window). */
  async function takeBack(token: string): Promise<void> {
    const task = detail.task.value
    if (!task) return
    dropUndo(task.id)
    await undo.redeem(token, () => void detail.open(task.id).then(hooks.reload))
  }

  /** M6.10 (Figma 153:25790): the requester asks for the decision again. */
  async function askAgain(): Promise<void> {
    const task = detail.task.value
    if (!task) return
    const before = task
    detail.task.value = { ...task, approval_status: 'pending', approval_decided_by: null, approval_decided_at: null, approval_comment: null }
    try {
      await api.askApprovalAgain(task.id, task.version)
      await settle(task.id)
      hooks.reload()
    } catch (error) {
      detail.task.value = before
      failed(error)
      await settle(task.id, error)
    }
  }

  async function duplicate(title: string, include: Record<string, boolean>): Promise<TaskPayload | null> {
    const task = detail.task.value
    if (!task) return null
    try {
      const result = await api.duplicateTask(task.id, title, include)
      hooks.reload()
      undo.offer({ token: result.undo_token, title: t('tasklevel.duplicate.done'), onUndone: () => { hooks.reload(); hooks.open(task.id) } })
      // Figma 139:19635 dev note 1: the copy opens in the panel.
      hooks.open(result.data.id)
      return result.data
    } catch (error) {
      failed(error)
      return null
    }
  }

  async function followUp(body: Record<string, unknown>, completeOriginal: boolean): Promise<TaskPayload | null> {
    const task = detail.task.value
    if (!task) return null
    try {
      const { data } = await api.followUp(task.id, { ...body, complete_original: completeOriginal }, completeOriginal ? task.version : undefined)
      hooks.reload()
      await detail.open(task.id)
      toast({ variant: 'success', title: t('tasklevel.followUp.done', { title: data.title }) })
      return data
    } catch (error) {
      failed(error)
      await settle(task.id, error)
      return null
    }
  }

  /** My reminders show at once; a refusal takes the new one away again. */
  async function remind(at: string): Promise<void> {
    const task = detail.task.value
    if (!task) return
    const temp: Reminder = { id: `tmp-${Date.now()}`, task_id: task.id, remind_at: at, state: 'pending', auto: false }
    const list = () => detail.task.value?.reminders ?? []
    detail.task.value = { ...task, reminders: [...(task.reminders ?? []), temp].sort((a, b) => a.remind_at.localeCompare(b.remind_at)) }
    try {
      const { data } = await api.addReminder(task.id, at)
      if (detail.task.value?.id === task.id) detail.task.value = { ...detail.task.value, reminders: list().map((r) => (r.id === temp.id ? data : r)) }
      toast({ variant: 'success', title: t('tasklevel.reminder.set') })
    } catch (error) {
      if (detail.task.value?.id === task.id) detail.task.value = { ...detail.task.value, reminders: list().filter((r) => r.id !== temp.id) }
      failed(error)
    }
  }

  async function forget(reminder: Reminder): Promise<void> {
    const task = detail.task.value
    if (!task) return
    const before = task.reminders ?? []
    detail.task.value = { ...task, reminders: before.filter((r) => r.id !== reminder.id) }
    try {
      const { undo_token } = await api.deleteReminder(task.id, reminder.id)
      undo.offer({ token: undo_token, title: t('tasklevel.reminder.removed'), onUndone: () => void detail.open(task.id) })
    } catch (error) {
      if (detail.task.value?.id === task.id) detail.task.value = { ...detail.task.value, reminders: before }
      failed(error)
    }
  }

  return { convert, decide, takeBack, askAgain, duplicate, followUp, remind, forget }
}

export type TaskLevel = ReturnType<typeof useTaskLevel>
