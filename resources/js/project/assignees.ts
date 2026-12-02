/**
 * M7.2a (ADR-0027, Figma 182:28544): a task has 0–20 assignees in order; the first is the primary
 * (`assignee_sub` in /v1). Pure list logic shared by the picker, the stacks, the filters and the writes.
 */
export const MAX_ASSIGNEES = 20

/** What every task shape carries: `assignees` (M7.2a) and the older `assignee_sub` (= the primary). */
export interface HasAssignees {
  assignee_sub?: string | null
  assignees?: string[] | null
}

/** The ordered list; an answer without `assignees` (an older shape) still has its primary. */
export function assigneesOf(task: HasAssignees | null | undefined): string[] {
  if (!task) return []
  if (Array.isArray(task.assignees)) return task.assignees
  return task.assignee_sub ? [task.assignee_sub] : []
}

/** Any assignee matches — not only the primary (dev note 3: "Assigned to me", My Day, approvals). */
export function isAssignee(task: HasAssignees | null | undefined, sub: string): boolean {
  return sub !== '' && assigneesOf(task).includes(sub)
}

/** The fields an optimistic change writes on a row: the list and its primary. */
export function withAssignees(list: string[]): { assignees: string[]; assignee_sub: string | null } {
  return { assignees: list, assignee_sub: list[0] ?? null }
}

/** Ticking a member adds them at the end; unticking takes them out (the next one becomes primary). */
export function toggleAssignee(list: string[], sub: string): string[] {
  if (list.includes(sub)) return list.filter((s) => s !== sub)
  if (list.length >= MAX_ASSIGNEES) return list
  return [...list, sub]
}

export function removeAssignee(list: string[], sub: string): string[] {
  return list.filter((s) => s !== sub)
}

/** Moves one place up (-1) or down (+1); the ends stay put. */
export function moveAssignee(list: string[], sub: string, by: -1 | 1): string[] {
  const from = list.indexOf(sub)
  const to = from + by
  if (from < 0 || to < 0 || to >= list.length) return list
  const next = [...list]
  next.splice(from, 1)
  next.splice(to, 0, sub)
  return next
}

/** Drag and drop: `sub` lands where `target` is now. */
export function moveAssigneeTo(list: string[], sub: string, target: string): string[] {
  const from = list.indexOf(sub)
  const to = list.indexOf(target)
  if (from < 0 || to < 0 || from === to) return list
  const next = [...list]
  next.splice(from, 1)
  next.splice(to, 0, sub)
  return next
}

/** Me first (the picker's "Assign to me"): added at the end like any other tick. */
export function assignMe(list: string[], me: string): string[] {
  return list.includes(me) || list.length >= MAX_ASSIGNEES ? list : [...list, me]
}

/**
 * ADR-0027: what `PATCH {assignee_sub}` (old clients, lanes, bulk "assign") does to the list — the new
 * primary goes first (out of its old place if it was there), the others stay; `null` takes the primary
 * out and the next one steps up.
 */
export function replacePrimary(list: string[], sub: string | null): string[] {
  const rest = list.slice(1)
  if (sub === null) return rest
  return [sub, ...rest.filter((s) => s !== sub)]
}

/**
 * Workload hand-over (M7.2a): `from` gives the task to `to` — `to` takes `from`'s place in the list
 * (the others stay, in order); if `to` is already on it, `from` just leaves; if `from` was not on it,
 * `to` joins at the end.
 */
export function handOverAssignee(list: string[], from: string, to: string): string[] {
  if (from === to) return list
  if (list.includes(to)) return list.filter((s) => s !== from)
  if (!list.includes(from)) return list.length >= MAX_ASSIGNEES ? list : [...list, to]
  return list.map((s) => (s === from ? to : s))
}

export const sameAssignees = (a: string[], b: string[]): boolean => a.length === b.length && a.every((s, i) => s === b[i])

/** The names behind the subs, in order; someone no longer here keeps their sub's place (never dropped). */
export function namesOf(list: string[], members: { sub: string; name: string }[], fallback: string): { sub: string; name: string }[] {
  return list.map((sub) => ({ sub, name: members.find((m) => m.sub === sub)?.name ?? fallback }))
}
