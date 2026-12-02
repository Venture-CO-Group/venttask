import { ref, type Ref } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import type { ProjectApi, TaskPayload } from './api'
import { changedFields } from '@/realtime/fields'
import { QueuedOffline } from '@/offline/queue'
import { baseOf, changeKind, taskWrite } from '@/offline/labels'
import { assigneesOf, replacePrimary, sameAssignees } from './assignees'
import { assigneeToast, isConflict } from './assigneeToasts'

/**
 * One task in the detail panel (M1.3, UI/UX 5.6): saved field by field, at once, no Save button.
 * A refusal puts the field back and says so; a 409 takes the server's version and says so. Edits
 * of one task go one after the other, each with the version the last answer gave (If-Match).
 */
export interface TaskDetail {
  task: Ref<TaskPayload | null>
  subtasks: Ref<TaskPayload[]>
  loading: Ref<boolean>
  missing: Ref<boolean>
  open: (id: string) => Promise<void>
  update: (changes: Record<string, unknown>) => Promise<TaskPayload | null>
  /** M7.2a: the whole ordered assignee list (PUT, If-Match); a refusal reverts with a Retry toast. */
  setAssignees: (list: string[]) => Promise<TaskPayload | null>
  updateSubtask: (id: string, changes: Record<string, unknown>) => Promise<void>
  moveTo: (projectId: string, sectionId: string) => Promise<boolean>
  addSubtask: (title: string) => Promise<void>
  addToProject: (projectId: string, sectionId: string | null) => Promise<void>
  removeFromProject: (projectId: string) => Promise<void>
  remove: () => Promise<boolean>
  /**
   * Someone else changed the open task (realtime): read it again. My pending edits stay on top;
   * the person is told what changed and by whom (Figma 121:9510). Returns the changed fields' keys.
   */
  refresh: (actorName: string, keptMine?: boolean) => Promise<string[]>
  /**
   * Rule 7 (M6.3): a write another module makes on this task (labels, a field value) — queued
   * after my pending edits, sent with the version they left; its answer's version becomes mine.
   * A 409 takes the server's task (and says so); the error still reaches the caller to roll back.
   */
  versioned: <T>(write: (version: number) => Promise<{ result: T; version: number }>) => Promise<T>
}

export function useTaskDetail(api: ProjectApi, onChanged: (task: TaskPayload) => void, onReload: () => void): TaskDetail {
  const { t } = useI18n()
  const { toast } = useToast()
  const undo = useUndo()
  const task = ref<TaskPayload | null>(null)
  const subtasks = ref<TaskPayload[]>([])
  const loading = ref(false)
  const missing = ref(false)
  let queue: Promise<unknown> = Promise.resolve()
  let current = ''

  async function open(id: string): Promise<void> {
    current = id
    loading.value = true
    missing.value = false
    try {
      const [{ data }, subs] = await Promise.all([api.getTask(id), api.subtasks(id)])
      if (current !== id) return
      task.value = data
      confirmed = data
      pending.length = 0
      subtasks.value = subs.data
      // U2: a background trace, not something the person did on purpose — no toast if it fails.
      if (typeof api.opened === 'function') void api.opened(id).catch(() => undefined)
    } catch (error) {
      if (current !== id) return
      task.value = null
      // 404: deleted, or never visible to this person — the panel says so instead of a stale task.
      missing.value = true
      if (!(error instanceof HttpError && error.status === 404)) toast({ variant: 'error', title: t('project.toast.loadFailed') })
    } finally {
      if (current === id) loading.value = false
    }
  }

  /*
   * The panel shows the last state the server confirmed with every pending change laid on top.
   * A save that succeeds becomes the confirmed state (pending ones stay on top); one that fails is
   * dropped — only its own fields jump back, never another pending change.
   */
  let confirmed: TaskPayload | null = null
  const pending: { id: number; changes: Record<string, unknown> }[] = []
  let seq = 0

  function withCompletion(changes: Record<string, unknown>): Record<string, unknown> {
    return 'completed' in changes ? { ...changes, completed_at: changes.completed ? new Date().toISOString() : null } : changes
  }
  /** ADR-0027: a primary-only change (`assignee_sub`) shows the rest of the list kept. */
  function withList(acc: TaskPayload, changes: Record<string, unknown>): Record<string, unknown> {
    return 'assignee_sub' in changes && !('assignees' in changes)
      ? { ...changes, assignees: replacePrimary(assigneesOf(acc), (changes.assignee_sub as string | null) ?? null) }
      : changes
  }
  function render(): void {
    if (!confirmed) return
    task.value = pending.reduce<TaskPayload>((acc, p) => ({ ...acc, ...withCompletion(withList(acc, p.changes)) }) as TaskPayload, confirmed)
  }

  function update(changes: Record<string, unknown>): Promise<TaskPayload | null> {
    return write(changes, (base) => {
      const queued = taskWrite(changeKind(changes), base.title, baseOf(base, changes))
      // A description edit names the description's own version too (If-Match-Description, ADR-0024).
      return 'description' in changes
        ? api.updateTask(base.id, base.version, changes, queued, base.description_version)
        : api.updateTask(base.id, base.version, changes, queued)
    })
  }

  function setAssignees(list: string[]): Promise<TaskPayload | null> {
    if (!task.value || sameAssignees(assigneesOf(task.value), list)) return Promise.resolve(null)
    const id = task.value.id
    return write(
      { assignees: list, assignee_sub: list[0] ?? null },
      (base) => api.setAssignees(base.id, base.version, list, taskWrite('changed', base.title, { assignees: assigneesOf(base) })),
      // Figma 182:28746: a refusal — the list went back, Retry; a 409 — the latest list, who changed it.
      (error) => toast(assigneeToast(t, error, id, () => void setAssignees(list))),
    )
  }

  function write(
    changes: Record<string, unknown>,
    send: (base: TaskPayload) => Promise<{ data: TaskPayload }>,
    failedToast?: (error: unknown) => void,
  ): Promise<TaskPayload | null> {
    if (!task.value) return Promise.resolve(null)
    confirmed ??= task.value
    const entry = { id: ++seq, changes }
    pending.push(entry)
    render()
    const run = queue.then(async () => {
      const drop = () => pending.splice(pending.findIndex((p) => p.id === entry.id), 1)
      try {
        const { data } = await send(confirmed!)
        drop()
        confirmed = data
        render()
        onChanged(data)
        // A repeating task was completed here: the list behind the panel gets its next instance.
        if (changes.completed === true && data.recurrence) onReload()
        return data
      } catch (error) {
        // Offline: it waits on this device and stays on screen until the sync reads the task again.
        if (error instanceof QueuedOffline) return null
        drop()
        if (isConflict(error)) {
          confirmed = (error as HttpError).body!.current as TaskPayload
          onChanged(confirmed)
          if (!failedToast) toast({ variant: 'info', title: t('project.toast.conflict') })
        } else if (!failedToast) {
          toast({ variant: 'error', title: t('toast.saveFailed') })
        }
        failedToast?.(error)
        render()
        return null
      }
    })
    queue = run
    return run
  }

  /** "Move to section" in this project: the panel takes the server's answer (new section name). */
  async function moveTo(projectId: string, sectionId: string): Promise<boolean> {
    if (!task.value) return false
    try {
      const { data } = await api.moveTask(task.value.id, { project_id: projectId, section_id: sectionId })
      confirmed = data
      render()
      onChanged(data)
      return true
    } catch {
      toast({ variant: 'error', title: t('toast.saveFailed') })
      return false
    }
  }

  // Subtasks: one save at a time each, with the version the last answer gave; 409 takes the server's.
  const subQueues = new Map<string, Promise<void>>()
  function updateSubtask(id: string, changes: Record<string, unknown>): Promise<void> {
    const index = subtasks.value.findIndex((s) => s.id === id)
    if (index < 0) return Promise.resolve()
    const before = subtasks.value[index]!
    subtasks.value[index] = { ...before, ...changes } as TaskPayload
    const run = (subQueues.get(id) ?? Promise.resolve()).then(async () => {
      const at = () => subtasks.value.findIndex((s) => s.id === id)
      try {
        const { data } = await api.updateTask(id, subtasks.value[at()]?.version ?? before.version, changes)
        if (at() >= 0) subtasks.value[at()] = data
        onReload()
      } catch (error) {
        if (error instanceof HttpError && error.status === 409 && error.body?.current && typeof error.body.current === 'object') {
          if (at() >= 0) subtasks.value[at()] = error.body.current as TaskPayload
          toast({ variant: 'info', title: t('project.toast.conflict') })
        } else {
          const i = at()
          if (i >= 0) subtasks.value[i] = { ...subtasks.value[i]!, ...Object.fromEntries(Object.keys(changes).map((k) => [k, (before as unknown as Record<string, unknown>)[k]])) } as TaskPayload
          toast({ variant: 'error', title: t('toast.saveFailed') })
        }
      }
    })
    subQueues.set(id, run)
    return run
  }

  async function addSubtask(title: string): Promise<void> {
    if (!task.value) return
    try {
      const { data } = await api.createTask({ title, parent_id: task.value.id })
      subtasks.value = [...subtasks.value, data]
      onReload()
    } catch {
      toast({ variant: 'error', title: t('toast.saveFailed') })
    }
  }

  async function addToProject(projectId: string, sectionId: string | null): Promise<void> {
    if (!task.value) return
    try {
      const { data } = await api.addToProject(task.value.id, projectId, sectionId)
      confirmed = { ...(confirmed ?? task.value), projects: data.projects }
      render()
      onReload()
    } catch (error) {
      toast({ variant: 'error', title: error instanceof HttpError && error.code === 'subtask_in_project' ? t('project.panel.subtaskNoProject') : t('toast.saveFailed') })
    }
  }

  async function removeFromProject(projectId: string): Promise<void> {
    if (!task.value) return
    const snapshot = task.value
    task.value = { ...snapshot, projects: (snapshot.projects ?? []).filter((p) => p.project_id !== projectId) }
    try {
      const result = await api.removeFromProject(snapshot.id, projectId)
      confirmed = { ...(confirmed ?? snapshot), projects: result.data.projects }
      render()
      undo.offer({ token: result.undo_token, title: t('project.toast.removedFromProject'), onUndone: () => void open(snapshot.id).then(onReload) })
      onReload()
    } catch (error) {
      task.value = snapshot
      toast({ variant: 'error', title: error instanceof HttpError && error.code === 'last_project' ? t('project.panel.lastProject') : t('toast.saveFailed') })
    }
  }

  async function remove(): Promise<boolean> {
    if (!task.value) return false
    const id = task.value.id
    try {
      const { undo_token } = await api.deleteTask(id)
      undo.offer({ token: undo_token, title: t('toast.taskDeleted'), onUndone: onReload })
      onReload()
      return true
    } catch {
      toast({ variant: 'error', title: t('toast.saveFailed') })
      return false
    }
  }

  async function refresh(actorName: string, keptMine = false): Promise<string[]> {
    const id = current
    if (!id) return []
    await queue
    try {
      const [{ data }, subs] = await Promise.all([api.getTask(id), api.subtasks(id)])
      if (current !== id) return []
      const before = confirmed ?? task.value
      confirmed = data
      subtasks.value = subs.data
      render()
      const changed = before ? changedFields(before, data) : []
      if (changed.length > 0) {
        toast({
          variant: 'info',
          title: t('realtime.changed', { name: actorName, field: changed[0]! }),
          description: keptMine ? t('realtime.keptYours') : changed.length > 1 ? t('realtime.andMore', { count: changed.length - 1 }) : undefined,
        })
      }
      return changed
    } catch (error) {
      if (current === id && error instanceof HttpError && error.status === 404) {
        task.value = null
        missing.value = true
      }
      return []
    }
  }

  function versioned<T>(write: (version: number) => Promise<{ result: T; version: number }>): Promise<T> {
    const run = queue.then(async () => {
      const base = confirmed ?? task.value
      if (!base) throw new Error('no task')
      try {
        const { result, version } = await write(base.version)
        if (confirmed && version > confirmed.version) {
          confirmed = { ...confirmed, version }
          render()
          onChanged(confirmed)
        }
        return result
      } catch (error) {
        if (error instanceof HttpError && error.status === 409 && error.body?.current && typeof error.body.current === 'object') {
          confirmed = error.body.current as TaskPayload
          render()
          onChanged(confirmed)
          toast({ variant: 'info', title: t('project.toast.conflict') })
        }
        throw error
      }
    })
    queue = run.catch(() => undefined)
    return run
  }

  return { refresh, task, subtasks, loading, missing, open, update, setAssignees, updateSubtask, moveTo, addSubtask, addToProject, removeFromProject, remove, versioned }
}
