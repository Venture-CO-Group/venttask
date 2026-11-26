import type { TaskPayload } from '@/project/api'

/** The task fields a person sees change, each with the message key that names it. */
export const WATCHED_FIELDS = {
  title: 'realtime.field.title',
  assignee_sub: 'realtime.field.assignee',
  due_on: 'realtime.field.due',
  due_at: 'realtime.field.due',
  start_on: 'realtime.field.start',
  priority: 'realtime.field.priority',
  completed: 'realtime.field.status',
} as const

/** Message keys of the fields that differ (each named once, e.g. due_on and due_at are one "due date"). */
export function changedFields(before: Partial<TaskPayload>, after: Partial<TaskPayload>): string[] {
  const keys = new Set<string>()
  for (const [field, key] of Object.entries(WATCHED_FIELDS)) {
    if ((before as Record<string, unknown>)[field] !== (after as Record<string, unknown>)[field]) keys.add(key)
  }
  return [...keys]
}
