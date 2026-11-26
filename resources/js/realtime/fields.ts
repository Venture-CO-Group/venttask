import type { TaskPayload } from '@/project/api'

/** The task fields a person sees change, each with the name it has in messages (an ICU select). */
export const WATCHED_FIELDS = {
  title: 'title',
  assignee_sub: 'assignee',
  due_on: 'due',
  due_at: 'due',
  start_on: 'start',
  priority: 'priority',
  completed: 'status',
} as const

export type FieldName = (typeof WATCHED_FIELDS)[keyof typeof WATCHED_FIELDS]

/** The fields that differ, each named once (due_on and due_at are one "due date"). */
export function changedFields(before: Partial<TaskPayload>, after: Partial<TaskPayload>): FieldName[] {
  const names = new Set<FieldName>()
  for (const [field, name] of Object.entries(WATCHED_FIELDS)) {
    if ((before as Record<string, unknown>)[field] !== (after as Record<string, unknown>)[field]) names.add(name)
  }
  return [...names]
}
