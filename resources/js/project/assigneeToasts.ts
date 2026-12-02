import { HttpError } from '@/http'
import type { ToastOptions } from '@venture-co-group/ui'

/**
 * M7.2a (Figma 182:28746): the two toasts of an assignee-list write. A refusal: the list went back,
 * danger toast with Retry (stays until dismissed). A 409: the latest list stays, info toast naming who
 * changed it — the last person realtime told us about for that task, or "someone else".
 */
const lastActors = new Map<string, string>()

/** Realtime (ADR-0012): who last changed a task, by name (Show.vue notes it as changes arrive). */
export function noteActor(taskId: string, name: string): void {
  if (name) lastActors.set(taskId, name)
}
export function lastActor(taskId: string): string | null {
  return lastActors.get(taskId) ?? null
}
/** Tests only. */
export function forgetActors(): void {
  lastActors.clear()
}

type Translate = (key: string, params?: Record<string, string | number | Date>) => string

export const isConflict = (error: unknown): boolean =>
  error instanceof HttpError && error.status === 409 && typeof error.body?.current === 'object' && error.body.current !== null

/** The toast for a failed write; `retry` runs the same list again. */
export function assigneeToast(t: Translate, error: unknown, taskId: string, retry: () => void): ToastOptions {
  if (isConflict(error)) {
    const name = lastActor(taskId)
    return {
      variant: 'info',
      title: name ? t('project.assignees.changedBy', { name }) : t('project.assignees.changedBySomeone'),
      description: t('project.assignees.latestKept'),
    }
  }
  // The 422's code, top level or inside `errors.assignees` (the validator's message key).
  const said = error instanceof HttpError ? `${error.code ?? ''} ${JSON.stringify(error.body?.errors ?? '')}` : ''
  const reason = said.includes('assignee_cannot_see') ? t('project.assignees.cannotSee')
    : said.includes('assignee_not_member') ? t('project.assignees.notWorkspaceMember')
    : t('project.assignees.reverted')
  return { variant: 'error', title: t('project.assignees.failed'), description: reason, duration: 0, action: { label: t('project.assignees.retry'), onAction: retry } }
}
