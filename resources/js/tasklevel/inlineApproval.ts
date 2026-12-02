import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { projectApi } from '@/project/api'
import { dropUndo, keepUndo, undoFor } from './approvalUndo'
import type { ApprovalStatus, Decision } from './kinds'

/** What an inline approval (My Day row, Inbox item) knows of its task. */
export interface ApprovalTask {
  id: string
  title: string
  version: number
  completed: boolean
  assignee_sub?: string | null
  /** M7.2a: every assignee (any of them decides — owner decision). */
  assignees?: string[]
  approval_status?: ApprovalStatus | null
  approval_decided_by?: string | null
  approval_decided_at?: string | null
  approval_comment?: string | null
}

/**
 * M6.10 (Figma 153:25694 dev note 1): one endpoint for every place an approval is decided — the
 * panel bar, the My Day row, the Inbox item. Optimistic (rule 6): the row shows the decision at once
 * and jumps back with an error toast on a refusal; the answer's task replaces the guess; Undo is
 * offered (toast) and kept for the row for the server's 60 s.
 */
export function useInlineApproval(me: () => string, changed: () => void) {
  const { t } = useI18n()
  const { toast } = useToast()
  const undo = useUndo()

  function failed(error: unknown): void {
    // M7.2a: another assignee decided first — news, not a failure; the row reads the task again.
    if (error instanceof HttpError && error.code === 'approval_already_decided') {
      toast({ variant: 'info', title: t('tasklevel.errors.approval_already_decided') })
      return
    }
    const conflict = error instanceof HttpError && error.status === 409
    toast({ variant: conflict ? 'info' : 'error', title: t(conflict ? 'project.toast.conflict' : 'toast.saveFailed') })
  }

  async function decide(slug: string, task: ApprovalTask, decision: Decision, comment: string): Promise<void> {
    const before = { ...task }
    Object.assign(task, { approval_status: decision, completed: decision === 'approved', approval_decided_by: me(), approval_decided_at: new Date().toISOString(), approval_comment: comment || null })
    try {
      const { data, undo_token } = await projectApi(slug).decideApproval(task.id, before.version, decision, comment || undefined)
      Object.assign(task, data)
      keepUndo(task.id, undo_token)
      undo.offer({ token: undo_token, title: t(`tasklevel.approval.decided.${decision}`), onUndone: () => { dropUndo(task.id); changed() } })
      changed()
    } catch (error) {
      Object.assign(task, before)
      failed(error)
      if (error instanceof HttpError && (error.status === 409 || error.code === 'approval_already_decided')) changed()
    }
  }

  async function takeBack(task: ApprovalTask): Promise<void> {
    const token = undoFor(task.id)
    if (!token) return
    dropUndo(task.id)
    await undo.redeem(token, () => {
      // The server's Undo is one more write (version + 1): the next decision sends the right If-Match at once.
      Object.assign(task, { approval_status: 'pending', completed: false, approval_decided_by: null, approval_decided_at: null, approval_comment: null, version: task.version + 1 })
      toast({ variant: 'success', title: t('approvals.undone') })
      changed()
    })
  }

  async function askAgain(slug: string, task: ApprovalTask): Promise<void> {
    const before = { ...task }
    Object.assign(task, { approval_status: 'pending', approval_decided_by: null, approval_decided_at: null, approval_comment: null })
    try {
      const { data } = await projectApi(slug).askApprovalAgain(task.id, before.version)
      Object.assign(task, data)
      toast({ variant: 'success', title: t('approvals.askedAgain') })
      changed()
    } catch (error) {
      Object.assign(task, before)
      failed(error)
    }
  }

  return { decide, takeBack, askAgain }
}
