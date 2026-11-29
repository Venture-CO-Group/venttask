<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { useContextMenu } from '@/composables/useContextMenu'
import { isTyping } from '@/composables/useHotkeys'
import { sectionMenuItems } from './taskMenu'
import { useI18n } from '@/i18n'
import { useMediaQuery } from '@/composables/useMediaQuery'
import AssigneeCell from './cells/AssigneeCell.vue'
import DueCell from './cells/DueCell.vue'
import ApprovalBadge from '@/tasklevel/ApprovalBadge.vue'
import PriorityCell from './cells/PriorityCell.vue'
import type { TaskGroup } from './view'
import type { BoardTask, Member, Priority } from './types'
import type { TaskMenuBinding } from './useTaskMenu'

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
  /** Just created with “New task” (B5): an accent outline for 1.2 s. */
  fresh?: string | null
  /** M6.2: the signed-in account (an approval waiting for me says so). */
  me?: string
  /** M6.2 T7: covers on cards (view preference `card.cover`; M6.3's card-appearance panel owns the switch). */
  showCovers?: boolean
  /** M6.2: the page's task menu (right-click, ···, long press without a drag). */
  menu?: TaskMenuBinding<BoardTask>
  /** M6.2 U3: a task's real link — ⌘/Ctrl- and middle-click open it in a new tab. */
  hrefOf?: (id: string) => string
  /** M6.2 U1: selected cards (Shift-click range, ⌘/Ctrl-click toggle). */
  selected?: string[]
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
  select: [id: string, mode: 'toggle' | 'range' | 'only']
}>()
const { t } = useI18n()
const noMenu = { onContextmenu: () => undefined, onKeydown: () => undefined }
const cardMenu = (task: BoardTask) => props.menu?.handlers(task) ?? noMenu
/** U3: a plain click on the title is the board's (it opens the panel on pointer-up); a modified one the browser's. */
function onLinkClick(event: MouseEvent) {
  if (!(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) && event.button === 0) event.preventDefault()
}
const hintId = `board-hint-${Math.random().toString(36).slice(2)}`

// Phones (Figma 122:11659): one column fills the screen; dots say which one of how many.
const isPhone = useMediaQuery('(max-width: 767.98px)')
const coarse = useMediaQuery('(pointer: coarse)')
const current = ref(0)
function onBoardScroll(event: Event) {
  const el = event.target as HTMLElement
  emit('scrollX', el.scrollLeft)
  const first = el.querySelector<HTMLElement>('[data-column-id]')
  const step = first ? first.offsetWidth + parseFloat(getComputedStyle(el).columnGap || '0') : 0
  current.value = step > 0 ? Math.min(props.columns.length - 1, Math.round(el.scrollLeft / step)) : 0
}
const currentName = computed(() => {
  const column = props.columns[current.value]
  return column ? (column.section?.name ?? t('project.noSection')) : ''
})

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

// Touch (Figma 122:11659): a long press lifts the card — a swipe before it stays the browser's
// scroll; a tap opens the task. A lifted card held at the edge of the screen scrolls the columns.
const LONG_PRESS_MS = 400
const SLOP_PX = 8
const EDGE_PX = 40
let pressTimer: ReturnType<typeof setTimeout> | undefined
let edgeTimer: ReturnType<typeof setInterval> | undefined
let touching = false

let menuTimer: ReturnType<typeof setTimeout> | undefined
let menuShown = false
function onPointerDown(event: PointerEvent, task: BoardTask) {
  if (event.button !== 0 || (event.target as HTMLElement).closest('button, input, [role="dialog"]')) return
  // U3 / U1: ⌘/Ctrl on the title is a new tab (the link); elsewhere ⌘/Ctrl toggles, Shift selects a range.
  if (event.metaKey || event.ctrlKey || event.shiftKey) {
    if ((event.metaKey || event.ctrlKey) && (event.target as HTMLElement).closest('a[href]')) return
    event.preventDefault()
    emit('select', task.id, event.shiftKey ? 'range' : 'toggle')
    return
  }
  touching = event.pointerType === 'touch' || event.pointerType === 'pen'
  menuShown = false
  // Phone (dev note 1): a long press that does not start a drag opens the menu — for one who may not
  // move cards at once; for an editor, when the lifted card is let go where it was picked up.
  if (touching && !props.canEdit && props.menu) {
    const card = event.currentTarget as HTMLElement
    const at = { x: event.clientX, y: event.clientY }
    menuTimer = setTimeout(() => {
      menuShown = true
      props.menu?.openFrom(task, card, at)
    }, LONG_PRESS_MS)
  }
  if (!props.canEdit && !touching) {
    emit('open', task.id)
    return
  }
  const card = event.currentTarget as HTMLElement
  drag.value = { id: task.id, title: task.title, startX: event.clientX, startY: event.clientY, x: event.clientX, y: event.clientY, width: card.offsetWidth, active: false, column: null, index: 0 }
  window.addEventListener('pointermove', onPointerMove)
  window.addEventListener('pointerup', onPointerUp, { once: true })
  window.addEventListener('pointercancel', finish, { once: true })
  window.addEventListener('keydown', onDragKey)
  if (touching && props.canEdit) {
    pressTimer = setTimeout(() => {
      const d = drag.value
      if (!d) return
      lift(d)
      navigator.vibrate?.(10)
    }, LONG_PRESS_MS)
  }
}

/** The card leaves its place: from now on the page does not scroll under the finger. */
function lift(d: Drag) {
  d.active = true
  locate(d)
  if (touching) {
    window.addEventListener('touchmove', holdScroll, { passive: false })
    lastPage = 0
    edgeTimer = setInterval(() => {
      edgeScroll()
      if (drag.value?.active) locate(drag.value)
    }, 16)
  }
}
function holdScroll(event: TouchEvent) {
  event.preventDefault()
}
// Held at the edge, the board turns one column at a time (a pause between turns to aim).
const PAGE_MS = 700
let lastPage = 0
function edgeScroll() {
  const d = drag.value
  const el = board.value
  if (!d?.active || !el) return
  const r = el.getBoundingClientRect()
  if (r.width === 0) return
  const step = d.x > r.right - EDGE_PX ? 1 : d.x < r.left + EDGE_PX ? -1 : 0
  if (step === 0 || Date.now() - lastPage < PAGE_MS) return
  const columns = el.querySelectorAll<HTMLElement>('[data-column-id]')
  const first = columns[0]
  const last = columns[columns.length - 1]
  // No turning past the first or the last column.
  if (step > 0 && last && last.getBoundingClientRect().left <= r.left + 1) return
  if (step < 0 && first && first.getBoundingClientRect().left >= r.left - 1) return
  lastPage = Date.now()
  const width = first ? first.offsetWidth + parseFloat(getComputedStyle(el).columnGap || '0') : r.width
  el.scrollBy({ left: step * (width || r.width), behavior: 'smooth' })
}

function onPointerMove(event: PointerEvent) {
  const d = drag.value
  if (!d) return
  d.x = event.clientX
  d.y = event.clientY
  if (!d.active) {
    const moved = Math.hypot(d.x - d.startX, d.y - d.startY)
    if (touching) {
      // Moved before the press was long: a scroll, which the browser owns. Nothing to drag or open.
      if (moved > SLOP_PX) finish()
      return
    }
    clearTimeout(menuTimer)
    if (moved < 4 || !props.canEdit) return
    lift(d)
    return
  }
  locate(d)
}

/** The column the card is over, and the slot among its cards (by their vertical middles). */
function locate(d: Drag) {
  const columns = Array.from(board.value?.querySelectorAll<HTMLElement>('[data-column-id]') ?? [])
  // The column under the pointer; a finger at the screen's edge (past the board) means the nearest
  // column still on the board.
  const area = board.value?.getBoundingClientRect()
  const x = area && area.width > 0 ? Math.min(Math.max(d.x, area.left + 1), area.right - 1) : d.x
  const distance = (el: HTMLElement) => {
    const r = el.getBoundingClientRect()
    return x < r.left ? r.left - x : x > r.right ? x - r.right : 0
  }
  const nearest = columns.reduce<HTMLElement | undefined>((best, el) => (best === undefined || distance(el) < distance(best) ? el : best), undefined)
  const column = nearest && distance(nearest) <= EDGE_PX * 2 ? nearest : undefined
  d.column = column?.dataset.columnId ?? null
  const cards = Array.from(column?.querySelectorAll<HTMLElement>('[data-card-id]') ?? []).filter((el) => el.dataset.cardId !== d.id)
  d.index = cards.filter((el) => {
    const r = el.getBoundingClientRect()
    return r.top + r.height / 2 < d.y
  }).length
}

function finish() {
  clearTimeout(pressTimer)
  clearTimeout(menuTimer)
  clearInterval(edgeTimer)
  window.removeEventListener('pointermove', onPointerMove)
  window.removeEventListener('pointerup', onPointerUp)
  window.removeEventListener('pointercancel', finish)
  window.removeEventListener('keydown', onDragKey)
  window.removeEventListener('touchmove', holdScroll)
  drag.value = null
}

function onPointerUp() {
  const d = drag.value
  // A long press let go where it was lifted started no drag: the menu, not a move (dev note 1).
  if (d?.active && touching && props.menu && Math.hypot(d.x - d.startX, d.y - d.startY) <= SLOP_PX) {
    const task = props.columns.flatMap((c) => c.tasks).find((x) => x.id === d.id)
    const card = board.value?.querySelector<HTMLElement>(`[data-card-id="${d.id}"]`)
    finish()
    if (task && card) props.menu.openFrom(task, card, { x: d.x, y: d.y })
    return
  }
  // A press without a drag is a click: it opens the task (not when it opened the menu).
  if (d && !d.active && !menuShown) emit('open', d.id)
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
// Dev note 4: the column's ··· and a right-click on its header open the same ContextMenu.
const contextMenu = useContextMenu()
function columnMenuItems(column: TaskGroup) {
  return sectionMenuItems(column.section!, props.columns.filter((c) => c.section).map((c) => c.key), column.tasks.filter((x) => !x.completed).length, t as never)
}
function openColumnMenu(column: TaskGroup, anchor: HTMLElement, at?: { x: number; y: number }) {
  const box = anchor.getBoundingClientRect()
  contextMenu.openAt(at?.x ?? box.right, at?.y ?? box.bottom, columnMenuItems(column), (item) => emit('column', item.key, column.section!.id), anchor, { align: at ? 'start' : 'end', label: t('project.columnMenu.label', { section: column.section!.name }) })
}
function onColumnContext(event: MouseEvent, column: TaskGroup) {
  if (!props.canManage || !column.section || isTyping(event.target)) return
  event.preventDefault()
  openColumnMenu(column, event.currentTarget as HTMLElement, { x: event.clientX, y: event.clientY })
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
  <p v-if="isPhone && columns.length > 1" class="where" aria-live="polite">
    <span class="where__dots" aria-hidden="true"><span v-for="(column, i) in columns" :key="column.key" class="where__dot" :class="{ 'is-on': i === current }" /></span>
    {{ t('project.board.position', { name: currentName, n: current + 1, total: columns.length }) }}
  </p>
  <div ref="board" class="board" :class="{ 'is-phone': isPhone, 'is-dragging': drag?.active }" role="region" :aria-label="t('project.views.board')" @scroll.passive="onBoardScroll">
    <section
      v-for="column in columns"
      :key="column.key"
      class="column"
      :class="{ 'is-target': drag?.active && drag.column === column.key }"
      :data-column-id="column.key"
      :aria-label="column.section?.name ?? t('project.noSection')"
    >
      <header class="column__head" @contextmenu="onColumnContext($event, column)">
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
        <button v-if="canManage && column.section" type="button" class="icon" aria-haspopup="menu" :aria-label="t('project.columnMenu.label', { section: column.section.name })" data-testid="section-more" @click="openColumnMenu(column, $event.currentTarget as HTMLElement)"><VtIcon name="more" :size="14" /></button>
      </header>

      <ol class="column__cards">
        <template v-for="item in itemsOf(column)" :key="item.kind === 'gap' ? 'gap' : item.task.id">
          <li v-if="item.kind === 'gap'" class="gap" aria-hidden="true" />
          <li
            v-else
            class="card"
            tabindex="0"
            :data-card-id="item.task.id"
            :class="{ 'is-lifted': drag?.active && drag.id === item.task.id, 'is-done': item.task.completed, 'is-fresh': fresh === item.task.id, 'is-selected': selected?.includes(item.task.id), 'is-context': menu?.isContext(item.task.id) }"
            :aria-selected="selected && selected.length > 0 ? selected.includes(item.task.id) : undefined"
            aria-keyshortcuts="Meta+ArrowUp Meta+ArrowDown Meta+ArrowLeft Meta+ArrowRight Control+ArrowUp Control+ArrowDown Control+ArrowLeft Control+ArrowRight"
            :aria-describedby="hintId"
            @pointerdown="onPointerDown($event, item.task)"
            @contextmenu="drag?.active ? $event.preventDefault() : cardMenu(item.task).onContextmenu($event)"
            @keydown="cardMenu(item.task).onKeydown($event); onCardKey($event, item.task)"
            @keydown.enter.self="emit('open', item.task.id)"
          >
            <div v-if="showCovers && item.task.cover" class="card__cover">
              <img :src="item.task.cover.url" :alt="item.task.cover.name" loading="lazy" draggable="false" />
              <span class="card__covername"><VtIcon name="image" :size="12" />{{ item.task.cover.name }}</span>
            </div>
            <p class="card__title">
              <span v-if="item.task.type === 'milestone'" class="card__kind card__kind--milestone" :class="{ 'is-done': item.task.completed }" :title="t('tasklevel.type.milestone')"><span class="sr">{{ t('tasklevel.type.milestone') }}</span></span>
              <span v-else-if="item.task.type === 'approval'" class="card__kind card__kind--approval" :title="t('tasklevel.type.approval')"><VtIcon name="user-check" :size="12" /><span class="sr">{{ t('tasklevel.type.approval') }}</span></span>
              <a class="card__link" :href="hrefOf ? hrefOf(item.task.id) : undefined" draggable="false" tabindex="-1" data-testid="task-link" @click="onLinkClick">{{ item.task.title }}</a>
            </p>
            <ApprovalBadge v-if="item.task.type === 'approval' && me" :task="item.task" :me="me" class="card__badge" />
            <p v-if="(chips?.[item.task.id] ?? []).length > 0" class="card__chips">
              <span v-for="chip in chips?.[item.task.id] ?? []" :key="chip.text" class="card__chip" :class="{ 'is-plain': !chip.color }" :style="chip.color ? { '--chip': chip.color } : undefined">{{ chip.text }}</span>
            </p>
            <div class="card__meta">
              <span v-if="item.task.blocked" class="card__sub card__sub--blocked" :title="t('project.waiting.blocked')"><VtIcon name="clock" :size="12" /><span class="sr">{{ t('project.waiting.blocked') }}</span></span>
              <span v-if="item.task.recurrence" class="card__sub" :title="t('project.repeat.repeats')"><VtIcon name="repeat" :size="12" /><span class="sr">{{ t('project.repeat.repeats') }}</span></span>
              <DueCell compact :task="item.task" :today="today" :locale="locale" :week-start="weekStart" :time-zone="timeZone" :disabled="!canEdit" @change="(iso) => emit('update', item.task.id, { due_on: iso })" />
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
              <button v-if="menu" type="button" class="icon card__more" :aria-label="t('taskMenu.label', { title: item.task.title })" data-testid="task-more" @click.stop="menu.openFrom(item.task, $event.currentTarget as HTMLElement)"><VtIcon name="more" :size="14" /></button>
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
  <p v-if="coarse && canEdit" class="touch-hint">{{ t('project.board.touchHint') }}</p>
</template>

<style scoped>
.where {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0 0 var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.where__dots {
  display: inline-flex;
  gap: var(--vt-space-1);
}
.where__dot {
  width: var(--vt-space-1);
  height: var(--vt-space-1);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  transition: transform var(--vt-motion-fast-duration) var(--vt-motion-fast-easing);
}
.where__dot.is-on {
  background: var(--vt-app-task);
  transform: scaleX(3);
  margin-inline: var(--vt-space-1);
}
@media (prefers-reduced-motion: reduce) {
  .where__dot {
    transition: none;
  }
}
.touch-hint {
  margin: var(--vt-space-2) 0 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-align: center;
}
.board.is-phone {
  scroll-snap-type: x mandatory;
}
.board.is-dragging {
  /* Snapping would pull each small edge-scroll step back to the same column. */
  scroll-snap-type: none;
}
.board.is-phone .column {
  width: calc(100vw - var(--vt-space-14));
}
.card {
  -webkit-touch-callout: none;
  -webkit-user-select: none;
  user-select: none;
}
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
  /* H43: app/* hues are for AppIcon / GlowLine only — text takes a text token (AA in both themes); the hue tints the chip. */
  background: color-mix(in srgb, var(--chip) 22%, transparent);
  color: var(--vt-text-primary);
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
  color: var(--vt-text-secondary);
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
.card.is-fresh {
  outline: 2px solid var(--vt-accent-line);
  outline-offset: -2px;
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
/* M6.2: selected (U1) and the card whose menu is open (dev note 2) share the selected look. */
.card.is-selected,
.card.is-context {
  border-color: var(--vt-accent);
  background: var(--vt-accent-soft);
}
.card__link {
  color: inherit;
  text-decoration: none;
  -webkit-user-drag: none;
}
.card__more {
  opacity: 0;
}
.card:hover .card__more,
.card:focus-within .card__more,
.card.is-context .card__more {
  opacity: 1;
}
@media (pointer: coarse) {
  .card__more {
    opacity: 1;
  }
}
.card.is-done .card__title {
  color: var(--vt-text-secondary);
  text-decoration: line-through;
}
.card__cover {
  position: relative;
  height: calc(var(--vt-space-10) * 3);
  margin: calc(var(--vt-space-3) * -1) calc(var(--vt-space-3) * -1) 0;
  overflow: hidden;
  border-radius: var(--vt-radius-md) var(--vt-radius-md) 0 0;
}
.card__cover img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
  pointer-events: none;
}
.card__covername {
  position: absolute;
  bottom: var(--vt-space-2);
  left: var(--vt-space-2);
  display: inline-flex;
  max-width: calc(100% - var(--vt-space-4));
  align-items: center;
  gap: var(--vt-space-1);
  padding: var(--vt-space-1) var(--vt-space-2);
  overflow: hidden;
  border-radius: var(--vt-radius-sm);
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
@media (max-width: 640px) {
  .card__cover {
    height: calc(var(--vt-space-12) * 2);
  }
}
.card__kind {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-3);
  height: var(--vt-space-3);
  margin-right: var(--vt-space-1);
  vertical-align: -1px;
}
.card__kind--milestone {
  box-sizing: border-box;
  width: calc(var(--vt-space-3) - var(--vt-space-1) / 2);
  height: calc(var(--vt-space-3) - var(--vt-space-1) / 2);
  border: 1.5px solid var(--vt-status-warning);
  border-radius: calc(var(--vt-radius-sm) / 4);
  transform: rotate(45deg);
}
.card__kind--milestone.is-done {
  background: var(--vt-status-warning);
}
.card__kind--approval {
  color: var(--vt-status-info);
}
.card__badge {
  align-self: flex-start;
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
  color: var(--vt-text-secondary);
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
  color: var(--vt-text-secondary);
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
/* M6.1 (U4): compact density — tighter cards, 8 px gaps. */
:root[data-density='compact'] .card {
  gap: var(--vt-space-1);
  padding: var(--vt-space-2);
}
</style>
