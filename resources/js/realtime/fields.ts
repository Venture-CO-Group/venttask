import type { TaskPayload } from '@/project/api'

/** The task fields a person sees change, each with the name it has in messages (an ICU select). */
export const WATCHED_FIELDS = {
  title: 'title',
  assignee_sub: 'assignee',
  // M7.2a: the whole list (a reorder or a second assignee) — one "assignee" change with the primary.
  assignees: 'assignee',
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
    const a = (before as Record<string, unknown>)[field]
    const b = (after as Record<string, unknown>)[field]
    // Lists compare by value; a side without the list (an older shape) says nothing about it.
    if (Array.isArray(a) || Array.isArray(b)) {
      if (Array.isArray(a) && Array.isArray(b) && (a.length !== b.length || a.some((x, i) => x !== b[i]))) names.add(name)
      continue
    }
    if (a !== b) names.add(name)
  }
  return [...names]
}
