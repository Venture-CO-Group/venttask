<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { VtButton, VtEmptyState, VtIcon, VtSkeleton } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useVirtualRows } from '@/composables/useVirtualRows'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import { isTyping } from '@/composables/useHotkeys'
import type { CustomField, Label, ProjectExtras } from '@/fields/api'
import { longPress, type TaskMenuBinding } from '../useTaskMenu'
import type { TaskGroup } from '../view'
import type { BoardTask, Member, Section, SortLevel, ViewPreferences } from '../types'
import TableCell from './TableCell.vue'
import {
  addSortLevel, columnWidth, fieldIdOf, filterKindOf, groupOf, hideColumn, isField, moveColumn, removeSortLevel,
  setSortLevel, sortKeyOf, MAX_SORT_LEVELS, MAX_WIDTH, MIN_WIDTH, type ColumnKey,
} from './columns'

/**
 * The Table view (Figma 167:26614, dev notes 1–5): one row per task, the columns the person chose, a
 * sticky header and a pinned Title column, windowed rows (1000+ tasks), a grid you can drive from the
 * keyboard (arrows, Enter edits, Esc leaves, Tab / Shift+Tab, Shift+Space selects) and a header menu
 * per column (sort, then-by, group, filter, hide, move). It shows and asks; the page writes.
 */
const props = defineProps<{
  groups: TaskGroup[]
  collapsed: string[]
  selected: string[]
  columns: ColumnKey[]
  widths: Record<string, number>
  levels: SortLevel[]
  group: NonNullable<ViewPreferences['group']>
  members: Member[]
  sections: Section[]
  labels: Label[]
  extras: ProjectExtras | null
  canEdit: boolean
  today: string
  locale: string
  weekStart: number
  timeZone?: string
  me?: string
  groupLabel: (group: TaskGroup) => string
  columnName: (key: ColumnKey) => string
  hrefOf?: (id: string) => string
  menu?: TaskMenuBinding<BoardTask>
  fresh?: string | null
  loading?: boolean
  /** Some filter is on (the empty state offers to clear them). */
  filtered?: boolean
  /** A phone: no selection column, a narrower pinned Title (Figma 170:27274). */
  phone?: boolean
}>()
const emit = defineEmits<{
  toggleGroup: [key: string]
  select: [id: string, mode: 'toggle' | 'range' | 'only']
  selectAll: [ids: string[]]
  open: [id: string]
  create: [groupKey: string, title: string]
  edit: [id: string, column: ColumnKey, value: unknown]
  layout: [patch: { columns?: ColumnKey[]; widths?: Record<string, number> }]
  sort: [levels: SortLevel[]]
  group: [group: NonNullable<ViewPreferences['group']>]
  filter: [column: ColumnKey]
  picker: []
  clearFilters: []
}>()
const { t } = useI18n()
const hintId = `table-hint-${Math.random().toString(36).slice(2)}`

// ---- geometry ----------------------------------------------------------------------------------
const live = ref<Record<string, number>>({}) // a header edge being dragged
const widthOf = (key: ColumnKey) => {
  const width = live.value[key] ?? columnWidth(props.widths, key)
  return key === 'title' && props.phone ? Math.min(width, 150) : width
}
const leadWidth = computed(() => (props.phone ? 0 : 40))
const ADD_WIDTH = 40
const totalWidth = computed(() => leadWidth.value + props.columns.reduce((sum, key) => sum + widthOf(key), 0) + ADD_WIDTH)
const fieldOf = (key: ColumnKey): CustomField | undefined => (isField(key) ? props.extras?.fields.find((f) => f.id === fieldIdOf(key)) : undefined)

// ---- rows (windowed) ---------------------------------------------------------------------------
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
const taskRows = computed(() => rows.value.filter((r): r is Extract<Row, { kind: 'task' }> => r.kind === 'task'))
/** A task row's place among the task rows (aria-rowindex) — one lookup per rendered row, never a scan. */
const rowIndexOf = computed(() => new Map(taskRows.value.map((r, i) => [r.task.id, i])))
const taskCount = computed(() => props.groups.reduce((n, g) => n + g.tasks.length, 0))
const heightOf = (row: Row) => (row.kind === 'task' ? 40 : row.kind === 'group' ? 36 : 32)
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

// ---- focus: one cell is the grid's tab stop (roving tabindex) ----------------------------------------
const firstCol = computed(() => (props.phone ? 1 : 0))
const lastCol = computed(() => props.columns.length)
const active = ref<{ id: string; col: number } | null>(null)
const tabStop = computed(() => {
  const rendered = visible.value.filter((v) => v.row.kind === 'task').map((v) => (v.row as Extract<Row, { kind: 'task' }>).task.id)
  if (active.value && rendered.includes(active.value.id)) return active.value
  return rendered[0] ? { id: rendered[0], col: 1 } : null
})
const isStop = (id: string, col: number) => tabStop.value?.id === id && tabStop.value.col === col

async function focusCell(id: string, col: number): Promise<void> {
  active.value = { id, col }
  const index = rows.value.findIndex((r) => r.kind === 'task' && r.task.id === id)
  if (index < 0 || !scroller.value) return
  const top = scrollFor(index)
  if (top !== null) {
    scroller.value.scrollTop = top
    onScroll({ target: scroller.value } as unknown as Event)
  }
  await nextTick()
  const cell = scroller.value.querySelector<HTMLElement>(`[data-task-id="${id}"] [data-col="${col}"]`)
  cell?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' })
  cell?.focus({ preventScroll: true })
}
/** Closing the panel hands focus back to the task's row (UI/UX 5.3). */
function focusTask(id: string): Promise<void> {
  return focusCell(id, 1)
}
defineExpose({ focusTask, scroller })

// ---- editing in place ------------------------------------------------------------------------------
const editing = ref<{ id: string; col: number } | null>(null)
const isInline = (task: BoardTask, key: ColumnKey) =>
  key === 'title' || key === 'estimate' || ['text', 'number'].includes(fieldOf(key)?.type ?? '')
const writable = (key: ColumnKey) =>
  props.canEdit && key !== 'logged' && ((key !== 'labels' && !isField(key)) || props.extras?.editable === true)

function startEdit(task: BoardTask, col: number): void {
  const key = props.columns[col - 1]
  if (!key || !writable(key)) return
  if (isInline(task, key)) {
    editing.value = { id: task.id, col }
    return
  }
  // A picker cell: its own control opens (the existing cells, a menu, a date picker).
  const cell = scroller.value?.querySelector<HTMLElement>(`[data-task-id="${task.id}"] [data-col="${col}"]`)
  const control = cell?.querySelector<HTMLElement>('button:not([disabled]), [role="button"], [aria-haspopup]')
  control?.click()
}
function onDone(task: BoardTask, col: number, how: 'save' | 'cancel' | 'next' | 'prev'): void {
  editing.value = null
  if (how === 'next' || how === 'prev') void step(task.id, col, how === 'next' ? 1 : -1)
  else void focusCell(task.id, col)
}

// ---- keyboard (dev note 3) -------------------------------------------------------------------------
function cellOf(target: EventTarget | null): { id: string; col: number; el: HTMLElement } | null {
  const el = (target as HTMLElement | null)?.closest?.('[data-col]') as HTMLElement | null
  const id = el?.closest('[data-task-id]')?.getAttribute('data-task-id')
  return el && id ? { id, col: Number(el.dataset.col), el } : null
}
/** Tab / Shift+Tab: the next / previous cell, on to the next row; false at the grid's edge. */
async function step(id: string, col: number, dir: 1 | -1): Promise<boolean> {
  const ids = taskRows.value.map((r) => r.task.id)
  let row = ids.indexOf(id)
  let next = col + dir
  if (next > lastCol.value) {
    row++
    next = firstCol.value
  } else if (next < firstCol.value) {
    row--
    next = lastCol.value
  }
  const target = ids[row]
  if (!target) return false
  await focusCell(target, next)
  return true
}

async function onKey(event: KeyboardEvent): Promise<void> {
  const cell = cellOf(event.target)
  if (!cell || isTyping(event.target)) return
  const task = taskRows.value.find((r) => r.task.id === cell.id)?.task
  if (!task) return
  // Shift+F10 / the Menu key: the task's menu (M6.2).
  props.menu?.handlers(task).onKeydown(event)
  if (event.defaultPrevented) return
  const onCell = event.target === cell.el
  if (event.key === 'Escape' && !onCell) {
    // Esc leaves a control inside the cell (a menu button, a picker's trigger) back to the cell.
    event.preventDefault()
    cell.el.focus()
    return
  }
  if (!onCell) return
  const ids = taskRows.value.map((r) => r.task.id)
  const index = ids.indexOf(cell.id)
  const mod = event.metaKey || event.ctrlKey
  switch (event.key) {
    case 'ArrowDown':
    case 'ArrowUp': {
      event.preventDefault()
      const next = ids[index + (event.key === 'ArrowDown' ? 1 : -1)]
      if (next && event.shiftKey) {
        if (!props.selected.includes(cell.id)) emit('select', cell.id, 'toggle')
        emit('select', next, 'range')
      }
      if (next) await focusCell(next, cell.col)
      return
    }
    case 'ArrowLeft':
    case 'ArrowRight': {
      event.preventDefault()
      const col = Math.min(lastCol.value, Math.max(firstCol.value, cell.col + (event.key === 'ArrowRight' ? 1 : -1)))
      await focusCell(cell.id, col)
      return
    }
    case 'Home':
    case 'End': {
      event.preventDefault()
      const target = mod ? ids[event.key === 'Home' ? 0 : ids.length - 1]! : cell.id
      await focusCell(target, event.key === 'Home' ? firstCol.value : lastCol.value)
      return
    }
    case 'Tab': {
      if (await step(cell.id, cell.col, event.shiftKey ? -1 : 1)) event.preventDefault()
      return
    }
    case 'Enter': {
      event.preventDefault()
      if (mod && props.hrefOf) window.open(props.hrefOf(task.id), '_blank', 'noopener')
      else if (cell.col === 0) emit('select', task.id, 'toggle')
      else startEdit(task, cell.col)
      return
    }
    case ' ': {
      event.preventDefault()
      if (event.shiftKey || cell.col === 0) emit('select', task.id, 'toggle')
      return
    }
  }
}

// ---- pointer: rows, title links, selection ------------------------------------------------------------
function onRowClick(event: MouseEvent, task: BoardTask): void {
  const cell = cellOf(event.target)
  if (cell) active.value = { id: task.id, col: cell.col }
  if ((event.target as HTMLElement).closest('button, input, a, [role="dialog"]')) return
  if (event.metaKey || event.ctrlKey) emit('select', task.id, 'toggle')
  else if (event.shiftKey) emit('select', task.id, 'range')
}
/** U3: a plain click opens the panel; ⌘/Ctrl-click is the browser's new tab; Shift-click a range. */
function onTitleClick(event: MouseEvent, task: BoardTask): void {
  if (event.metaKey || event.ctrlKey || event.altKey || event.button !== 0) {
    event.stopPropagation()
    if (!props.hrefOf) event.preventDefault()
    return
  }
  event.preventDefault()
  if (event.shiftKey) emit('select', task.id, 'range')
  else emit('open', task.id)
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
const shownIds = computed(() => taskRows.value.map((r) => r.task.id))
const allSelected = computed(() => shownIds.value.length > 0 && shownIds.value.every((id) => props.selected.includes(id)))
function toggleAll(): void {
  emit('selectAll', allSelected.value ? [] : shownIds.value)
}

// ---- adding a task at a group's end --------------------------------------------------------------------
const adding = ref<string | null>(null)
const newTitle = ref('')
function startAdd(key: string) {
  adding.value = key
  newTitle.value = ''
  void nextTick(() => scroller.value?.querySelector<HTMLInputElement>('.ta__input')?.focus())
}
function commitAdd(key: string, keepOpen: boolean) {
  const title = newTitle.value.trim()
  if (title !== '') emit('create', key, title)
  newTitle.value = ''
  if (!keepOpen) adding.value = null
}

// ---- header: sort state, the column menu, resizing ------------------------------------------------------
const levelOf = (key: ColumnKey) => {
  const field = sortKeyOf(key, props.extras?.fields ?? [])
  const at = field ? props.levels.findIndex((l) => l.field === field) : -1
  return at < 0 ? null : { index: at + 1, dir: props.levels[at]!.dir }
}
const ariaSort = (key: ColumnKey) => {
  const level = levelOf(key)
  return level?.index === 1 ? (level.dir === 'asc' ? 'ascending' : 'descending') : undefined
}

const contextMenu = useContextMenu()
function openHeaderMenu(event: MouseEvent | KeyboardEvent, key: ColumnKey): void {
  const button = event.currentTarget as HTMLElement
  const fields = props.extras?.fields ?? []
  const name = props.columnName(key)
  const sortField = sortKeyOf(key, fields)
  const level = levelOf(key)
  const group = groupOf(key)
  const at = props.columns.indexOf(key)
  const items: ContextMenuItem[] = []
  if (sortField) {
    items.push(
      { key: 'asc', label: t('table.header.sortAsc'), icon: 'list', checked: level?.dir === 'asc' && props.levels.length === 1, testid: 'col-sort-asc' },
      { key: 'desc', label: t('table.header.sortDesc'), icon: 'list', checked: level?.dir === 'desc' && props.levels.length === 1, testid: 'col-sort-desc' },
      level
        ? { key: 'unsort', label: t('table.header.removeSort'), icon: 'x', testid: 'col-sort-remove' }
        : { key: 'then', label: t('table.header.addSort'), icon: 'plus', disabled: props.levels.length >= MAX_SORT_LEVELS, testid: 'col-sort-then' },
    )
  }
  if (group) items.push({ key: 'group', label: t('table.header.groupBy', { column: name }), icon: 'layers', checked: props.group === group, testid: 'col-group' })
  if (filterKindOf(key, fields)) items.push({ key: 'filter', label: t('table.header.filterBy', { column: name }), icon: 'filter', testid: 'col-filter' })
  if (key !== 'title') {
    items.push(
      { key: 'hide', label: t('table.header.hide'), icon: 'eye-off', divider: items.length > 0, testid: 'col-hide' },
      { key: 'left', label: t('table.header.moveLeft'), icon: 'chevron-right', shortcut: 'Alt ←', disabled: at <= 1, testid: 'col-left' },
      { key: 'right', label: t('table.header.moveRight'), icon: 'chevron-right', shortcut: 'Alt →', disabled: at >= props.columns.length - 1, testid: 'col-right' },
    )
  }
  if (items.length === 0) return
  items[0] = { ...items[0]!, section: name }
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.left, box.bottom + 4, items, (item) => {
    if (item.key === 'asc' || item.key === 'desc') emit('sort', setSortLevel(props.levels, sortField!, item.key))
    else if (item.key === 'then') emit('sort', addSortLevel(props.levels, sortField!, 'asc'))
    else if (item.key === 'unsort') emit('sort', removeSortLevel(props.levels, sortField!))
    else if (item.key === 'group' && group) emit('group', group)
    else if (item.key === 'filter') emit('filter', key)
    else if (item.key === 'hide') emit('layout', { columns: hideColumn(props.columns, key) })
    else if (item.key === 'left' || item.key === 'right') void moveHeader(key, item.key === 'left' ? -1 : 1)
  }, button, { label: t('table.header.menu', { column: name }) })
}
async function moveHeader(key: ColumnKey, step: -1 | 1): Promise<void> {
  const next = moveColumn(props.columns, key, step)
  if (next === props.columns) return
  emit('layout', { columns: next })
  await nextTick()
  scroller.value?.querySelector<HTMLElement>(`[data-header="${key}"]`)?.focus()
}
function onHeaderKey(event: KeyboardEvent, key: ColumnKey): void {
  if (event.altKey && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
    event.preventDefault()
    void moveHeader(key, event.key === 'ArrowLeft' ? -1 : 1)
  }
}

let drag: { key: ColumnKey; x: number; width: number } | null = null
function onResizeStart(event: PointerEvent, key: ColumnKey): void {
  event.preventDefault()
  drag = { key, x: event.clientX, width: widthOf(key) }
  ;(event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId)
}
function onResizeMove(event: PointerEvent): void {
  if (!drag) return
  const width = Math.min(MAX_WIDTH, Math.max(MIN_WIDTH, Math.round(drag.width + event.clientX - drag.x)))
  live.value = { ...live.value, [drag.key]: width }
}
function onResizeEnd(): void {
  if (!drag) return
  const width = live.value[drag.key]
  const key = drag.key
  drag = null
  live.value = {}
  if (width !== undefined) emit('layout', { widths: { ...props.widths, [key]: width } })
}
function onResizeKey(event: KeyboardEvent, key: ColumnKey): void {
  if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return
  event.preventDefault()
  const delta = (event.key === 'ArrowRight' ? 1 : -1) * (event.shiftKey ? 32 : 8)
  emit('layout', { widths: { ...props.widths, [key]: Math.min(MAX_WIDTH, Math.max(MIN_WIDTH, widthOf(key) + delta)) } })
}
</script>

<template>
  <div
    class="tt"
    role="grid"
    aria-multiselectable="true"
    :aria-label="t('table.label')"
    :aria-rowcount="taskCount + 1"
    :aria-colcount="columns.length + (phone ? 0 : 1)"
    :aria-describedby="hintId"
    :aria-busy="loading || undefined"
    :class="{ 'is-phone': phone }"
    :style="{ '--tt-lead': `${leadWidth}px`, '--tt-width': `${totalWidth}px` }"
    data-testid="task-table"
  >
    <p :id="hintId" class="sr">{{ t('table.keyboardHint') }}</p>
    <div ref="scroller" class="tt__scroll" @scroll="onScroll" @keydown="onKey">
      <div class="tt__head" role="row" aria-rowindex="1">
        <div v-if="!phone" class="th th--lead" role="columnheader" aria-colindex="1">
          <button
            v-if="canEdit && shownIds.length > 0"
            type="button"
            class="tt__box"
            role="checkbox"
            :aria-checked="allSelected"
            :aria-label="t('table.select.all')"
            data-testid="select-all"
            @click="toggleAll"
          ><VtIcon v-if="allSelected" name="check" :size="12" /></button>
        </div>
        <div
          v-for="(key, i) in columns"
          :key="key"
          class="th"
          :class="{ 'is-title': key === 'title' }"
          role="columnheader"
          :aria-colindex="i + (phone ? 1 : 2)"
          :aria-sort="ariaSort(key)"
          :style="{ width: `${widthOf(key)}px` }"
        >
          <button
            type="button"
            class="th__button"
            :data-header="key"
            aria-haspopup="menu"
            :aria-label="t('table.header.menu', { column: columnName(key) })"
            :data-testid="`col-${key}`"
            @click="openHeaderMenu($event, key)"
            @keydown="onHeaderKey($event, key)"
          >
            <span class="th__name">{{ columnName(key) }}</span>
            <VtIcon v-if="isField(key)" name="hash" :size="12" class="th__icon" />
            <template v-if="levelOf(key)">
              <VtIcon name="chevron-down" :size="12" class="th__dir" :class="{ 'is-asc': levelOf(key)!.dir === 'asc' }" />
              <span class="th__level" :title="t('table.header.sortLevel', { level: levelOf(key)!.index })">{{ levelOf(key)!.index }}</span>
            </template>
          </button>
          <span
            class="th__resize"
            role="separator"
            aria-orientation="vertical"
            tabindex="0"
            :aria-label="t('table.header.resize', { column: columnName(key) })"
            :aria-valuenow="widthOf(key)"
            :aria-valuemin="MIN_WIDTH"
            :aria-valuemax="MAX_WIDTH"
            :data-testid="`resize-${key}`"
            @pointerdown="onResizeStart($event, key)"
            @pointermove="onResizeMove"
            @pointerup="onResizeEnd"
            @pointercancel="onResizeEnd"
            @keydown="onResizeKey($event, key)"
          />
        </div>
        <div class="th th--add">
          <button type="button" class="th__add" :aria-label="t('table.header.addColumn')" :title="t('table.header.addColumn')" data-testid="add-column" @click="emit('picker')"><VtIcon name="plus" :size="14" /></button>
        </div>
      </div>

      <div v-if="loading" class="tt__skeleton" role="status" :aria-label="t('table.loading')" data-testid="table-loading">
        <div v-for="n in 6" :key="n" class="tsk">
          <VtSkeleton shape="rect" width="16px" height="16px" />
          <VtSkeleton shape="rect" :width="`${110 + (n % 3) * 30}px`" height="12px" />
        </div>
      </div>

      <div v-else-if="taskCount === 0" class="tt__empty" data-testid="table-empty">
        <VtEmptyState :icon="filtered ? 'filter' : 'list'" :title="filtered ? t('table.empty.filteredTitle') : t('table.empty.noneTitle')" :text="filtered ? t('table.empty.filteredText') : t('table.empty.noneText')">
          <VtButton v-if="filtered" variant="secondary" size="sm" icon="x" data-testid="table-clear-filters" @click="emit('clearFilters')">{{ t('table.empty.clear') }}</VtButton>
        </VtEmptyState>
      </div>

      <div v-else class="tt__body" :style="{ height: `${total}px` }">
        <template v-for="{ row, index, top } in visible" :key="row.kind === 'task' ? row.task.id : `${row.kind}-${row.group.key}`">
          <div v-if="row.kind === 'group'" class="tg" role="row" :style="{ transform: `translateY(${top}px)` }">
            <span class="tg__cell" role="gridcell" :aria-colspan="columns.length + (phone ? 0 : 1)">
              <button type="button" class="tg__toggle" :aria-expanded="!collapsed.includes(row.group.key)" @click="emit('toggleGroup', row.group.key)">
                <VtIcon :name="collapsed.includes(row.group.key) ? 'chevron-right' : 'chevron-down'" :size="12" />
                <span class="tg__name">{{ groupLabel(row.group) }}</span>
              </button>
              <span class="tg__count">{{ row.group.tasks.length }}</span>
            </span>
          </div>

          <div
            v-else-if="row.kind === 'task'"
            class="tr"
            role="row"
            :data-task-id="row.task.id"
            :aria-rowindex="(rowIndexOf.get(row.task.id) ?? 0) + 2"
            :aria-selected="selected.includes(row.task.id)"
            :class="{ 'is-selected': selected.includes(row.task.id), 'is-context': menu?.isContext(row.task.id), 'is-fresh': fresh === row.task.id, 'is-done': row.task.completed }"
            :style="{ transform: `translateY(${top}px)` }"
            :data-index="index"
            @click="onRowClick($event, row.task)"
            @contextmenu="rowMenu(row.task).onContextmenu($event)"
            @pointerdown="press(row.task).onPointerdown($event)"
            @pointermove="press(row.task).onPointermove($event)"
            @pointerup="press(row.task).onPointerup()"
            @pointercancel="press(row.task).onPointercancel()"
            @click.capture="press(row.task).onClickCapture($event)"
          >
            <div v-if="!phone" class="td td--lead" role="gridcell" data-col="0" aria-colindex="1" :tabindex="isStop(row.task.id, 0) ? 0 : -1">
              <button
                type="button"
                class="tt__box"
                role="checkbox"
                tabindex="-1"
                :aria-checked="selected.includes(row.task.id)"
                :aria-label="t('table.select.row', { title: row.task.title })"
                :data-testid="`select-${row.task.id}`"
                @click.stop="emit('select', row.task.id, 'toggle')"
              ><VtIcon v-if="selected.includes(row.task.id)" name="check" :size="12" /></button>
            </div>
            <div
              v-for="(key, i) in columns"
              :key="key"
              class="td"
              :class="{ 'is-title': key === 'title' }"
              role="gridcell"
              :data-col="i + 1"
              :data-column="key"
              :aria-colindex="i + (phone ? 1 : 2)"
              :aria-readonly="!writable(key) || undefined"
              :tabindex="isStop(row.task.id, i + 1) ? 0 : -1"
              :style="{ width: `${widthOf(key)}px` }"
              @focus="active = { id: row.task.id, col: i + 1 }"
            >
              <TableCell
                :task="row.task"
                :column="key"
                :field="fieldOf(key)"
                :value="isField(key) ? extras?.values[row.task.id]?.[fieldIdOf(key)] : undefined"
                :task-labels="extras?.labels[row.task.id] ?? []"
                :labels="labels"
                :members="members"
                :sections="sections"
                :can-edit="canEdit"
                :extras-editable="extras?.editable === true"
                :editing="editing?.id === row.task.id && editing.col === i + 1"
                :today="today"
                :locale="locale"
                :week-start="weekStart"
                :time-zone="timeZone"
                :me="me"
                :href="hrefOf?.(row.task.id)"
                :column-name="columnName(key)"
                @edit="(value: unknown) => emit('edit', row.task.id, key, value)"
                @complete="emit('edit', row.task.id, 'completed', !row.task.completed)"
                @done="(how) => onDone(row.task, i + 1, how)"
                @title-click="(event) => onTitleClick(event, row.task)"
                @decide="emit('open', row.task.id)"
              />
            </div>
          </div>

          <div v-else class="ta" role="row" :style="{ transform: `translateY(${top}px)` }">
            <span class="ta__cell" role="gridcell" :aria-colspan="columns.length + (phone ? 0 : 1)">
              <VtIcon name="plus" :size="12" />
              <input
                v-if="adding === row.group.key"
                v-model="newTitle"
                class="ta__input"
                maxlength="500"
                :placeholder="t('project.addTaskPlaceholder')"
                :aria-label="t('project.addTaskIn', { section: groupLabel(row.group) })"
                @keydown.enter.prevent="commitAdd(row.group.key, true)"
                @keydown.esc.prevent="adding = null"
                @blur="commitAdd(row.group.key, false)"
              />
              <button v-else type="button" class="ta__button" @click="startAdd(row.group.key)">{{ t('project.addTask') }}</button>
            </span>
          </div>
        </template>
      </div>
    </div>
    <p v-if="phone" class="tt__phone">{{ t('table.phoneHint') }}</p>
  </div>
</template>

<style scoped>
.tt {
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.tt__scroll {
  position: relative;
  height: max(calc(var(--vt-space-14) * 6), calc(100vh - var(--vt-space-14) * 5));
  overflow: auto;
  overscroll-behavior: contain;
}
.tt__head,
.tr {
  display: flex;
  width: var(--tt-width);
  min-width: 100%;
}
.tt__head {
  position: sticky;
  z-index: 3;
  top: 0;
  border-bottom: 1px solid var(--vt-border-subtle);
  background: var(--vt-surface-2);
}
.th,
.td {
  display: flex;
  flex: none;
  align-items: center;
  box-sizing: border-box;
  padding: 0 calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  overflow: hidden;
}
.th {
  position: relative;
  min-height: calc(var(--vt-space-8) + var(--vt-space-1));
  background: var(--vt-surface-2);
}
.th--lead,
.td--lead {
  position: sticky;
  z-index: 2;
  left: 0;
  width: var(--tt-lead);
}
.th.is-title,
.td.is-title {
  position: sticky;
  z-index: 2;
  left: var(--tt-lead);
  /* Dev note 4: the pinned edge gets a right border. */
  border-right: 1px solid var(--vt-border);
}
.th--add {
  width: var(--vt-space-10);
}
.th__button,
.th__add {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  min-width: 0;
  max-width: 100%;
  padding: var(--vt-space-1) 0;
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.th__name {
  /* Dev note 5: DE / RU headers wrap to two lines, never truncate. */
  overflow-wrap: anywhere;
  white-space: normal;
}
.th__icon {
  flex: none;
}
.th__dir {
  flex: none;
  color: var(--vt-accent);
}
.th__dir.is-asc {
  transform: rotate(180deg);
}
.th__level {
  color: var(--vt-accent);
}
.th__resize {
  position: absolute;
  top: 0;
  right: 0;
  bottom: 0;
  width: var(--vt-space-2);
  cursor: col-resize;
  touch-action: none;
}
.th__resize:hover,
.th__resize:focus-visible {
  background: var(--vt-accent-line);
  outline: none;
}
.th__button:focus-visible,
.th__add:focus-visible,
.tt__box:focus-visible,
.tg__toggle:focus-visible,
.ta__button:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.tt__body {
  position: relative;
  width: var(--tt-width);
  min-width: 100%;
}
.tr,
.tg,
.ta {
  position: absolute;
  inset: 0 auto auto 0;
  box-sizing: border-box;
  border-bottom: 1px solid var(--vt-border-subtle);
  will-change: transform;
}
.tr {
  height: var(--vt-space-10);
  background: var(--vt-surface-1);
}
.td {
  height: 100%;
  background: inherit;
}
.td:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: -2px;
}
.td--lead,
.td.is-title {
  background: var(--vt-surface-1);
}
.tr:hover,
.tr:hover .td--lead,
.tr:hover .td.is-title {
  background: var(--vt-surface-2);
}
.tr.is-selected,
.tr.is-context {
  background: var(--vt-accent-soft);
}
/* The pinned cells stay opaque over the scrolled ones: the soft accent over the surface. */
.tr.is-selected .td--lead,
.tr.is-selected .td.is-title,
.tr.is-context .td--lead,
.tr.is-context .td.is-title {
  background: linear-gradient(var(--vt-accent-soft), var(--vt-accent-soft)), var(--vt-surface-1);
}
.tr.is-fresh {
  outline: 2px solid var(--vt-accent-line);
  outline-offset: -2px;
}
.tg,
.ta {
  width: var(--tt-width);
  min-width: 100%;
}
.tg {
  height: calc(var(--vt-space-8) + var(--vt-space-1));
  background: var(--vt-surface-1);
}
.tg__cell,
.ta__cell {
  position: sticky;
  left: 0;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  height: 100%;
  padding: 0 var(--vt-space-3);
}
.tg__toggle {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.tg__toggle[aria-expanded='false'] {
  color: var(--vt-text-secondary);
}
.tg__count {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ta {
  height: var(--vt-space-8);
  color: var(--vt-text-secondary);
}
.ta__cell {
  padding-inline-start: calc(var(--tt-lead) + var(--vt-space-3));
}
.ta__button {
  all: unset;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.ta__input {
  min-width: calc(var(--vt-space-10) * 6);
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-accent-line);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.tt__box {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
  color: var(--vt-text-on-accent);
  cursor: pointer;
}
.tt__box[aria-checked='true'] {
  border-color: var(--vt-accent);
  background: var(--vt-accent);
}
.tt__skeleton {
  display: flex;
  flex-direction: column;
}
.tsk {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  height: var(--vt-space-10);
  padding: 0 var(--vt-space-3);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.tt__empty {
  position: sticky;
  left: 0;
  max-width: 100vw;
  padding: var(--vt-space-4);
}
.tt__phone {
  margin: 0;
  padding: var(--vt-space-2) var(--vt-space-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
@media (prefers-reduced-motion: reduce) {
  .th__dir {
    transition: none;
  }
}
</style>
