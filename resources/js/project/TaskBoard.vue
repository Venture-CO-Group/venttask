<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { VtAvatar, VtIcon } from '@venture-co-group/ui'
import { useContextMenu } from '@/composables/useContextMenu'
import { isTyping } from '@/composables/useHotkeys'
import { sectionMenuItems } from './taskMenu'
import { useI18n } from '@/i18n'
import { useMediaQuery } from '@/composables/useMediaQuery'
import BoardCard from './BoardCard.vue'
import { resolveCard, type ResolvedCard } from './lanes'
import type { TaskGroup } from './view'
import type { BoardTask, Member } from './types'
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
  /** M6.3 N2: what cards show (cover, assignee, dates, priority, subtasks, files; chips carry labels and fields). */
  card?: ResolvedCard
  /**
   * M6.3 N1 (Figma 140:20912): swimlanes — the columns once per lane, each lane with its header
   * (name, avatar for a person, "N open", amber at a WIP limit). Null: plain columns.
   */
  lanes?: BoardLane[] | null
  collapsedLanes?: string[]
  /** M6.2: the page's task menu (right-click, ···, long press without a drag). */
  menu?: TaskMenuBinding<BoardTask>
  /** M6.2 U3: a task's real link — ⌘/Ctrl- and middle-click open it in a new tab. */
  hrefOf?: (id: string) => string
  /** M6.2 U1: selected cards (Shift-click range, ⌘/Ctrl-click toggle). */
  selected?: string[]
}>()
const emit = defineEmits<{
  /** `lane`: the lane it was dropped in (swimlanes only). */
  drop: [id: string, sectionId: string, at: { afterId?: string | null; beforeId?: string | null }, lane?: string]
  toggleLane: [key: string]
  update: [id: string, changes: Record<string, unknown>]
  create: [sectionId: string, title: string]
  moveKey: [id: string, direction: 'up' | 'down' | 'prev' | 'next']
  column: [action: string, sectionId: string]
  addSection: [name: string]
  scrollX: [left: number]
  open: [id: string]
  select: [id: string, mode: 'toggle' | 'range' | 'only']
}>()
export interface BoardLane {
  key: string
  label: string
  /** A person's lane: their sub (avatar). */
  person?: boolean
  note: string
  warn: boolean
  columns: TaskGroup[]
}
const { t } = useI18n()
const shownCard = computed(() => props.card ?? resolveCard(null, null, []))
const noMenu = { onContextmenu: () => undefined, onKeydown: () => undefined }
const cardMenu = (task: BoardTask) => props.menu?.handlers(task) ?? noMenu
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
  /** Swimlanes: the lane of the cell under the pointer. */
  lane: string | null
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
  drag.value = { id: task.id, title: task.title, startX: event.clientX, startY: event.clientY, x: event.clientX, y: event.clientY, width: card.offsetWidth, active: false, column: null, lane: null, index: 0 }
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

/** The column (with swimlanes: the cell) the card is over, and the slot among its cards (by their vertical middles). */
function locate(d: Drag) {
  const columns = Array.from(board.value?.querySelectorAll<HTMLElement>('[data-column-id]') ?? [])
  // The column under the pointer; a finger at the screen's edge (past the board) means the nearest
  // column still on the board.
  const area = board.value?.getBoundingClientRect()
  const x = area && area.width > 0 ? Math.min(Math.max(d.x, area.left + 1), area.right - 1) : d.x
  const across = (el: HTMLElement) => {
    const r = el.getBoundingClientRect()
    return x < r.left ? r.left - x : x > r.right ? x - r.right : 0
  }
  // Lanes stack the same columns: the cell under the pointer is the nearest one up and down too.
  const down = (el: HTMLElement) => {
    if (!props.lanes) return 0
    const r = el.getBoundingClientRect()
    return d.y < r.top ? r.top - d.y : d.y > r.bottom ? d.y - r.bottom : 0
  }
  const distance = (el: HTMLElement) => Math.hypot(across(el), down(el))
  const nearest = columns.reduce<HTMLElement | undefined>((best, el) => (best === undefined || distance(el) < distance(best) ? el : best), undefined)
  const column = nearest && across(nearest) <= EDGE_PX * 2 ? nearest : undefined
  d.column = column?.dataset.columnId ?? null
  d.lane = column?.dataset.laneId ?? null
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
    const cells = props.lanes ? (props.lanes.find((l) => l.key === d.lane)?.columns ?? []) : props.columns
    const siblings = (cells.find((c) => c.key === d.column)?.tasks ?? []).filter((x) => x.id !== d.id)
    const after = siblings[d.index - 1]
    const at = after ? { afterId: after.id } : { beforeId: siblings[0]?.id ?? null }
    if (props.lanes && d.lane !== null) emit('drop', d.id, d.column, at, d.lane)
    else emit('drop', d.id, d.column, at)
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
function itemsOf(column: TaskGroup, lane: string | null = null): ({ kind: 'task'; task: BoardTask } | { kind: 'gap' })[] {
  const items: ({ kind: 'task'; task: BoardTask } | { kind: 'gap' })[] = []
  const d = drag.value
  const here = !!d?.active && d.column === column.key && d.lane === lane
  let slot = 0
  for (const task of column.tasks) {
    if (here && task.id !== d!.id && slot === d!.index) items.push({ kind: 'gap' })
    items.push({ kind: 'task', task })
    if (!d || task.id !== d.id) slot++
  }
  if (here && d!.index >= slot) items.push({ kind: 'gap' })
  return items
}
const cardClass = (task: BoardTask) => ({
  'is-lifted': drag.value?.active && drag.value.id === task.id,
  'is-done': task.completed,
  'is-fresh': props.fresh === task.id,
  'is-selected': props.selected?.includes(task.id),
  'is-context': props.menu?.isContext(task.id),
})
const isTarget = (column: TaskGroup, lane: string | null = null) => !!drag.value?.active && drag.value.column === column.key && drag.value.lane === lane
/** The header row of a laned board: each column's name and its cards across the lanes. */
const laneHeads = computed(() => props.columns)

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
  <div ref="board" class="board" :class="{ 'is-phone': isPhone, 'is-dragging': drag?.active, 'has-lanes': !!lanes }" role="region" :aria-label="t('project.views.board')" :style="lanes ? { '--board-columns': columns.length } : undefined" @scroll.passive="onBoardScroll">
    <!-- M6.3 N1 (Figma 140:20912): swimlanes — a header row of the columns, then a row per lane. -->
    <template v-if="lanes">
      <div class="lanes__head" role="presentation">
        <span class="lanes__corner" />
        <div v-for="column in laneHeads" :key="column.key" class="lanes__col">
          <h3 class="column__name">{{ column.section?.name ?? t('project.noSection') }}</h3>
          <span class="count" :class="{ 'is-over': column.section && overLimit(column.section.id) }">{{ column.tasks.length }}<span v-if="column.section && overLimit(column.section.id)" class="sr">{{ t('project.wip.over', { limit: column.section.wip_limit ?? 0 }) }}</span></span>
        </div>
      </div>
      <section v-for="lane in lanes" :key="lane.key" class="lane" :class="{ 'is-collapsed': collapsedLanes?.includes(lane.key) }" :aria-label="lane.label" :data-lane="lane.key">
        <button
          type="button"
          class="lane__head"
          :aria-expanded="!collapsedLanes?.includes(lane.key)"
          :aria-label="t(collapsedLanes?.includes(lane.key) ? 'lanes.expand' : 'lanes.collapse', { lane: lane.label })"
          @click="emit('toggleLane', lane.key)"
        >
          <VtIcon :name="collapsedLanes?.includes(lane.key) ? 'chevron-right' : 'chevron-down'" :size="12" class="lane__chevron" />
          <VtAvatar v-if="lane.person" :name="lane.label" size="sm" class="lane__avatar" />
          <span class="lane__name">{{ lane.label }}</span>
          <span v-if="collapsedLanes?.includes(lane.key)" class="count">{{ lane.columns.reduce((n, c) => n + c.tasks.length, 0) }}</span>
          <span v-else class="lane__note" :class="{ 'is-warn': lane.warn }">{{ lane.note }}</span>
        </button>
        <template v-if="!collapsedLanes?.includes(lane.key)">
          <div
            v-for="column in lane.columns"
            :key="column.key"
            class="cell"
            :class="{ 'is-target': isTarget(column, lane.key) }"
            :data-column-id="column.key"
            :data-lane-id="lane.key"
            role="group"
            :aria-label="t('lanes.cell', { lane: lane.label, section: column.section?.name ?? t('project.noSection') })"
          >
            <ol class="column__cards">
              <template v-for="item in itemsOf(column, lane.key)" :key="item.kind === 'gap' ? 'gap' : item.task.id">
                <li v-if="item.kind === 'gap'" class="gap" aria-hidden="true" />
                <BoardCard
                  v-else
                  :task="item.task"
                  :members="members"
                  :can-edit="canEdit"
                  :today="today"
                  :locale="locale"
                  :week-start="weekStart"
                  :time-zone="timeZone"
                  :chips="chips?.[item.task.id] ?? []"
                  :me="me"
                  :card="shownCard"
                  :menu="menu"
                  :href-of="hrefOf"
                  :class="cardClass(item.task)"
                  :aria-selected="selected && selected.length > 0 ? selected.includes(item.task.id) : undefined"
                  aria-keyshortcuts="Meta+ArrowUp Meta+ArrowDown Meta+ArrowLeft Meta+ArrowRight Control+ArrowUp Control+ArrowDown Control+ArrowLeft Control+ArrowRight"
                  :aria-describedby="hintId"
                  @pointerdown="onPointerDown($event, item.task)"
                  @contextmenu="drag?.active ? $event.preventDefault() : cardMenu(item.task).onContextmenu($event)"
                  @keydown="cardMenu(item.task).onKeydown($event); onCardKey($event, item.task)"
                  @keydown.enter.self="emit('open', item.task.id)"
                  @update="(changes) => emit('update', item.task.id, changes)"
                />
              </template>
            </ol>
          </div>
        </template>
      </section>
    </template>

    <template v-else>
      <section
        v-for="column in columns"
        :key="column.key"
        class="column"
        :class="{ 'is-target': isTarget(column) }"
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
            <BoardCard
              v-else
              :task="item.task"
              :members="members"
              :can-edit="canEdit"
              :today="today"
              :locale="locale"
              :week-start="weekStart"
              :time-zone="timeZone"
              :chips="chips?.[item.task.id] ?? []"
              :me="me"
              :card="shownCard"
              :menu="menu"
              :href-of="hrefOf"
              :class="cardClass(item.task)"
              :aria-selected="selected && selected.length > 0 ? selected.includes(item.task.id) : undefined"
              aria-keyshortcuts="Meta+ArrowUp Meta+ArrowDown Meta+ArrowLeft Meta+ArrowRight Control+ArrowUp Control+ArrowDown Control+ArrowLeft Control+ArrowRight"
              :aria-describedby="hintId"
              @pointerdown="onPointerDown($event, item.task)"
              @contextmenu="drag?.active ? $event.preventDefault() : cardMenu(item.task).onContextmenu($event)"
              @keydown="cardMenu(item.task).onKeydown($event); onCardKey($event, item.task)"
              @keydown.enter.self="emit('open', item.task.id)"
              @update="(changes) => emit('update', item.task.id, changes)"
            />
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
    </template>

    <div v-if="drag?.active" class="ghost card" :style="ghostStyle" aria-hidden="true"><p class="ghost__title">{{ drag.title }}</p></div>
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
.lane__head:focus-visible,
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
/* M6.3 N1 (Figma 140:20912): lanes — a 130 px head, then the columns; collapsed: one line. */
.board.has-lanes {
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 2.3) repeat(var(--board-columns), calc(var(--vt-space-14) * 4.1));
  align-items: stretch;
  gap: var(--vt-space-2);
}
.lanes__head,
.lane {
  display: grid;
  grid-column: 1 / -1;
  grid-template-columns: subgrid;
  gap: var(--vt-space-3);
}
.lanes__head {
  align-items: center;
  padding: 0 calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.lanes__col {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  min-width: 0;
}
.lane {
  align-items: start;
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.lane.is-collapsed {
  background: transparent;
}
.lane__head {
  all: unset;
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  min-width: 0;
  border-radius: var(--vt-radius-sm);
  cursor: pointer;
}
.lane.is-collapsed .lane__head {
  flex-direction: row;
  align-items: center;
  gap: var(--vt-space-2);
  grid-column: 1 / -1;
}
.lane__chevron {
  color: var(--vt-text-secondary);
}
.lane__name {
  max-width: 100%;
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.lane.is-collapsed .lane__name {
  color: var(--vt-text-secondary);
}
.lane__note {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.lane__note.is-warn {
  color: var(--vt-status-warning);
}
.cell {
  min-height: calc(var(--vt-space-14) + var(--vt-space-1));
  padding: var(--vt-space-1);
  border: 1px solid transparent;
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  scroll-snap-align: start;
  transition: border-color var(--vt-motion-fast-duration) var(--vt-motion-fast-easing);
}
.cell.is-target {
  border-color: var(--vt-accent-line);
}
.cell .column__cards {
  gap: var(--vt-space-1);
}
/* Figma 140:20912: a lane's card sits on surface/1 inside its surface/2 cell, 10 px in. */
.cell .card {
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.cell .card:not(.is-selected, .is-context) {
  background: var(--vt-surface-1);
}
/* Dev note 2: on a phone the lanes stack; one column fills the screen and pages sideways as before. */
.board.has-lanes.is-phone {
  grid-template-columns: repeat(var(--board-columns), calc(100vw - var(--vt-space-14)));
}
.board.has-lanes.is-phone .lanes__corner {
  display: none;
}
.board.has-lanes.is-phone .lane__head {
  position: sticky;
  left: 0;
  grid-column: 1 / -1;
  flex-direction: row;
  align-items: center;
  gap: var(--vt-space-2);
}
.ghost__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
</style>
