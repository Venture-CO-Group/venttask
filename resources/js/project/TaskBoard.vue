<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { VtIcon, VtMenu, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import AssigneeCell from './cells/AssigneeCell.vue'
import DueCell from './cells/DueCell.vue'
import PriorityCell from './cells/PriorityCell.vue'
import type { TaskGroup } from './view'
import type { BoardTask, Member, Priority } from './types'

/**
 * Board view (Figma 113:2662, 113:3350, UI/UX 5.4): a column per section. Dragging lifts the card
 * (1.02, −3°, popover elevation), dims its place to 35%, outlines the target column and opens a
 * dashed gap where it will land. ⌘↑/↓ and ⌘←/→ move a focused card without a mouse. A column over
 * its WIP limit shows an amber badge; nothing is blocked.
 */
const props = defineProps<{
  columns: TaskGroup[]
  members: Member[]
  canEdit: boolean
  canManage: boolean
  today: string
  locale: string
  weekStart: number
  overLimit: (sectionId: string) => boolean
  timeZone?: string
  /** Labels and "show on cards" field values per task (M3.4). */
  chips?: Record<string, { text: string; color: string | null }[]>
}>()
const emit = defineEmits<{
  drop: [id: string, sectionId: string, at: { afterId?: string | null; beforeId?: string | null }]
  update: [id: string, changes: Record<string, unknown>]
  create: [sectionId: string, title: string]
  moveKey: [id: string, direction: 'up' | 'down' | 'prev' | 'next']
  column: [action: string, sectionId: string]
  addSection: [name: string]
  scrollX: [left: number]
  open: [id: string]
}>()
const { t } = useI18n()
const hintId = `board-hint-${Math.random().toString(36).slice(2)}`

// ---- pointer drag ---------------------------------------------------------------------------
interface Drag {
  id: string
  title: string
  startX: number
  startY: number
  x: number
  y: number
  width: number
  active: boolean
  column: string | null
  index: number
}
const drag = ref<Drag | null>(null)
const board = ref<HTMLElement>()

function onPointerDown(event: PointerEvent, task: BoardTask) {
  if (event.button !== 0 || (event.target as HTMLElement).closest('button, input, [role="dialog"]')) return
  if (!props.canEdit) {
    emit('open', task.id)
    return
  }
  const card = event.currentTarget as HTMLElement
  drag.value = { id: task.id, title: task.title, startX: event.clientX, startY: event.clientY, x: event.clientX, y: event.clientY, width: card.offsetWidth, active: false, column: null, index: 0 }
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', onPointerUp, { once: true })
  window.addEventListener('keydown', onDragKey)
}

function onPointerMove(event: PointerEvent) {
  const d = drag.value
  if (!d) return
  d.x = event.clientX
  d.y = event.clientY
  if (!d.active && Math.hypot(d.x - d.startX, d.y - d.startY) < 4) return
  d.active = true
  // The column under the pointer, and the slot among its cards (by their vertical middles).
  const columns = Array.from(board.value?.querySelectorAll<HTMLElement>('[data-column-id]') ?? [])
  const column = columns.find((el) => {
    const r = el.getBoundingClientRect()
    return d.x >= r.left && d.x <= r.right
  })
  d.column = column?.dataset.columnId ?? null
  const cards = Array.from(column?.querySelectorAll<HTMLElement>('[data-card-id]') ?? []).filter((el) => el.dataset.cardId !== d.id)
  d.index = cards.filter((el) => {
    const r = el.getBoundingClientRect()
    return r.top + r.height / 2 < d.y
  }).length
}

function finish() {
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('keydown', onDragKey)
  drag.value = null
}

function onPointerUp() {
  const d = drag.value
  // A press without a drag is a click: it opens the task.
  if (d && !d.active) emit('open', d.id)
  if (d?.active && d.column) {
    const siblings = (props.columns.find((c) => c.key === d.column)?.tasks ?? []).filter((x) => x.id !== d.id)
    const after = siblings[d.index - 1]
    emit('drop', d.id, d.column, after ? { afterId: after.id } : { beforeId: siblings[0]?.id ?? null })
  }
  finish()
}

function onDragKey(event: KeyboardEvent) {
  if (event.key === 'Escape') finish()
}
onBeforeUnmount(finish)

const ghostStyle = computed(() => {
  const d = drag.value
  if (!d?.active) return undefined
  return { width: `${d.width}px`, transform: `translate(${d.x - d.width / 2}px, ${d.y - 24}px) scale(1.02) rotate(-3deg)` }
})

/** A column's cards, with the drop gap at the slot under the pointer (the dragged card stays dimmed). */
function itemsOf(column: TaskGroup): ({ kind: 'task'; task: BoardTask } | { kind: 'gap' })[] {
  const items: ({ kind: 'task'; task: BoardTask } | { kind: 'gap' })[] = []
  const d = drag.value
  let slot = 0
  for (const task of column.tasks) {
    if (d?.active && d.column === column.key && task.id !== d.id && slot === d.index) items.push({ kind: 'gap' })
    items.push({ kind: 'task', task })
    if (!d || task.id !== d.id) slot++
  }
  if (d?.active && d.column === column.key && d.index >= slot) items.push({ kind: 'gap' })
  return items
}

// ---- columns --------------------------------------------------------------------------------
function columnItems(column: TaskGroup): VtMenuItem[] {
  const section = column.section!
  return [
    { key: 'rename', label: t('project.columnMenu.rename') },
    { key: 'done', label: section.is_done_column ? t('project.columnMenu.unmarkDone') : t('project.columnMenu.markDone') },
    { key: 'wip', label: t('project.columnMenu.wip') },
    { key: 'left', label: t('project.columnMenu.moveLeft'), disabled: props.columns[0]?.key === column.key },
    { key: 'right', label: t('project.columnMenu.moveRight'), disabled: props.columns.at(-1)?.key === column.key },
    { key: 'completeAll', label: t('project.columnMenu.completeAll'), disabled: column.tasks.every((x) => x.completed) },
    { key: 'delete', label: t('project.columnMenu.delete'), danger: true },
  ]
}

const adding = ref<string | null>(null)
const newTitle = ref('')
function startAdd(sectionId: string) {
  adding.value = sectionId
  newTitle.value = ''
  void nextTick(() => board.value?.querySelector<HTMLInputElement>('.column__input')?.focus())
}
function commitAdd(sectionId: string, keepOpen: boolean) {
  const title = newTitle.value.trim()
  if (title !== '') emit('create', sectionId, title)
  newTitle.value = ''
  if (!keepOpen) adding.value = null
}

const addingSection = ref(false)
const sectionName = ref('')
function commitSection() {
  const name = sectionName.value.trim()
  if (name !== '') emit('addSection', name)
  sectionName.value = ''
  addingSection.value = false
}

function onCardKey(event: KeyboardEvent, task: BoardTask) {
  if (event.target !== event.currentTarget || !(event.metaKey || event.ctrlKey) || !props.canEdit) return
  const move = ({ ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'prev', ArrowRight: 'next' } as const)[event.key as 'ArrowUp']
  if (move) {
    event.preventDefault()
    emit('moveKey', task.id, move)
  }
}

async function focusTask(id: string) {
  await nextTick()
  board.value?.querySelector<HTMLElement>(`[data-card-id="${id}"]`)?.focus()
}
defineExpose({ focusTask, scroller: board })
</script>

<template>
  <p :id="hintId" class="sr">{{ t('project.keyboardHint') }}</p>
  <div ref="board" class="board" role="region" :aria-label="t('project.views.board')" @scroll.passive="emit('scrollX', ($event.target as HTMLElement).scrollLeft)">
    <section
      v-for="column in columns"
      :key="column.key"
      class="column"
      :class="{ 'is-target': drag?.active && drag.column === column.key }"
      :data-column-id="column.key"
      :aria-label="column.section?.name ?? t('project.noSection')"
    >
      <header class="column__head">
        <h3 class="column__name">{{ column.section?.name ?? t('project.noSection') }}</h3>
        <span
          class="count"
          :class="{ 'is-over': column.section && overLimit(column.section.id) }"
          :title="column.section?.wip_limit ? t('project.wip.badge', { limit: column.section.wip_limit, count: column.tasks.filter((x) => !x.completed).length }) : undefined"
        >{{ column.tasks.length }}<span v-if="column.section && overLimit(column.section.id)" class="sr">{{ t('project.wip.over', { limit: column.section.wip_limit ?? 0 }) }}</span></span>
        <VtIcon v-if="column.section?.is_done_column" class="column__done" name="check" :size="14" :title="t('project.doneHint')" />
        <span class="column__spacer" />
        <button v-if="canEdit && column.section" type="button" class="icon" :aria-label="t('project.addTaskIn', { section: column.section.name })" @click="startAdd(column.section.id)">
          <VtIcon name="plus" :size="14" />
        </button>
        <VtMenu v-if="canManage && column.section" :items="columnItems(column)" :label="t('project.columnMenu.label', { section: column.section.name })" align="end" @select="(item) => emit('column', item.key, column.section!.id)">
          <template #trigger="slot">
            <button type="button" class="icon" v-bind="slot" :aria-label="t('project.columnMenu.label', { section: column.section.name })"><VtIcon name="more" :size="14" /></button>
          </template>
        </VtMenu>
      </header>

      <ol class="column__cards">
        <template v-for="item in itemsOf(column)" :key="item.kind === 'gap' ? 'gap' : item.task.id">
          <li v-if="item.kind === 'gap'" class="gap" aria-hidden="true" />
          <li
            v-else
            class="card"
            tabindex="0"
            :data-card-id="item.task.id"
            :class="{ 'is-lifted': drag?.active && drag.id === item.task.id, 'is-done': item.task.completed }"
            aria-keyshortcuts="Meta+ArrowUp Meta+ArrowDown Meta+ArrowLeft Meta+ArrowRight Control+ArrowUp Control+ArrowDown Control+ArrowLeft Control+ArrowRight"
            :aria-describedby="hintId"
            @pointerdown="onPointerDown($event, item.task)"
            @keydown="onCardKey($event, item.task)"
            @keydown.enter.self="emit('open', item.task.id)"
          >
            <p class="card__title">{{ item.task.title }}</p>
            <p v-if="(chips?.[item.task.id] ?? []).length > 0" class="card__chips">
              <span v-for="chip in chips?.[item.task.id] ?? []" :key="chip.text" class="card__chip" :class="{ 'is-plain': !chip.color }" :style="chip.color ? { '--chip': chip.color } : undefined">{{ chip.text }}</span>
            </p>
            <div class="card__meta">
              <span v-if="item.task.blocked" class="card__sub card__sub--blocked" :title="t('project.waiting.blocked')"><VtIcon name="clock" :size="12" /><span class="sr">{{ t('project.waiting.blocked') }}</span></span>
              <span v-if="item.task.recurrence" class="card__sub" :title="t('project.repeat.repeats')"><VtIcon name="repeat" :size="12" /><span class="sr">{{ t('project.repeat.repeats') }}</span></span>
              <DueCell :task="item.task" :today="today" :locale="locale" :week-start="weekStart" :time-zone="timeZone" :disabled="!canEdit" @change="(iso) => emit('update', item.task.id, { due_on: iso })" />
              <span v-if="item.task.subtasks.total > 0" class="card__sub" :title="t('project.subtasks', { done: item.task.subtasks.done, total: item.task.subtasks.total })">
                <VtIcon name="branch" :size="12" /><span aria-hidden="true">{{ item.task.subtasks.done }}/{{ item.task.subtasks.total }}</span>
              </span>
              <span v-if="(item.task.files ?? 0) > 0" class="card__sub" :title="t('files.count', { count: item.task.files ?? 0 })">
                <VtIcon name="paperclip" :size="12" /><span aria-hidden="true">{{ item.task.files }}</span><span class="sr">{{ t('files.count', { count: item.task.files ?? 0 }) }}</span>
              </span>
              <span v-if="(item.task.comments ?? 0) > 0" class="card__sub" :title="t('project.commentCount', { count: item.task.comments ?? 0 })">
                <VtIcon name="message" :size="12" /><span aria-hidden="true">{{ item.task.comments }}</span><span class="sr">{{ t('project.commentCount', { count: item.task.comments ?? 0 }) }}</span>
              </span>
              <span class="column__spacer" />
              <PriorityCell :priority="item.task.priority" :task-title="item.task.title" :disabled="!canEdit" @change="(p: Priority) => emit('update', item.task.id, { priority: p })" />
              <AssigneeCell :assignee="item.task.assignee_sub" :members="members" :task-title="item.task.title" :disabled="!canEdit" @change="(sub) => emit('update', item.task.id, { assignee_sub: sub })" />
            </div>
          </li>
        </template>
      </ol>

      <div v-if="canEdit && column.section" class="column__add">
        <input
          v-if="adding === column.section.id"
          v-model="newTitle"
          class="column__input"
          maxlength="500"
          :placeholder="t('project.addTaskPlaceholder')"
          :aria-label="t('project.addTaskIn', { section: column.section.name })"
          @keydown.enter.prevent="commitAdd(column.section.id, true)"
          @keydown.esc.prevent="adding = null"
          @blur="commitAdd(column.section.id, false)"
         />
        <button v-else type="button" class="column__addbtn" @click="startAdd(column.section.id)">
          <VtIcon name="plus" :size="14" />{{ t('project.addTask') }}
        </button>
      </div>
    </section>

    <div v-if="canManage" class="column column--new">
      <input v-if="addingSection" v-model="sectionName" class="column__input" maxlength="120" :aria-label="t('project.addSection')" :placeholder="t('project.addSection')" @keydown.enter.prevent="commitSection" @keydown.esc.prevent="addingSection = false" @blur="commitSection" />
      <button v-else type="button" class="column__addbtn" @click="addingSection = true"><VtIcon name="plus" :size="14" />{{ t('project.addSection') }}</button>
    </div>

    <div v-if="drag?.active" class="ghost card" :style="ghostStyle" aria-hidden="true"><p class="card__title">{{ drag.title }}</p></div>
  </div>
</template>

<style scoped>
.card__sub--blocked {
  color: var(--vt-status-warning);
}
.card__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
  margin: 0;
}
.card__chip {
  max-width: 100%;
  padding: 0 var(--vt-space-2);
  overflow: hidden;
  border-radius: var(--vt-radius-full);
  background: color-mix(in srgb, var(--chip) 16%, transparent);
  color: var(--chip);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.card__chip.is-plain {
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
}
.board {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-3);
  padding-bottom: var(--vt-space-4);
  overflow-x: auto;
  scroll-snap-type: x proximity;
}
.column {
  display: flex;
  flex: none;
  flex-direction: column;
  gap: var(--vt-space-2);
  width: calc(var(--vt-space-14) * 4.75);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
  scroll-snap-align: start;
  transition: border-color var(--vt-motion-fast-duration) var(--vt-motion-fast-easing);
}
.column.is-target {
  border-color: var(--vt-accent-line);
}
.column--new {
  width: calc(var(--vt-space-14) * 3);
  border-style: dashed;
  background: transparent;
}
.column__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.column__name {
  margin: 0;
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.column__done {
  color: var(--vt-status-success);
}
.column__spacer {
  flex: 1;
}
.count {
  padding: calc(var(--vt-space-1) / 4) calc(var(--vt-space-2) - var(--vt-space-1) / 4);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.count.is-over {
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
}
.icon {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-tertiary);
  cursor: pointer;
}
.icon:hover {
  background: var(--vt-surface-hover);
}
.icon:focus-visible,
.card:focus-visible,
.column__addbtn:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.column__cards {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.card {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  cursor: grab;
  touch-action: none;
  transition: opacity var(--vt-motion-fast-duration) var(--vt-motion-fast-easing);
}
.card.is-lifted {
  opacity: 0.35;
}
.card.is-done .card__title {
  color: var(--vt-text-tertiary);
  text-decoration: line-through;
}
.card__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  overflow-wrap: anywhere;
}
.card__meta {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.card__sub {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
.gap {
  height: var(--vt-space-14);
  border: 1px dashed var(--vt-accent-line);
  border-radius: var(--vt-radius-md);
  background: var(--vt-accent-soft);
}
.ghost {
  position: fixed;
  z-index: var(--vt-z-overlay);
  top: 0;
  left: 0;
  box-shadow: var(--vt-elevation-popover);
  pointer-events: none;
}
.column__add {
  display: flex;
}
.column__addbtn {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-1);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.column__input {
  flex: 1;
  min-width: 0;
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-accent-line);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
