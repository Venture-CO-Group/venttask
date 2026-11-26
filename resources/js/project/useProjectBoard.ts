import { ref, type Ref } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { keyBetween } from './fractional'
import type { ProjectApi, TaskPayload } from './api'
import type { BoardTask, ProjectRole, Section } from './types'

/**
 * The list / board state of one project, with optimistic changes (CLAUDE.md rule 6): the screen
 * changes at once; a refusal puts it back and says so (never silently); a 409 takes the server's
 * version and says so. Destructive changes come with an Undo toast (rule 4).
 */
export interface ProjectBoard {
  role: Ref<ProjectRole>
  sections: Ref<Section[]>
  tasks: Ref<BoardTask[]>
  loading: Ref<boolean>
  load: () => Promise<void>
  task: (id: string) => BoardTask | undefined
  ordered: (sectionId: string | null) => BoardTask[]
  overLimit: (sectionId: string) => boolean
  update: (id: string, changes: Partial<BoardTask> & Record<string, unknown>) => Promise<void>
  move: (id: string, sectionId: string | null, at: { afterId?: string | null; beforeId?: string | null }) => Promise<boolean>
  create: (sectionId: string | null, title: string) => Promise<void>
  remove: (id: string) => Promise<void>
  bulk: (action: string, ids: string[], value?: Record<string, unknown>) => Promise<void>
  /** Takes a task as the server answered it elsewhere (the detail panel). */
  applyServer: (data: TaskPayload) => void
}

let tempSeq = 0

export function useProjectBoard(projectId: string, api: ProjectApi): ProjectBoard {
  const { t } = useI18n()
  const { toast } = useToast()
  const undo = useUndo()
  const role = ref<ProjectRole>('viewer')
  const sections = ref<Section[]>([])
  const tasks = ref<BoardTask[]>([])
  const loading = ref(true)

  const task = (id: string) => tasks.value.find((x) => x.id === id)
  const ordered = (sectionId: string | null) =>
    tasks.value.filter((x) => x.section_id === sectionId).sort((a, b) => (a.position < b.position ? -1 : a.position > b.position ? 1 : a.id < b.id ? -1 : 1))
  const isDone = (sectionId: string | null) => sections.value.find((s) => s.id === sectionId)?.is_done_column ?? false

  async function load(): Promise<void> {
    loading.value = true
    try {
      const board = await api.board(projectId)
      role.value = board.role
      sections.value = board.sections
      tasks.value = board.tasks
    } catch {
      toast({ variant: 'error', title: t('project.toast.loadFailed') })
    } finally {
      loading.value = false
    }
  }

  /** Copies the server's task over the local one (keeping this project's section and position). */
  function apply(id: string, data: TaskPayload): void {
    const local = task(id)
    if (!local) return
    const placement = data.projects?.find((p) => p.project_id === projectId)
    Object.assign(local, {
      title: data.title, assignee_sub: data.assignee_sub, priority: data.priority, start_on: data.start_on,
      due_on: data.due_on, due_at: data.due_at, completed: data.completed, completed_at: data.completed_at,
      version: data.version, ...(data.subtasks ? { subtasks: data.subtasks } : {}),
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

  function failed(error: unknown, snapshots: BoardTask[]): void {
    if (error instanceof HttpError && error.status === 409 && error.body && typeof error.body.current === 'object' && error.body.current) {
      const current = error.body.current as TaskPayload
      restore(snapshots)
      apply(current.id, current)
      toast({ variant: 'info', title: t('project.toast.conflict') })
      return
    }
    restore(snapshots)
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }

  // One PATCH at a time per task: the next one carries the version the previous answer gave, so
  // two quick edits never collide with each other (If-Match, rule 7).
  const queues = new Map<string, Promise<void>>()

  function update(id: string, changes: Partial<BoardTask> & Record<string, unknown>): Promise<void> {
    const local = task(id)
    if (!local || id.startsWith('tmp-')) return Promise.resolve()
    const snapshot = { ...local }
    Object.assign(local, changes, 'completed' in changes ? { completed_at: changes.completed ? new Date().toISOString() : null } : {})
    const run = (queues.get(id) ?? Promise.resolve()).then(async () => {
      try {
        const { data } = await api.updateTask(id, task(id)?.version ?? snapshot.version, changes)
        apply(id, data)
      } catch (error) {
        if (error instanceof HttpError && error.status === 409) {
          failed(error, [{ ...snapshot, version: task(id)?.version ?? snapshot.version }])
          return
        }
        // Only this change's fields jump back; a later pending change stays on screen.
        const row = task(id)
        if (row) {
          for (const key of Object.keys(changes) as (keyof BoardTask)[]) (row as unknown as Record<string, unknown>)[key] = snapshot[key]
          if ('completed' in changes) row.completed_at = snapshot.completed_at
        }
        toast({ variant: 'error', title: t('toast.saveFailed') })
      }
    })
    queues.set(id, run)
    return run
  }

  async function move(id: string, sectionId: string | null, at: { afterId?: string | null; beforeId?: string | null }): Promise<boolean> {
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
      const { data } = await api.moveTask(id, { project_id: projectId, section_id: sectionId, after_id: at.afterId ?? null, before_id: at.beforeId ?? null })
      apply(id, data)
      return true
    } catch (error) {
      failed(error, [snapshot])
      return false
    }
  }

  async function create(sectionId: string | null, title: string): Promise<void> {
    const temp: BoardTask = {
      id: `tmp-${++tempSeq}`, title, assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null,
      completed: false, completed_at: null, version: 1, created_at: new Date().toISOString(), section_id: sectionId,
      position: keyBetween(ordered(sectionId).at(-1)?.position ?? null, null), subtasks: { total: 0, done: 0 },
    }
    tasks.value.push(temp)
    try {
      const { data } = await api.createTask({ title, project_id: projectId, section_id: sectionId })
      // The reactive row (not the plain object pushed above) takes the saved id.
      const row = task(temp.id)
      if (row) row.id = data.id
      apply(data.id, data)
    } catch {
      tasks.value = tasks.value.filter((x) => x.id !== temp.id)
      toast({ variant: 'error', title: t('toast.saveFailed') })
    }
  }

  async function remove(id: string): Promise<void> {
    const local = task(id)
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
      else if (action === 'assign') local.assignee_sub = (value?.assignee_sub as string | null) ?? null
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

  return { role, sections, tasks, loading, load, task, ordered, overLimit, update, move, create, remove, bulk, applyServer: (data) => apply(data.id, data) }
}
