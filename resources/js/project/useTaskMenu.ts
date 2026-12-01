import { ref } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { contextMenuHandlers, useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import type { ProjectApi } from './api'
import { useTimer } from '@/time/timer'
import { openSaveTemplate } from '@/templates/dialogs'
import { isBulk, readChoice, taskMenuItems, type MenuTask, type TaskMenuPlace } from './taskMenu'

/**
 * M6.2 (B9 end): the task context menu wired to a place — the list, board, calendar, My Day, a
 * search hit. Right-click / Shift+F10 / the Menu key (desktop), the row's "···" button and a long
 * press that does not start a drag (phone) all open the same items. Every change is optimistic in
 * the place's own store (rule 6); the actions without one here (convert, remind, add to project)
 * say what happened in a toast and offer Undo where the server gives one (rule 4).
 */
export type PanelIntent = 'duplicate' | 'followUp' | 'subtask' | 'parent'

export interface TaskMenuRun<Task extends MenuTask> {
  /** The API of the task's workspace (My Day spans several). */
  api: (task: Task) => ProjectApi
  /** The task as the place holds it now (its version for If-Match). */
  find: (id: string) => (Task & { version: number }) | undefined
  /** The task's own link (U3). */
  href: (task: Task) => string
  open: (task: Task) => void
  /** Optimistic single-task change in the place's store (useProjectBoard.update and the like). */
  update?: (task: Task, changes: Record<string, unknown>) => void
  /** Optimistic bulk action on the selection (the bulk bar's). */
  bulk?: (action: string, ids: string[], value?: Record<string, unknown>) => void
  remove?: (task: Task) => void
  moveToSection?: (task: Task, sectionId: string) => void
  /** M6.3 N1: into another swimlane (sets that lane's field). */
  moveToLane?: (task: Task, lane: string) => void
  /** Open the task in the panel with a dialog or field ready (duplicate, follow-up, subtask, parent). */
  intent?: (task: Task, intent: PanelIntent) => void
  /** Read the place again (after a conversion or an Undo). */
  reload?: () => void
  /** The selection was acted on: clear it. */
  clearSelection?: () => void
  /** M6.4 T5: the workspace of the task (its timer starts there). */
  slug?: (task: Task) => string
  /** M6.10 (Figma 156:26299): the project the menu was opened in — "Save as template" offers "This project". */
  project?: () => { id: string; name: string } | null
}

export function useTaskMenu<Task extends MenuTask>(place: () => TaskMenuPlace, run: TaskMenuRun<Task>) {
  const { t } = useI18n()
  const { toast } = useToast()
  const undo = useUndo()
  const menu = useContextMenu()
  const stopwatch = useTimer()
  /** The row whose menu is open (it keeps the selected highlight meanwhile — dev note 2). */
  const contextId = ref<string | null>(null)

  const items = (task: Task): ContextMenuItem[] => {
    contextId.value = task.id
    return taskMenuItems(task, place(), t as never)
  }

  function failed(error: unknown) {
    if (error instanceof HttpError && error.status === 409) toast({ variant: 'info', title: t('project.toast.conflict') })
    else {
      const code = error instanceof HttpError ? error.code : undefined
      const known = code && ['parent_not_shared', 'parent_in_subtree', 'reminder_in_past', 'too_many_reminders'].includes(code)
      toast({ variant: 'error', title: t(known ? `tasklevel.errors.${code}` : 'toast.saveFailed') })
    }
  }

  async function select(task: Task, item: ContextMenuItem) {
    const p = place()
    const choice = readChoice(item.key, task, p.today)
    if (!choice) return
    const current = run.find(task.id) ?? (task as Task & { version: number })
    const bulk = isBulk(task, p)
    const ids = bulk ? [...(p.selection ?? [])] : [task.id]
    const href = run.href(task)
    switch (choice.kind) {
      case 'open':
        return run.open(task)
      case 'newTab':
        window.open(href, '_blank', 'noopener')
        return
      case 'copyLink':
        try {
          await navigator.clipboard.writeText(new URL(href, window.location.origin).toString())
          toast({ variant: 'success', title: t('project.panel.linkCopied') })
        } catch {
          toast({ variant: 'error', title: t('project.panel.linkNotCopied') })
        }
        return
      case 'complete':
        return run.update?.(task, { completed: choice.completed })
      case 'timer':
        if (run.slug) void stopwatch.toggle(run.slug(task), { id: task.id, title: task.title })
        return
      case 'subtask':
      case 'duplicate':
      case 'followUp':
        return run.intent?.(task, choice.kind)
      case 'template':
        return openSaveTemplate('task', task.id, task.title, { projectId: run.project?.()?.id ?? null, projectName: run.project?.()?.name ?? null, due: (current as { due_on?: string | null }).due_on ?? null })
      case 'convert': {
        if (choice.to === 'subtask') return run.intent?.(task, 'parent')
        if (choice.to === (current.type ?? 'task') && !current.parent_id) return
        try {
          const result = await run.api(task).convertTask(task.id, current.version, choice.to)
          run.reload?.()
          undo.offer({ token: result.undo_token, title: t(`tasklevel.convert.done.${choice.to}`), onUndone: () => run.reload?.() })
        } catch (error) {
          failed(error)
          run.reload?.()
        }
        return
      }
      case 'section':
        if (bulk) {
          run.bulk?.('move', ids, { section_id: choice.sectionId })
          run.clearSelection?.()
        } else run.moveToSection?.(task, choice.sectionId)
        return
      case 'lane':
        return run.moveToLane?.(task, choice.lane)
      case 'project':
        try {
          await run.api(task).addToProject(task.id, choice.projectId, null)
          toast({ variant: 'success', title: t('taskMenu.addedToProject', { project: p.projects?.find((x) => x.id === choice.projectId)?.name ?? '' }) })
          run.reload?.()
        } catch (error) {
          failed(error)
        }
        return
      case 'update':
        if (bulk) {
          run.bulk?.(choice.bulk, ids, choice.changes)
          run.clearSelection?.()
        } else run.update?.(task, choice.changes)
        return
      case 'remind':
        try {
          await run.api(task).addReminder(task.id, choice.at)
          toast({ variant: 'success', title: t('tasklevel.reminder.set') })
        } catch (error) {
          failed(error)
        }
        return
      case 'bulk':
        run.bulk?.(choice.action, ids, choice.action === 'complete' ? { completed: true } : undefined)
        run.clearSelection?.()
        return
      case 'delete':
        if (bulk) {
          run.bulk?.('delete', ids)
          run.clearSelection?.()
        } else run.remove?.(task)
        return
    }
  }

  const handlerCache = new Map<string, ReturnType<typeof contextMenuHandlers>>()
  /** Right-click and Shift+F10 / Menu key on a row or card. */
  function handlers(task: Task) {
    let h = handlerCache.get(task.id)
    if (!h) {
      h = contextMenuHandlers(
        () => {
          const now = run.find(task.id) ?? task
          return items(now as Task)
        },
        (item) => void select((run.find(task.id) ?? task) as Task, item),
      )
      handlerCache.set(task.id, h)
    }
    return h
  }

  /** The "···" button (and a long press): the menu under the button / finger. */
  function openFrom(task: Task, anchor: HTMLElement, at?: { x: number; y: number }) {
    const now = (run.find(task.id) ?? task) as Task
    const list = items(now)
    if (list.length === 0) return
    const box = anchor.getBoundingClientRect()
    menu.openAt(at?.x ?? box.left, at?.y ?? box.bottom, list, (item) => void select(now, item), anchor, { label: t('taskMenu.label', { title: now.title }) })
  }

  const isContext = (id: string) => menu.state.open && contextId.value === id

  return { handlers, openFrom, isContext, select }
}

/**
 * Phone (dev note 1): a long press opens the menu when no drag starts — moving the finger more than
 * a few pixels first is a drag or a scroll, and the menu stays shut. Returns pointer handlers.
 */
export function longPress(onPress: (event: PointerEvent) => void, ms = 500, slop = 8) {
  let timer: ReturnType<typeof setTimeout> | null = null
  let start: { x: number; y: number } | null = null
  let fired = false
  const cancel = () => {
    if (timer) clearTimeout(timer)
    timer = null
    start = null
  }
  return {
    onPointerdown(event: PointerEvent) {
      if (event.pointerType === 'mouse') return
      start = { x: event.clientX, y: event.clientY }
      fired = false
      timer = setTimeout(() => {
        timer = null
        fired = true
        onPress(event)
      }, ms)
    },
    onPointermove(event: PointerEvent) {
      if (start && Math.hypot(event.clientX - start.x, event.clientY - start.y) > slop) cancel()
    },
    onPointerup: cancel,
    onPointercancel: cancel,
    /** The tap that ends a long press does not also open the task. */
    onClickCapture(event: MouseEvent) {
      if (!fired) return
      fired = false
      event.preventDefault()
      event.stopPropagation()
    },
  }
}

/** What a list, board or calendar needs from the page's task menu. */
export interface TaskMenuBinding<Task extends MenuTask> {
  handlers: (task: Task) => ReturnType<typeof contextMenuHandlers>
  openFrom: (task: Task, anchor: HTMLElement, at?: { x: number; y: number }) => void
  isContext: (id: string) => boolean
}
