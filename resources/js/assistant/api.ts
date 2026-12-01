import { idempotencyKey, requestJson } from '@/http'

/** M6.9 (ADR-0016): "Ask ventTask" — a plan to preview (nothing saved), then Apply. */
export type PlanOp = 'project' | 'section' | 'task' | 'template' | 'field' | 'move' | 'invalid'
export type LineStatus = 'ready' | 'invalid' | 'not_found' | 'forbidden' | 'unknown_person' | 'unknown_project'

export interface PlanView {
  name?: string
  title?: string
  template?: string | null
  project?: string
  section?: string | null
  parent_title?: string
  start_on?: string | null
  due_on?: string | null
  priority?: string | null
  type?: string | null
  assignee?: string
  unknown_assignee?: string
  unknown_project?: string
  /** Figma 162:26644: for an unknown person, who of the workspace is in the line's (existing) project. */
  in_project?: string[]
  field?: string
  before?: unknown
  after?: unknown
}

export interface PlanLine {
  i: number
  op: PlanOp
  args: Record<string, unknown>
  status: LineStatus
  view: PlanView
  parent?: number
}

export interface Plan {
  request_id: string
  lines: PlanLine[]
  people: Record<string, string>
  changes: number
}

export interface Applied {
  data: { count: number; project_id: string | null }
  undo_token: string
  undo_expires_at: string
}

export function assistantApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}/assistant`
  return {
    plan: (prompt: string, locale: string, signal?: AbortSignal) =>
      requestJson<{ data: Plan }>('POST', `${base}/plan`, { prompt, locale }, idempotencyKey(), undefined, { signal }).then((r) => r.data),
    apply: (plan: Plan, selected: number[], picks: Record<number, string>, locale: string) =>
      requestJson<Applied>(
        'POST',
        `${base}/requests/${encodeURIComponent(plan.request_id)}/apply`,
        { lines: plan.lines.map((l) => ({ op: l.op, args: l.args })), selected, picks, locale },
        idempotencyKey(),
      ),
  }
}

/** A line can be applied: ready, or an unknown person for whom a member was picked. */
export function applicable(line: PlanLine, picks: Record<number, string>): boolean {
  return line.status === 'ready' || (line.status === 'unknown_person' && !!picks[line.i])
}

/** A line the person may tick: ready, or an unknown person still to be picked (Apply waits for the pick). */
export function selectable(line: PlanLine): boolean {
  return line.status === 'ready' || line.status === 'unknown_person'
}

/** Names compared without case and accents ("dora" finds "Dóra"). */
export function fold(text: string): string {
  return text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLocaleLowerCase()
}

/** Unticking a line unticks every line that hangs on it (its sections, tasks, subtasks). */
export function withoutDescendants(lines: PlanLine[], selected: Set<number>, removed: number): Set<number> {
  const next = new Set(selected)
  next.delete(removed)
  let changed = true
  while (changed) {
    changed = false
    for (const l of lines) {
      if (l.parent !== undefined && next.has(l.i) && !next.has(l.parent)) {
        next.delete(l.i)
        changed = true
      }
    }
  }
  return next
}

/** Ticking a line ticks what it hangs on (a task needs its new project). */
export function withAncestors(lines: PlanLine[], selected: Set<number>, added: number): Set<number> {
  const next = new Set(selected)
  let at: PlanLine | undefined = lines[added]
  while (at) {
    next.add(at.i)
    at = at.parent !== undefined ? lines[at.parent] : undefined
  }
  return next
}
