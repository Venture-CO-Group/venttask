/**
 * Figma 139:19635 dev note 1: the duplicate options are remembered per person. Kept in this
 * browser only (a convenience; nothing breaks without it — the Figma defaults come back).
 */
export type DuplicateOption = 'description' | 'subtasks' | 'assignee' | 'dates' | 'labels' | 'followers' | 'projects'

export const DUPLICATE_DEFAULTS: Record<DuplicateOption, boolean> = {
  description: true, subtasks: true, assignee: false, dates: true, labels: true, followers: false, projects: true,
}
const KEY = 'venttask.duplicate.choices'

export function loadChoices(): Record<DuplicateOption, boolean> {
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) ?? 'null') as Partial<Record<DuplicateOption, boolean>> | null
    return { ...DUPLICATE_DEFAULTS, ...(saved && typeof saved === 'object' ? saved : {}) }
  } catch {
    return { ...DUPLICATE_DEFAULTS }
  }
}

export function saveChoices(choices: Record<DuplicateOption, boolean>): void {
  try {
    localStorage.setItem(KEY, JSON.stringify(choices))
  } catch {
    // private window or blocked storage: the defaults next time
  }
}
