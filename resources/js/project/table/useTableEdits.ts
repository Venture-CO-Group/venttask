import type { Ref } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { fieldsApi, type FieldValue, type ProjectExtras } from '@/fields/api'
import { lastActor } from '../assigneeToasts'
import type { TaskPayload } from '../api'
import type { ProjectBoard, WriteNotify } from '../useProjectBoard'
import type { BoardTask, Priority } from '../types'
import { fieldIdOf, isField, type ColumnKey } from './columns'

/**
 * M7.4 (Figma 167:26614, dev note 2): a table cell's write. Optimistic (rule 6): the cell shows the new
 * value at once. A refusal puts it back and says which column, with Retry (a danger toast that stays);
 * a 409 (rule 7) keeps the newer server value and an info toast names who changed it. Never silent.
 * Task fields go through the board (PATCH, If-Match, one at a time per task); the assignee list is
 * its own PUT (M7.2a, its own toasts); the section is a move; labels and custom fields are the
 * Fields module's writes, which send the task's version too (ADR-0018).
 */
export interface TableEditsOptions {
  board: ProjectBoard
  slug: string
  extras: Ref<ProjectExtras | null>
  columnName: (key: ColumnKey) => string
  /** Reads labels and field values again (after a 409 on one of them). */
  reloadExtras: () => Promise<void>
}

export function useTableEdits(options: TableEditsOptions) {
  const { t } = useI18n()
  const { toast } = useToast()
  const { board, extras } = options

  function conflictToast(id: string): void {
    const name = lastActor(id)
    toast({
      variant: 'info',
      title: name ? t('table.toast.updatedBy', { name }) : t('table.toast.updatedBySomeone'),
      description: name ? t('table.toast.updatedByText', { name }) : t('table.toast.latest'),
    })
  }
  function failedToast(column: ColumnKey, retry: () => void): void {
    toast({
      variant: 'error',
      title: t('table.toast.failed', { column: options.columnName(column) }),
      description: t('table.toast.reverted'),
      duration: 0,
      action: { label: t('table.toast.retry'), onAction: retry },
    })
  }
  const notifier = (id: string, column: ColumnKey, retry: () => void): WriteNotify => (kind) => {
    if (kind === 'conflict') conflictToast(id)
    else failedToast(column, retry)
  }

  /** Takes the version a label / field write answered with, so the next PATCH sends it (rule 7). */
  function bump(id: string, version: number | undefined): void {
    const now = board.task(id)
    if (now && typeof version === 'number' && version > now.version) board.applyServer({ ...now, version } as unknown as TaskPayload)
  }

  /** What a label / field cell holds now (compared by value: a later pick is never undone by an earlier refusal). */
  const holds = (id: string, fieldId: string | null, value: FieldValue | string[]) => {
    const now = fieldId === null ? extras.value?.labels[id] : extras.value?.values[id]?.[fieldId]
    return JSON.stringify(now ?? null) === JSON.stringify(value ?? null)
  }

  async function writeExtras(task: BoardTask, column: ColumnKey, value: FieldValue | string[], retry: () => void): Promise<void> {
    const data = extras.value
    if (!data) return
    const id = task.id
    const fieldId = isField(column) ? fieldIdOf(column) : null
    const before = fieldId === null ? [...(data.labels[id] ?? [])] : (data.values[id]?.[fieldId] ?? null)
    if (fieldId === null) data.labels = { ...data.labels, [id]: value as string[] }
    else data.values = { ...data.values, [id]: { ...(data.values[id] ?? {}), [fieldId]: value as FieldValue } }
    const api = fieldsApi(options.slug)
    try {
      // On the task's own line (review): two quick ticks send the version the first answer gave.
      await board.queued(id, async () => {
        const version = fieldId === null
          ? (await api.setLabels(id, value as string[], board.task(id)?.version ?? task.version)).meta?.version
          : (await api.setValue(id, fieldId, value as FieldValue, board.task(id)?.version ?? task.version)).data?.version
        bump(id, version)
      })
    } catch (error) {
      // Only this cell jumps back, and only while it still shows what was refused.
      const current = extras.value
      if (current && holds(id, fieldId, value)) {
        if (fieldId === null) current.labels = { ...current.labels, [id]: before as string[] }
        else current.values = { ...current.values, [id]: { ...(current.values[id] ?? {}), [fieldId]: before as FieldValue } }
      }
      if (error instanceof HttpError && error.status === 409) {
        // The newer value stays: read the task and its labels / values as they are now.
        const server = error.body?.current
        if (server && typeof server === 'object') board.applyServer(server as TaskPayload)
        conflictToast(id)
        await options.reloadExtras()
        return
      }
      failedToast(column, retry)
    }
  }

  function edit(id: string, column: ColumnKey, value: unknown): void {
    const task = board.task(id)
    if (!task) return
    const retry = () => edit(id, column, value)
    const notify = notifier(id, column, retry)
    switch (column) {
      case 'title':
        if (typeof value === 'string' && value.trim() !== '' && value.trim() !== task.title) void board.update(id, { title: value.trim() }, notify)
        return
      case 'due':
        void board.update(id, { due_on: (value as string | null) ?? null }, notify)
        return
      case 'start':
        void board.update(id, { start_on: (value as string | null) ?? null }, notify)
        return
      case 'priority':
        void board.update(id, { priority: value as Priority }, notify)
        return
      case 'completed':
        void board.update(id, { completed: value === true }, notify)
        return
      case 'estimate':
        void board.update(id, { estimate_minutes: (value as number | null) ?? null }, notify)
        return
      case 'assignees':
        void board.setAssignees(id, value as string[])
        return
      case 'section':
        if (value !== task.section_id) void board.move(id, (value as string | null) ?? null, {}, notify)
        return
      case 'logged':
        return // read-only: the sum of the time entries
      default:
        void writeExtras(task, column, value as FieldValue | string[], retry)
    }
  }

  return { edit }
}
