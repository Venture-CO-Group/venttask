<script setup lang="ts">
import { computed, nextTick, onMounted, onBeforeUnmount, ref } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useVirtualRows } from '@/composables/useVirtualRows'
import { appearance } from '@/settings/appearance'
import { longPress, type TaskMenuBinding } from './useTaskMenu'
import { sectionMenuItems } from './taskMenu'
import { useContextMenu } from '@/composables/useContextMenu'
import { isTyping } from '@/composables/useHotkeys'
import AssigneesCell from './cells/AssigneesCell.vue'
import { assigneesOf } from './assignees'
import DueCell from './cells/DueCell.vue'
import PriorityCell from './cells/PriorityCell.vue'
import TaskLead from '@/tasklevel/TaskLead.vue'
import ApprovalBadge from '@/tasklevel/ApprovalBadge.vue'
import type { TaskGroup } from './view'
import type { BoardTask, Member, Priority } from './types'

/**
 * List view (Figma 113:1488, UI/UX 5.3): groups with a header, rows with inline cells, "Add task"
 * at a group's end (Enter keeps adding). Virtualized. Selection: ⌘/Ctrl-click, Shift-click range.
 * ⌘↑/↓ moves a row, ⌘←/→ to the previous / next section (the parent announces the new place).
 */
const props = defineProps<{
  groups: TaskGroup[]
  collapsed: string[]
  selected: string[]
  members: Member[]
  canEdit: boolean
  today: string
  locale: string
  weekStart: number
  groupLabel: (group: TaskGroup) => string
  timeZone?: string
  /** Labels and "show on cards" field values per task (M3.4); a colour is a design token reference. */
  chips?: Record<string, { text: string; color: string | null }[]>
  /** Just created with “New task” (B5): an accent outline for 1.2 s. */
  fresh?: string | null
  /** The signed-in account (M6.2: an approval waiting for me says so). */
  me?: string
  /** M6.2: the page's task menu (right-click, ···, long press). */
  menu?: TaskMenuBinding<BoardTask>
  /** M6.2 U3: a task's real link — ⌘/Ctrl- and middle-click open it in a new tab. */
  hrefOf?: (id: string) => string
  /** M6.2 (dev note 4): sections are managed here — a right-click on a section's header opens its menu. */
  canManage?: boolean
}>()
const emit = defineEmits<{
  toggleGroup: [key: string]
  select: [id: string, mode: 'toggle' | 'range' | 'only']
  update: [id: string, changes: Record<string, unknown>]
  create: [groupKey: string, title: string]
  moveKey: [id: string, direction: 'up' | 'down' | 'prev' | 'next']
  open: [id: string]
  column: [action: string, sectionId: string]
}>()
const { t } = useI18n()
const hintId = `list-hint-${Math.random().toString(36).slice(2)}`

// M6.2 (Figma 129:12777): right-click / Shift+F10 on a row, the row's ··· and a long press (phone)
// open the page's task menu; the row keeps the selected highlight while it is open.
const isContext = (id: string) => props.menu?.isContext(id) ?? false
const contextMenu = useContextMenu()
function onGroupContext(event: MouseEvent, group: TaskGroup) {
  if (!props.canManage || !group.section || isTyping(event.target)) return
  event.preventDefault()
  const sections = props.groups.filter((g) => g.section).map((g) => g.key)
  const items = sectionMenuItems(group.section, sections, group.tasks.filter((x) => !x.completed).length, t as never)
  contextMenu.openAt(event.clientX, event.clientY, items, (item) => emit('column', item.key, group.section!.id), event.currentTarget as HTMLElement, { label: t('project.columnMenu.label', { section: group.section.name }) })
}
const noMenu = { onContextmenu: () => undefined, onKeydown: () => undefined }
const rowMenu = (task: BoardTask) => props.menu?.handlers(task) ?? noMenu
const presses = new Map<string, ReturnType<typeof longPress>>()
function press(task: BoardTask) {
  let p = presses.get(task.id)
  if (!p) {
    p = longPress((event) => props.menu?.openFrom(task, event.target as HTMLElement, { x: event.clientX, y: event.clientY }))
    presses.set(task.id, p)
  }
  return p
}

type Row = { kind: 'group'; group: TaskGroup } | { kind: 'task'; task: BoardTask; group: TaskGroup } | { kind: 'add'; group: TaskGroup }
const rows = computed<Row[]>(() =>
  props.groups.flatMap((group): Row[] => {
    const open = !props.collapsed.includes(group.key)
    return [
      { kind: 'group', group },
      ...(open ? group.tasks.map((task): Row => ({ kind: 'task', task, group })) : []),
      ...(open && props.canEdit && group.section ? [{ kind: 'add', group } as Row] : []),
    ]
  }),
)
// M6.1 (U4): compact density — 32 px task rows (the CSS below says the same).
const heightOf = (row: Row) => (row.kind === 'task' ? (appearance.density === 'compact' ? 32 : 44) : 40)

const scroller = ref<HTMLElement>()
const viewport = ref(600)
const { visible, total, onScroll, scrollFor } = useVirtualRows(rows, heightOf, viewport)
let observer: ResizeObserver | undefined
onMounted(() => {
  if (!scroller.value) return
  viewport.value = scroller.value.clientHeight || 600
  if (typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(() => (viewport.value = scroller.value?.clientHeight || viewport.value))
    observer.observe(scroller.value)
  }
})
onBeforeUnmount(() => observer?.disconnect())

/** Focus a task row by id, scrolling it into view first (it may not be rendered yet). */
async function focusTask(id: string) {
  const index = rows.value.findIndex((r) => r.kind === 'task' && r.task.id === id)
  if (index < 0 || !scroller.value) return
  const top = scrollFor(index)
  if (top !== null) {
    scroller.value.scrollTop = top
    onScroll({ target: scroller.value } as unknown as Event)
  }
  await nextTick()
  scroller.value.querySelector<HTMLElement>(`[data-task-id="${id}"]`)?.focus()
}
defineExpose({ focusTask })

const editing = ref<string | null>(null)
const draft = ref('')
function startEdit(task: BoardTask) {
  if (!props.canEdit) return
  editing.value = task.id
  draft.value = task.title
  void nextTick(() => scroller.value?.querySelector<HTMLInputElement>('.row__edit')?.focus())
}
function commitEdit(task: BoardTask) {
  const title = draft.value.trim()
  editing.value = null
  if (title !== '' && title !== task.title) emit('update', task.id, { title })
  void focusTask(task.id)
}

const adding = ref<string | null>(null)
const newTitle = ref('')
function startAdd(key: string) {
  adding.value = key
  newTitle.value = ''
  void nextTick(() => scroller.value?.querySelector<HTMLInputElement>('.add__input')?.focus())
}
function commitAdd(key: string, keepOpen: boolean) {
  const title = newTitle.value.trim()
  if (title !== '') emit('create', key, title)
  newTitle.value = ''
  if (!keepOpen) adding.value = null
}

/**
 * U3: the title is a real link. A plain click opens the panel; ⌘/Ctrl- (and middle-) click is the
 * browser's — a new tab. Shift-click selects a range like the rest of the row (U1); ⌘/Ctrl-click on
 * the row outside the title toggles it. Enter edits inline.
 */
function onTitleClick(event: MouseEvent, task: BoardTask) {
  if (event.metaKey || event.ctrlKey || event.altKey || event.button !== 0) {
    event.stopPropagation() // the row must not also toggle the selection
    if (!props.hrefOf) {
      event.preventDefault()
      emit('select', task.id, 'toggle')
    }
    return
  }
  event.preventDefault()
  if (event.shiftKey) emit('select', task.id, 'range')
  else emit('open', task.id)
}

function onRowClick(event: MouseEvent, task: BoardTask) {
  if ((event.target as HTMLElement).closest('button, input, [role="dialog"]')) return
  if (event.metaKey || event.ctrlKey) emit('select', task.id, 'toggle')
  else if (event.shiftKey) emit('select', task.id, 'range')
}

function onRowKey(event: KeyboardEvent, task: BoardTask) {
  if (event.target !== event.currentTarget) return
  const mod = event.metaKey || event.ctrlKey
  const move = mod && ({ ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'prev', ArrowRight: 'next' } as const)[event.key as 'ArrowUp']
  if (move && props.canEdit) {
    event.preventDefault()
    emit('moveKey', task.id, move)
  } else if (!mod && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
    event.preventDefault()
    const ids = rows.value.filter((r): r is Extract<Row, { kind: 'task' }> => r.kind === 'task').map((r) => r.task.id)
    const next = ids[ids.indexOf(task.id) + (event.key === 'ArrowDown' ? 1 : -1)]
    // U1: Shift+↑/↓ extends the selection from this row.
    if (event.shiftKey && next) {
      if (!props.selected.includes(task.id)) emit('select', task.id, 'toggle')
      emit('select', next, 'range')
    }
    if (next) void focusTask(next)
  } else if (event.key === 'Enter' && mod && props.hrefOf) {
    // U3: ⌘/Ctrl+Enter opens the task in a new tab (the menu's "Open in new tab").
    event.preventDefault()
    window.open(props.hrefOf(task.id), '_blank', 'noopener')
  } else if (event.key === 'Enter') {
    event.preventDefault()
    startEdit(task)
  } else if (event.key === ' ' || event.key === 'x') {
    event.preventDefault()
    emit('select', task.id, 'toggle')
  }
}
</script>

<template>
  <div class="list" role="grid" aria-multiselectable="true" :aria-rowcount="rows.length + 1" :aria-label="t('project.views.list')" :aria-describedby="hintId">
    <p :id="hintId" class="sr">{{ t('project.keyboardHint') }}</p>
    <div class="list__head" role="row" aria-rowindex="1">
      <span class="list__lead" />
      <span class="list__title" role="columnheader">{{ t('project.column.task') }}</span>
      <span class="list__due" role="columnheader">{{ t('project.column.due') }}</span>
      <span class="list__prio" role="columnheader" :title="t('project.column.priority')"><VtIcon name="flag" :size="12" /><span class="sr">{{ t('project.column.priority') }}</span></span>
      <span class="list__who" role="columnheader" :title="t('project.column.assignee')"><VtIcon name="user" :size="12" /><span class="sr">{{ t('project.column.assignee') }}</span></span>
    </div>
    <div ref="scroller" class="list__body" @scroll="onScroll">
      <div class="list__spacer" :style="{ height: `${total}px` }">
        <template v-for="{ row, index, top } in visible" :key="row.kind === 'task' ? row.task.id : `${row.kind}-${row.group.key}`">
          <div
            v-if="row.kind === 'group'"
            class="group"
            role="row"
            :aria-rowindex="index + 2"
            :style="{ transform: `translateY(${top}px)` }"
            @contextmenu="onGroupContext($event, row.group)"
          >
            <span role="gridcell" class="group__cell">
            <button type="button" class="group__toggle" :aria-expanded="!collapsed.includes(row.group.key)" @click="emit('toggleGroup', row.group.key)">
              <VtIcon :name="collapsed.includes(row.group.key) ? 'chevron-right' : 'chevron-down'" :size="14" />
              <span class="group__name">{{ groupLabel(row.group) }}</span>
            </button>
            <span class="count">{{ row.group.tasks.length }}</span>
            <span v-if="row.group.section?.is_done_column" class="group__hint">{{ t('project.doneHint') }}</span>
            </span>
          </div>

          <div
            v-else-if="row.kind === 'task'"
            class="row"
            role="row"
            tabindex="0"
            :data-task-id="row.task.id"
            :aria-rowindex="index + 2"
            :aria-selected="selected.includes(row.task.id)"
            :class="{ 'is-selected': selected.includes(row.task.id), 'is-done': row.task.completed, 'is-context': isContext(row.task.id), 'is-fresh': fresh === row.task.id }"
            :style="{ transform: `translateY(${top}px)` }"
            @click="onRowClick($event, row.task)"
            @keydown="rowMenu(row.task).onKeydown($event); onRowKey($event, row.task)"
            @contextmenu="rowMenu(row.task).onContextmenu($event)"
            @pointerdown="press(row.task).onPointerdown($event)"
            @pointermove="press(row.task).onPointermove($event)"
            @pointerup="press(row.task).onPointerup()"
            @pointercancel="press(row.task).onPointercancel()"
            @click.capture="press(row.task).onClickCapture($event)"
          >
            <span role="gridcell" class="row__lead">
            <button
              v-if="selected.length > 0"
              type="button"
              class="row__select"
              role="checkbox"
              :aria-checked="selected.includes(row.task.id)"
              :aria-label="t('project.select', { title: row.task.title })"
              @click="emit('select', row.task.id, 'toggle')"
            >
              <VtIcon v-if="selected.includes(row.task.id)" name="check" :size="12" />
            </button>
            <TaskLead
              v-else
              class="row__mark"
              :task="row.task"
              :disabled="!canEdit"
              @toggle="emit('update', row.task.id, { completed: !row.task.completed })"
              @decide="emit('open', row.task.id)"
            />
            </span>
            <span class="list__title row__title" role="gridcell">
              <input
                v-if="editing === row.task.id"
                v-model="draft"
                class="row__edit"
                :aria-label="t('project.rename', { title: row.task.title })"
                maxlength="500"
                @keydown.enter.prevent="commitEdit(row.task)"
                @keydown.esc.prevent="editing = null; focusTask(row.task.id)"
                @blur="commitEdit(row.task)"
               />
              <a v-else class="row__text" :class="{ 'is-milestone': row.task.type === 'milestone' }" :href="hrefOf ? hrefOf(row.task.id) : '#'" data-testid="task-link" @click.stop="onTitleClick($event, row.task)">{{ row.task.title }}</a>
              <ApprovalBadge v-if="row.task.type === 'approval' && me" :task="row.task" :me="me" />
              <span v-if="row.task.blocked" class="row__sub row__sub--blocked" :title="t('project.waiting.blocked')"><VtIcon name="clock" :size="12" /><span class="sr">{{ t('project.waiting.blocked') }}</span></span>
              <span v-if="row.task.recurrence" class="row__sub" :title="t('project.repeat.repeats')"><VtIcon name="repeat" :size="12" /><span class="sr">{{ t('project.repeat.repeats') }}</span></span>
              <span v-for="chip in chips?.[row.task.id] ?? []" :key="chip.text" class="row__chip" :class="{ 'is-plain': !chip.color }" :style="chip.color ? { '--chip': chip.color } : undefined">{{ chip.text }}</span>
              <span v-if="row.task.subtasks.total > 0" class="row__sub" :title="t('project.subtasks', { done: row.task.subtasks.done, total: row.task.subtasks.total })">
                <VtIcon name="branch" :size="12" /><span aria-hidden="true">{{ row.task.subtasks.done }}/{{ row.task.subtasks.total }}</span>
                <span class="sr">{{ t('project.subtasks', { done: row.task.subtasks.done, total: row.task.subtasks.total }) }}</span>
              </span>
              <span v-if="(row.task.comments ?? 0) > 0" class="row__sub" :title="t('project.commentCount', { count: row.task.comments ?? 0 })">
                <VtIcon name="message" :size="12" /><span aria-hidden="true">{{ row.task.comments }}</span>
                <span class="sr">{{ t('project.commentCount', { count: row.task.comments ?? 0 }) }}</span>
              </span>
              <button v-if="menu" type="button" class="row__more" :aria-label="t('taskMenu.label', { title: row.task.title })" data-testid="task-more" @click.stop="menu.openFrom(row.task, $event.currentTarget as HTMLElement)"><VtIcon name="more" :size="14" /></button>
            </span>
            <span class="list__due" role="gridcell">
              <DueCell :task="row.task" :today="today" :locale="locale" :week-start="weekStart" :time-zone="timeZone" :disabled="!canEdit" @change="(iso) => emit('update', row.task.id, { due_on: iso })" />
            </span>
            <span class="list__prio" role="gridcell">
              <PriorityCell :priority="row.task.priority" :task-title="row.task.title" :disabled="!canEdit" @change="(p: Priority) => emit('update', row.task.id, { priority: p })" />
            </span>
            <span class="list__who" role="gridcell">
              <AssigneesCell :assignees="assigneesOf(row.task)" :members="members" :me="me" :task-title="row.task.title" :disabled="!canEdit" @change="(list) => emit('update', row.task.id, { assignees: list })" />
            </span>
          </div>

          <div v-else class="add" role="row" :aria-rowindex="index + 2" :style="{ transform: `translateY(${top}px)` }">
            <span role="gridcell" class="add__cell">
            <VtIcon name="plus" :size="16" />
            <input
              v-if="adding === row.group.key"
              v-model="newTitle"
              class="add__input"
              maxlength="500"
              :placeholder="t('project.addTaskPlaceholder')"
              :aria-label="t('project.addTaskIn', { section: groupLabel(row.group) })"
              @keydown.enter.prevent="commitAdd(row.group.key, true)"
              @keydown.esc.prevent="adding = null"
              @blur="commitAdd(row.group.key, false)"
             />
            <button v-else type="button" class="add__button" @click="startAdd(row.group.key)">{{ t('project.addTask') }}</button>
            </span>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>

<style scoped>
.row__sub--blocked {
  color: var(--vt-status-warning);
}
.row__chip {
  flex: none;
  max-width: calc(var(--vt-space-14) * 2);
  padding: 0 var(--vt-space-2);
  overflow: hidden;
  border-radius: var(--vt-radius-full);
  /* H43: app/* hues are for AppIcon / GlowLine only — text takes a text token (AA in both themes); the hue tints the chip. */
  background: color-mix(in srgb, var(--chip) 22%, transparent);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.row__chip.is-plain {
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
}
.list {
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.list__head,
.row,
.group,
.add {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: 0 var(--vt-space-4);
}
.list__head {
  height: var(--vt-space-8);
  border-bottom: 1px solid var(--vt-border-subtle);
  background: var(--vt-bg-raised);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.list__body {
  position: relative;
  height: max(calc(var(--vt-space-14) * 6), calc(100vh - var(--vt-space-14) * 5));
  overflow-y: auto;
  overscroll-behavior: contain;
}
.list__spacer {
  position: relative;
}
.group__cell,
.add__cell {
  display: flex;
  flex: 1;
  align-items: center;
  gap: var(--vt-space-2);
}
.add__cell {
  gap: var(--vt-space-3);
}
.row__lead {
  display: inline-flex;
  flex: none;
}
.list__lead {
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  flex: none;
}
.list__title {
  display: flex;
  flex: 1;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-width: 0;
}
.list__due {
  /* M6.2 T4: room for a range ("Dec 1 → Dec 5"). */
  width: calc(var(--vt-space-10) * 3);
  flex: none;
}
.list__prio {
  display: flex;
  width: var(--vt-space-5);
  flex: none;
  justify-content: center;
}
.list__who {
  display: flex;
  /* M7.2a (Figma 182:28657): room for three avatars and “+N”. */
  width: calc(var(--vt-space-10) * 2);
  flex: none;
  justify-content: flex-start;
}
/* M6.2: the row's ··· — at the end of the title cell on hover / focus, always there on touch screens. */
.row__more {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  margin-inline-start: auto;
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
  opacity: 0;
}
.row:hover .row__more,
.row:focus-within .row__more,
.row.is-context .row__more {
  opacity: 1;
}
.row__more:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
@media (pointer: coarse) {
  .row__more {
    opacity: 1;
  }
}
.group,
.row,
.add {
  position: absolute;
  inset: 0 0 auto 0;
  will-change: transform;
}
.group {
  gap: var(--vt-space-2);
  height: var(--vt-space-10);
  background: var(--vt-bg-raised);
}
.group__toggle {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.group__toggle[aria-expanded='false'] {
  color: var(--vt-text-secondary);
}
.group__toggle:focus-visible,
.row:focus-visible,
.row__check:focus-visible,
.row__select:focus-visible,
.row__text:focus-visible,
.row__more:focus-visible,
.add__button:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.group__hint {
  margin-left: auto;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.count {
  padding: calc(var(--vt-space-1) / 4) calc(var(--vt-space-2) - var(--vt-space-1) / 4);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.row {
  height: calc(var(--vt-space-10) + var(--vt-space-1));
  box-sizing: border-box;
  border-bottom: 1px solid var(--vt-border-subtle);
  background: var(--vt-surface-1);
  transition: background var(--vt-motion-instant-duration) var(--vt-motion-instant-easing);
}
.row:hover {
  background: var(--vt-surface-hover);
}
.row.is-fresh {
  outline: 2px solid var(--vt-accent-line);
  outline-offset: -2px;
}
.row.is-selected,
.row.is-context {
  background: var(--vt-accent-soft);
  box-shadow: inset 2px 0 0 var(--vt-accent-line);
}
.row__check,
.row__select {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1.5px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-on-accent);
  cursor: pointer;
}
.row__select {
  border-radius: var(--vt-radius-sm);
}
.row__select[aria-checked='true'],
.row__check[aria-checked='true'] {
  border-color: var(--vt-accent);
  background: var(--vt-accent);
}
.row__check:disabled {
  cursor: default;
}
.row__text {
  all: unset;
  min-width: calc(var(--vt-space-10) * 2); /* the title never collapses to nothing (390 px phone) */
  overflow: hidden;
  cursor: pointer;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.row__text.is-milestone {
  font: var(--vt-type-body-m-medium);
}
.row.is-done .row__text {
  color: var(--vt-text-secondary);
  text-decoration: line-through;
}
.row__edit,
.add__input {
  flex: 1;
  min-width: 0;
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-accent-line);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m);
}
.row__sub {
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.add {
  height: var(--vt-space-10);
  color: var(--vt-text-secondary);
}
.add__button {
  all: unset;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
/* Phone: the columns need more than the screen — the list scrolls sideways (head and rows together)
   instead of squeezing the title to 0 px. */
@media (max-width: 640px) {
  .list {
    overflow-x: auto;
  }
  .list__head,
  .list__body {
    min-width: calc(var(--vt-space-14) * 9);
  }
}
/* M6.1 (U4): compact density — 32 px rows, Body/S. */
:root[data-density='compact'] .row {
  height: var(--vt-space-8);
  font: var(--vt-type-body-s);
}
</style>
