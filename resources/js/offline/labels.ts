import type { QueueOptions } from '@/http'

/** How a waiting change is named in the offline list, and the values it was made on. */
export function taskWrite(kind: 'changed' | 'completed' | 'reopened' | 'moved' | 'created' | 'planned' | 'unplanned', title: string, base?: Record<string, unknown>): QueueOptions {
  return { label: { key: `offline.label.${kind}`, params: { title } }, ...(base ? { base } : {}) }
}

/** The current values of the fields a change touches (to tell, later, whose change is whose). */
export function baseOf(current: object, changes: Record<string, unknown>): Record<string, unknown> {
  return Object.fromEntries(Object.keys(changes).map((key) => [key, (current as Record<string, unknown>)[key] ?? null]))
}

/** The label for a field change: ticking and unticking are named as such. */
export function changeKind(changes: Record<string, unknown>): 'changed' | 'completed' | 'reopened' {
  if ('completed' in changes && Object.keys(changes).length === 1) return changes.completed ? 'completed' : 'reopened'
  return 'changed'
}
