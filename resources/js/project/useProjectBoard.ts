import { ref, type Ref } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { keyBetween } from './fractional'
import type { ProjectApi, TaskPayload } from './api'
import type { BoardTask, ProjectRole, Section } from './types'
import type { Change } from '@/realtime/channels'
import { pendingFields, QueuedOffline } from '@/offline/queue'
import { baseOf, changeKind, taskWrite } from '@/offline/labels'
import { assigneesOf, replacePrimary, sameAssignees, withAssignees } from './assignees'
import { assigneeToast, isConflict } from './assigneeToasts'

/**
 * The list / board state of one project, with optimistic changes (CLAUDE.md rule 6): the screen
 * changes at once; a refusal puts it back and says so (never silently); a 409 takes the server's
 * version and says so. Destructive changes come with an Undo toast (rule 4).
 */
/** Where a new task goes and what it starts with (B5: the values of its group). */
export interface CreateExtra {
  due_on?: string
  before_id?: string
  assignee_sub?: string
  priority?: string
}

/** M7.5: how a task write ended — the Timeline says it in its own words (Figma 172:27203). */
export type UpdateOutcome = 'ok' | 'conflict' | 'failed' | 'queued' | 'skipped'

export interface ProjectBoard {
  role: Ref<ProjectRole>
  sections: Ref<Section[]>
  tasks: Ref<BoardTask[]>
  loading: Ref<boolean>
  /** M7.5: the last full (not quiet) read failed — a view may show its error state with Retry. */
  failed: Ref<boolean>
  load: (quiet?: boolean) => Promise<void>
  task: (id: string) => BoardTask | undefined
  ordered: (sectionId: string | null) => BoardTask[]
  overLimit: (sectionId: string) => boolean
  /**
   * `notify`: M7.4 — the caller says what went wrong (its own toast) instead of the generic one.
   * M7.5: how the write ended comes back (the Timeline words its own toasts from it).
   */
  update: (id: string, changes: Partial<BoardTask> & Record<string, unknown>, notify?: WriteNotify) => Promise<UpdateOutcome>
  /** M7.2a: the whole ordered assignee list (PUT, If-Match) — optimistic, reverts with a Retry toast. */
  setAssignees: (id: string, list: string[]) => Promise<void>
  move: (id: string, sectionId: string | null, at: { afterId?: string | null; beforeId?: string | null }, notify?: WriteNotify) => Promise<boolean>
  /** The saved id, or null (failed: the row is gone and a toast said so; offline: it waits in the queue). */
  create: (sectionId: string | null, title: string, extra?: CreateExtra) => Promise<string | null>
  remove: (id: string) => Promise<void>
  /**
   * M6.5 T6: a task template at the top of a section — its row shows at once (rule 6), the server's
   * tree replaces it; a failure takes the row away and says so. The saved id, or null.
   */
  fromTemplate: (sectionId: string | null, row: { title: string; type: BoardTask['type']; subtasks: number }, apply: () => Promise<string>, failedTitle: string) => Promise<string | null>
  bulk: (action: string, ids: string[], value?: Record<string, unknown>) => Promise<void>
  /** Takes a task as the server answered it elsewhere (the detail panel). */
  applyServer: (data: TaskPayload) => void
  /** Someone else changed something here (realtime, ADR-0012): read it again and show it. */
  remote: (change: Change) => Promise<void>
  /**
   * M7.4: runs a write of this task after the ones already waiting (the same line as `update`), so it
   * reads the version the previous answer gave (rule 7) — a label / field write between two PATCHes.
   */
  queued: <T>(id: string, write: () => Promise<T>) => Promise<T>
}

/** M7.4: a refused write — `conflict` (409: the newer value is on screen) or `error` (reverted). */
export type WriteNotify = (kind: 'conflict' | 'error', error: unknown) => void

let tempSeq = 0

/** `options.table`: M7.4 — read the rows the way the Table view needs them (with the logged time). */
export function useProjectBoard(projectId: string, api: ProjectApi, options: { table?: boolean } = {}): ProjectBoard {
  const { t } = useI18n()
  const { toast } = useToast()
  const undo = useUndo()
  const role = ref<ProjectRole>('viewer')
  const sections = ref<Section[]>([])
  const tasks = ref<BoardTask[]>([])
  const loading = ref(true)
  const failedLoad = ref(false)

  const task = (id: string) => tasks.value.find((x) => x.id === id)
  const ordered = (sectionId: string | null) =>
    tasks.value.filter((x) => x.section_id === sectionId).sort((a, b) => (a.position < b.position ? -1 : a.position > b.position ? 1 : a.id < b.id ? -1 : 1))
  const isDone = (sectionId: string | null) => sections.value.find((s) => s.id === sectionId)?.is_done_column ?? false

  const justCreated = new Set<string>()
  async function load(quiet = false): Promise<void> {
    if (!quiet) loading.value = true
    try {
      const board = await api.board(projectId, options.table ? 'table' : undefined)
      role.value = board.role
      sections.value = board.sections
      // A task created while this read was on its way (B5: “New task” right after opening the page)
      // is not in the answer yet: it stays instead of vanishing.
      const read = new Set(board.tasks.map((x) => x.id))
      const kept = tasks.value.filter((x) => justCreated.has(x.id) && !read.has(x.id))
      // Kept once: the next read is the truth (it may have been deleted elsewhere meanwhile).
      for (const id of [...justCreated]) if (!id.startsWith('tmp-')) justCreated.delete(id)
      tasks.value = [...board.tasks.map((x) => ({ ...x, ...pendingFields(x.id) }) as BoardTask), ...kept]
      failedLoad.value = false
    } catch {
      if (!quiet) failedLoad.value = true
      // A quiet re-read (realtime, reconnect, sync) that fails keeps what is on screen, silently:
      // offline the banner says why. A first load that fails is said.
      if (!quiet) toast({ variant: 'error', title: t('project.toast.loadFailed') })
    } finally {
      loading.value = false
    }
  }

  /** Copies the server's task over the local one (keeping this project's section and position). */
  function apply(id: string, server: TaskPayload): void {
    const local = task(id)
    if (!local) return
    // Offline edits still waiting stay on top of whatever the server says now.
    const data = { ...server, ...pendingFields(id) } as TaskPayload
    const placement = data.projects?.find((p) => p.project_id === projectId)
    Object.assign(local, {
      title: data.title, assignee_sub: data.assignee_sub, priority: data.priority, start_on: data.start_on,
      due_on: data.due_on, due_at: data.due_at, completed: data.completed, completed_at: data.completed_at,
      // M7.2a: an older answer without the list keeps its primary as the whole list.
      assignees: assigneesOf(data),
      ...('estimate_minutes' in data ? { estimate_minutes: data.estimate_minutes ?? null } : {}),
      version: data.version, ...(data.subtasks ? { subtasks: data.subtasks } : {}),
      ...(typeof data.comments === 'number' ? { comments: data.comments } : {}),
      ...(typeof data.files === 'number' ? { files: data.files } : {}),
      ...(placement ? { section_id: placement.section_id, position: placement.position } : {}),
    })
  }

  function restore(snapshots: BoardTask[]): void {
    for (const snap of snapshots) {
      const index = tasks.value.findIndex((x) => x.id === snap.id)
      if (index === -1) tasks.value.push(snap)
      else tasks.value[index] = snap
    }
  }

  function failed(error: unknown, snapshots: BoardTask[], notify?: WriteNotify): void {
    if (error instanceof HttpError && error.status === 409 && error.body && typeof error.body.current === 'object' && error.body.current) {
      const current = error.body.current as TaskPayload
      restore(snapshots)
      apply(current.id, current)
      if (notify) notify('conflict', error)
      else toast({ variant: 'info', title: t('project.toast.conflict') })
      return
    }
    restore(snapshots)
    if (notify) notify('error', error)
    else toast({ variant: 'error', title: t('toast.saveFailed') })
  }

  /** A task still waiting to be created (offline) cannot be changed yet — said, not ignored. */
  function notYet(): void {
    toast({ variant: 'info', title: t('offline.notYet') })
  }

  // One PATCH at a time per task: the next one carries the version the previous answer gave, so
  // two quick edits never collide with each other (If-Match, rule 7).
  const queues = new Map<string, Promise<void>>()

  function update(id: string, changes: Partial<BoardTask> & Record<string, unknown>, notify?: WriteNotify): Promise<UpdateOutcome> {
    const local = task(id)
    if (local && id.startsWith('tmp-')) notYet()
    if (!local || id.startsWith('tmp-')) return Promise.resolve('skipped')
    const snapshot = { ...local }
    // ADR-0027: `assignee_sub` replaces the primary; the other assignees stay (and show so at once).
    const list = 'assignee_sub' in changes && !('assignees' in changes) ? { assignees: replacePrimary(assigneesOf(local), (changes.assignee_sub as string | null) ?? null) } : {}
    Object.assign(local, changes, list, 'completed' in changes ? { completed_at: changes.completed ? new Date().toISOString() : null } : {})
    const run = (queues.get(id) ?? Promise.resolve()).then(async (): Promise<UpdateOutcome> => {
      try {
        const { data } = await api.updateTask(id, task(id)?.version ?? snapshot.version, changes, taskWrite(changeKind(changes), snapshot.title, baseOf(snapshot, changes)))
        apply(id, data)
        // A repeating task was completed: its next instance now exists (spec 8.4) — show it.
        if (changes.completed === true && data.recurrence) void load(true)
        return 'ok'
      } catch (error) {
        // Offline: the change waits on this device and stays on screen (Figma 121:9510).
        if (error instanceof QueuedOffline) return 'queued'
        if (error instanceof HttpError && error.status === 409) {
          failed(error, [{ ...snapshot, version: task(id)?.version ?? snapshot.version }], notify)
          return 'conflict'
        }
        // Only this change's fields jump back; a later pending change stays on screen.
        const row = task(id)
        if (row) {
          for (const key of [...Object.keys(changes), ...Object.keys(list)] as (keyof BoardTask)[]) (row as unknown as Record<string, unknown>)[key] = snapshot[key]
          if ('completed' in changes) row.completed_at = snapshot.completed_at
        }
        if (notify) notify('error', error)
        else toast({ variant: 'error', title: t('toast.saveFailed') })
        return 'failed'
      }
    })
    queues.set(id, run.then(() => undefined))
    return run
  }

  function setAssignees(id: string, list: string[]): Promise<void> {
    const local = task(id)
    if (local && id.startsWith('tmp-')) notYet()
    if (!local || id.startsWith('tmp-')) return Promise.resolve()
    const before = assigneesOf(local)
    if (sameAssignees(before, list)) return Promise.resolve()
    const title = local.title
    Object.assign(local, withAssignees(list))
    const run = (queues.get(id) ?? Promise.resolve()).then(async () => {
      try {
        const { data } = await api.setAssignees(id, task(id)?.version ?? local.version, list, taskWrite('changed', title, { assignees: before }))
        apply(id, data)
      } catch (error) {
        if (error instanceof QueuedOffline) return
        // 409: the latest list stays (the server's), and the toast says who changed it.
        if (isConflict(error)) {
          apply(id, (error as HttpError).body!.current as TaskPayload)
        } else {
          // Only this write jumps back — not a later list someone picked meanwhile.
          const row = task(id)
          if (row && sameAssignees(assigneesOf(row), list)) Object.assign(row, withAssignees(before))
        }
        toast(assigneeToast(t, error, id, () => void setAssignees(id, list)))
      }
    })
    queues.set(id, run)
    return run
  }

  async function move(id: string, sectionId: string | null, at: { afterId?: string | null; beforeId?: string | null }, notify?: WriteNotify): Promise<boolean> {
    const local = task(id)
    if (!local || id.startsWith('tmp-')) return false
    const snapshot = { ...local }
    const siblings = ordered(sectionId).filter((x) => x.id !== id)
    const afterIndex = at.afterId ? siblings.findIndex((x) => x.id === at.afterId) : -1
    const beforeIndex = at.beforeId ? siblings.findIndex((x) => x.id === at.beforeId) : -1
    const [lower, upper] =
      afterIndex >= 0 ? [siblings[afterIndex]!.position, siblings[afterIndex + 1]?.position ?? null]
      : beforeIndex >= 0 ? [siblings[beforeIndex - 1]?.position ?? null, siblings[beforeIndex]!.position]
      : [siblings.at(-1)?.position ?? null, null]

    const intoDone = isDone(sectionId)
    const fromDone = isDone(local.section_id) && local.section_id !== sectionId
    Object.assign(local, {
      section_id: sectionId,
      position: keyBetween(lower, upper),
      ...(intoDone && !local.completed ? { completed: true } : {}),
      ...(fromDone && !intoDone && local.completed ? { completed: false } : {}),
    })
    try {
      const { data } = await api.moveTask(id, { project_id: projectId, section_id: sectionId, after_id: at.afterId ?? null, before_id: at.beforeId ?? null }, taskWrite('moved', snapshot.title))
      apply(id, data)
      // Into a done column: a repeating task's next instance now exists — show it.
      if (data.completed && !snapshot.completed && data.recurrence) void load(true)
      return true
    } catch (error) {
      if (error instanceof QueuedOffline) return true
      failed(error, [snapshot], notify)
      return false
    }
  }

  async function create(sectionId: string | null, title: string, extra: CreateExtra = {}): Promise<string | null> {
    // B5: before_id puts it at the top of its group (one write, ADR-0004); otherwise at the end.
    const siblings = ordered(sectionId)
    const before = extra.before_id ? siblings.findIndex((x) => x.id === extra.before_id) : -1
    const position = before >= 0
      ? keyBetween(siblings[before - 1]?.position ?? null, siblings[before]!.position)
      : keyBetween(siblings.at(-1)?.position ?? null, null)
    const temp: BoardTask = {
      id: `tmp-${++tempSeq}`, title, assignee_sub: extra.assignee_sub ?? null, priority: (extra.priority ?? 'none') as BoardTask['priority'], start_on: null, due_on: extra.due_on ?? null, due_at: null,
      completed: false, completed_at: null, version: 1, created_at: new Date().toISOString(), section_id: sectionId,
      position, subtasks: { total: 0, done: 0 },
    }
    tasks.value.push(temp)
    justCreated.add(temp.id)
    try {
      const { data } = await api.createTask({ title, project_id: projectId, section_id: sectionId, ...extra }, taskWrite('created', title))
      // The reactive row (not the plain object pushed above) takes the saved id.
      const row = task(temp.id)
      if (row) row.id = data.id
      justCreated.delete(temp.id)
      justCreated.add(data.id)
      apply(data.id, data)
      return data.id
    } catch (error) {
      // Offline: the new row stays (tmp-) until the sync reads the board again.
      if (error instanceof QueuedOffline) return null
      tasks.value = tasks.value.filter((x) => x.id !== temp.id)
      toast({ variant: 'error', title: t('toast.saveFailed') })
      return null
    }
  }

  async function fromTemplate(sectionId: string | null, row: { title: string; type: BoardTask['type']; subtasks: number }, apply: () => Promise<string>, failedTitle: string): Promise<string | null> {
    const first = ordered(sectionId)[0]
    const temp: BoardTask = {
      id: `tmp-${++tempSeq}`, title: row.title, type: row.type, assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null,
      completed: false, completed_at: null, version: 1, created_at: new Date().toISOString(), section_id: sectionId,
      position: keyBetween(null, first?.position ?? null), subtasks: { total: row.subtasks, done: 0 },
    }
    tasks.value.push(temp)
    try {
      const id = await apply()
      await load(true)
      tasks.value = tasks.value.filter((x) => x.id !== temp.id)
      return id
    } catch {
      tasks.value = tasks.value.filter((x) => x.id !== temp.id)
      toast({ variant: 'error', title: failedTitle })
      return null
    }
  }

  async function remove(id: string): Promise<void> {
    const local = task(id)
    if (local && id.startsWith('tmp-')) notYet()
    if (!local || id.startsWith('tmp-')) return
    const snapshot = { ...local }
    tasks.value = tasks.value.filter((x) => x.id !== id)
    try {
      const { undo_token } = await api.deleteTask(id)
      undo.offer({ token: undo_token, title: t('toast.taskDeleted'), onUndone: () => void load() })
    } catch (error) {
      failed(error, [snapshot])
    }
  }

  async function bulk(action: string, ids: string[], value?: Record<string, unknown>): Promise<void> {
    const snapshots = ids.map((id) => task(id)).filter((x): x is BoardTask => x !== undefined).map((x) => ({ ...x }))
    // The screen first (rule 6); the server's truth after.
    for (const local of ids.map((id) => task(id)).filter((x): x is BoardTask => x !== undefined)) {
      if (action === 'delete') tasks.value = tasks.value.filter((x) => x.id !== local.id)
      else if (action === 'assign') Object.assign(local, withAssignees(replacePrimary(assigneesOf(local), (value?.assignee_sub as string | null) ?? null)))
      else if (action === 'priority') local.priority = value?.priority as BoardTask['priority']
      else if (action === 'complete') local.completed = Boolean(value?.completed)
      else if (action === 'due') Object.assign(local, { due_on: value?.due_on ?? null, due_at: value?.due_at ?? null })
      else if (action === 'move') {
        local.section_id = (value?.section_id as string | null) ?? null
        local.position = keyBetween(ordered(local.section_id).filter((x) => x.id !== local.id).at(-1)?.position ?? null, null)
      }
    }
    try {
      const result = await api.bulk(action, ids, value)
      undo.offer({ token: result.undo_token, title: t('project.toast.bulkChanged', { count: result.data.count }), onUndone: () => void load() })
      if (action === 'move' || action === 'complete') void load()
    } catch (error) {
      failed(error, snapshots)
    }
  }

  const overLimit = (sectionId: string) => {
    const limit = sections.value.find((s) => s.id === sectionId)?.wip_limit
    return limit !== null && limit !== undefined && ordered(sectionId).filter((x) => !x.completed).length > limit
  }

  // ---- realtime: someone else's change ---------------------------------------------------------
  const waiting = new Map<string, { timer: ReturnType<typeof setTimeout>; done: (() => void)[] }>()
  function remote(change: Change): Promise<void> {
    if (change.type === 'project') {
      // Sections, the project's name or settings: the board reads itself again, quietly.
      return change.change === 'deleted' ? Promise.resolve() : load(true)
    }
    // A burst of changes to one task (a drag, a bulk edit) is read once; every caller hears when.
    const entry = waiting.get(change.id) ?? { timer: undefined as unknown as ReturnType<typeof setTimeout>, done: [] }
    clearTimeout(entry.timer)
    const settled = new Promise<void>((resolve) => entry.done.push(resolve))
    entry.timer = setTimeout(() => {
      waiting.delete(change.id)
      void refreshTask(change.id).finally(() => entry.done.forEach((resolve) => resolve()))
    }, 150)
    waiting.set(change.id, entry)
    return settled
  }

  async function refreshTask(id: string): Promise<void> {
    // My own edit of it still on its way: its answer (or its 409) brings the latest anyway.
    await (queues.get(id) ?? Promise.resolve())
    let data: TaskPayload
    try {
      data = (await api.getTask(id)).data
    } catch (error) {
      // Deleted, or no longer visible to me: it leaves the board.
      if (error instanceof HttpError && error.status === 404) tasks.value = tasks.value.filter((x) => x.id !== id)
      return
    }
    if (data.parent_id) {
      // A subtask: only its parent's counter shows here.
      if (task(data.parent_id)) await refreshTask(data.parent_id)
      return
    }
    const placement = data.projects?.find((p) => p.project_id === projectId)
    if (!placement) {
      tasks.value = tasks.value.filter((x) => x.id !== id)
      return
    }
    if (task(id)) {
      apply(id, data)
      return
    }
    tasks.value.push({
      id: data.id, title: data.title, assignee_sub: data.assignee_sub, assignees: assigneesOf(data), priority: data.priority, start_on: data.start_on,
      due_on: data.due_on, due_at: data.due_at, completed: data.completed, completed_at: data.completed_at, version: data.version,
      created_at: data.created_at ?? null, section_id: placement.section_id, position: placement.position,
      subtasks: data.subtasks ?? { total: 0, done: 0 },
    } as BoardTask)
  }

  function queued<T>(id: string, write: () => Promise<T>): Promise<T> {
    const run = (queues.get(id) ?? Promise.resolve()).then(write)
    queues.set(id, run.then(() => undefined, () => undefined))
    return run
  }

  return { role, sections, tasks, loading, failed: failedLoad, load, task, ordered, overLimit, update, setAssignees, move, create, remove, fromTemplate, bulk, applyServer: (data) => apply(data.id, data), remote, queued }
}
