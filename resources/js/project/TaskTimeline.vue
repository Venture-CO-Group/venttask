<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { VtButton, VtChip, VtEmptyState, VtIcon, VtMenu, VtSkeleton, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { lastActor } from './assigneeToasts'
import { addDaysIso } from './dates'
import { dueDay } from './calendar'
import { groupTasks } from './view'
import { arrowsOf, bandsOf, changesFor, daysBetween, daysOf, elbow, isoWeek, lengthOf, moved, placement, resized, scheduleOn, weekTicks, windowOf, type Placed, type Zoom } from './timeline'
import type { BoardTask, Section } from './types'
import type { UpdateOutcome } from './useProjectBoard'
import { longPress, type TaskMenuBinding } from './useTaskMenu'

/**
 * M7.5 Timeline (Figma 167:26618, dev notes 1–5): bars from start to due, a dot for a due date only, a
 * diamond for a milestone; dependency arrows (a conflict in danger with an alert, never rescheduled);
 * drag to move or resize (Alt+←/→, Shift+Alt+←/→ from the keyboard) with If-Match through the board's
 * optimistic write — an Undo toast, a jump back with Retry on failure, the newer dates on a 409. Bars
 * of a person without edit rights carry a lock and do not drag; the phone only reads. Own SVG/CSS grid.
 */
const props = defineProps<{
  tasks: BoardTask[]
  sections: Section[]
  groupBy: 'section' | 'assignee'
  zoom: Zoom
  today: string
  locale: string
  weekStart: number
  timeZone?: string
  canEdit: boolean
  /** The phone (Figma 172:27307): read-only, scrolls sideways, a tap opens the task. */
  readOnly?: boolean
  loading?: boolean
  failed?: boolean
  /** sub → name (the assignee groups). */
  names?: Record<string, string>
  menu?: TaskMenuBinding<BoardTask>
  hrefOf?: (id: string) => string
  /** The board's optimistic task write (If-Match, rule 7), quiet: this view says what happened. */
  write: (id: string, changes: Record<string, unknown>) => Promise<UpdateOutcome>
}>()
const emit = defineEmits<{ open: [id: string]; zoom: [zoom: Zoom]; group: [by: 'section' | 'assignee']; retry: [] }>()
const { t } = useI18n()
const { toast } = useToast()

const editable = computed(() => props.canEdit && !props.readOnly)
const zooms = computed<Zoom[]>(() => (props.readOnly ? ['week', 'month'] : ['day', 'week', 'month']))

// ---- what goes where -------------------------------------------------------------------------
const placedOf = computed(() => {
  const out = new Map<string, Placed>()
  for (const task of props.tasks) {
    const p = placement(task, props.timeZone)
    if (p) out.set(task.id, p)
  }
  return out
})
const unscheduled = computed(() => props.tasks.filter((task) => !placedOf.value.has(task.id) && !task.completed))
const window_ = computed(() => windowOf(props.zoom, [...placedOf.value.values()], props.today, props.weekStart))
const days = computed(() => daysOf(window_.value))
const bands = computed(() => bandsOf(props.zoom, window_.value, props.weekStart))
const ticks = computed(() => (props.zoom === 'month' ? weekTicks(window_.value, props.weekStart) : []))
const todayAt = computed(() => daysBetween(window_.value.from, props.today))
const offsetOf = (day: string) => daysBetween(window_.value.from, day)

const collapsed = ref<string[]>([])
type Row = { kind: 'group'; key: string; label: string; count: number } | { kind: 'task'; task: BoardTask; placed: Placed }
const rows = computed<Row[]>(() => {
  const scheduled = props.tasks.filter((task) => placedOf.value.has(task.id))
  const out: Row[] = []
  for (const group of groupTasks(scheduled, props.sections, props.groupBy, props.today, props.timeZone)) {
    if (group.tasks.length === 0) continue
    const label = group.section ? group.section.name
      : props.groupBy === 'assignee' ? (group.key === 'none' ? t('project.assignee.none') : (props.names?.[group.key] ?? t('lanes.formerMember')))
      : t('project.noSection')
    out.push({ kind: 'group', key: group.key, label, count: group.tasks.length })
    if (collapsed.value.includes(group.key)) continue
    for (const task of group.tasks) out.push({ kind: 'task', task, placed: placedOf.value.get(task.id)! })
  }
  return out
})
const rowIndex = computed(() => new Map(rows.value.flatMap((row, i) => (row.kind === 'task' ? [[row.task.id, i] as const] : []))))
const empty = computed(() => !props.loading && placedOf.value.size === 0)
function toggleGroup(key: string) {
  collapsed.value = collapsed.value.includes(key) ? collapsed.value.filter((k) => k !== key) : [...collapsed.value, key]
}

// ---- dates in words --------------------------------------------------------------------------
const fmt = computed(() => new Intl.DateTimeFormat(props.locale, { month: 'short', day: 'numeric', timeZone: 'UTC' }))
const at = (iso: string) => new Date(`${iso}T00:00:00Z`)
const short = (iso: string) => fmt.value.format(at(iso))
const rangeText = (p: { from: string; to: string }) => (p.from === p.to ? short(p.to) : t('timeline.range', { from: short(p.from), to: short(p.to) }))
const weekday = computed(() => new Intl.DateTimeFormat(props.locale, { weekday: props.zoom === 'day' ? 'short' : 'narrow', day: 'numeric', timeZone: 'UTC' }))
const dayHead = (iso: string) => weekday.value.format(at(iso))
const monthName = computed(() => new Intl.DateTimeFormat(props.locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }))
const bandLabel = (band: { from: string; to: string }) =>
  props.zoom === 'month' ? monthName.value.format(at(band.from)) : t('timeline.weekBand', { week: isoWeek(band.from), range: rangeText(band) })
const isWeekend = (iso: string) => [0, 6].includes(at(iso).getUTCDay())

// ---- pixels (the arrows and the drag need them; the layout itself is CSS from tokens) ------------
const scroller = ref<HTMLElement>()
const lanesRef = ref<HTMLElement>()
const probe = ref<HTMLElement>()
const dayPx = ref(0)
const rowPx = ref(0)
function measure() {
  dayPx.value = probe.value?.offsetWidth ?? 0
  rowPx.value = probe.value?.offsetHeight ?? 0
}
const reduced = typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-reduced-motion: reduce)') : null
function scrollToDay(day: string, smooth = false) {
  const el = scroller.value
  if (!el || dayPx.value === 0) return
  const left = Math.max(0, offsetOf(day) * dayPx.value - el.clientWidth / 3)
  el.scrollTo?.({ left, behavior: smooth && !reduced?.matches ? 'smooth' : 'auto' })
}
function goToday() {
  scrollToDay(props.today, true)
}
function page(by: 1 | -1) {
  const el = scroller.value
  if (!el) return
  el.scrollBy?.({ left: by * el.clientWidth * 0.8, behavior: reduced?.matches ? 'auto' : 'smooth' })
}
// The range in view, for the toolbar.
const visible = ref<{ from: string; to: string } | null>(null)
let frame = 0
function onScroll() {
  cancelAnimationFrame(frame)
  frame = requestAnimationFrame(() => {
    const el = scroller.value
    const lanes = lanesRef.value
    if (!el || !lanes || dayPx.value === 0) return
    const first = Math.max(0, Math.floor((el.scrollLeft) / dayPx.value))
    const width = el.clientWidth - lanes.offsetLeft
    const last = Math.min(days.value.length - 1, first + Math.max(0, Math.floor(width / dayPx.value) - 1))
    visible.value = { from: days.value[first]!, to: days.value[last]! }
  })
}
const onResize = () => {
  measure()
  onScroll()
}
onMounted(async () => {
  await nextTick()
  measure()
  scrollToDay(props.today)
  onScroll()
  window.addEventListener('resize', onResize)
})
onBeforeUnmount(() => {
  window.removeEventListener('resize', onResize)
  cancelAnimationFrame(frame)
})
watch(() => props.zoom, async () => {
  await nextTick()
  measure()
  scrollToDay(props.today)
  onScroll()
})
watch(empty, async () => {
  await nextTick()
  onResize()
})
watch(() => props.loading, async (now) => {
  if (now) return
  await nextTick()
  measure()
  scrollToDay(props.today)
  onScroll()
})

// ---- the arrows ------------------------------------------------------------------------------
const byId = computed(() => new Map(props.tasks.map((task) => [task.id, task] as const)))
const arrows = computed(() => {
  const px = dayPx.value
  const row = rowPx.value
  if (px === 0 || row === 0) return []
  const shown = new Map([...placedOf.value].filter(([id]) => rowIndex.value.has(id)).map(([id, p]) => [id, shownPlacement(id, p)] as const))
  return arrowsOf(props.tasks, shown).map((arrow) => {
    const a = shown.get(arrow.from)!
    const b = shown.get(arrow.to)!
    const x1 = (offsetOf(a.to) + 1) * px - (a.kind === 'bar' ? 0 : px / 2)
    const x2 = offsetOf(b.from) * px + (b.kind === 'bar' ? 0 : px / 2 - row / 4)
    const y1 = rowIndex.value.get(arrow.from)! * row + row / 2
    const y2 = rowIndex.value.get(arrow.to)! * row + row / 2
    const blocker = byId.value.get(arrow.from)
    return { ...arrow, key: `${arrow.from}>${arrow.to}`, d: elbow(x1, y1, x2, y2, Math.max(4, Math.min(12, px / 4))), x2, y2, title: blocker?.title ?? '' }
  })
})

// ---- dragging (pointer) ----------------------------------------------------------------------
interface Drag {
  id: string
  mode: 'move' | 'from' | 'to'
  origin: Placed
  startX: number
  by: number
  active: boolean
}
const drag = ref<Drag | null>(null)
let justDragged = false
function shownPlacement(id: string, p: Placed): Placed {
  const d = drag.value
  if (!d || d.id !== id || d.by === 0) return p
  return d.mode === 'move' ? moved(d.origin, d.by) : resized(d.origin, d.mode, d.by)
}
function onPointerDown(event: PointerEvent, task: BoardTask, placed: Placed) {
  justDragged = false
  if (!editable.value || event.button !== 0 || dayPx.value === 0) return
  const handle = (event.target as HTMLElement).closest<HTMLElement>('[data-edge]')?.dataset.edge as 'from' | 'to' | undefined
  drag.value = { id: task.id, mode: handle ?? 'move', origin: placed, startX: event.clientX, by: 0, active: false }
  ;(event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId)
}
function onPointerMove(event: PointerEvent) {
  const d = drag.value
  if (!d) return
  const dx = (document.dir === 'rtl' ? -1 : 1) * (event.clientX - d.startX)
  if (!d.active && Math.abs(dx) < 4) return
  d.active = true
  d.by = Math.round(dx / dayPx.value)
}
async function onPointerUp() {
  const d = drag.value
  if (!d) return
  drag.value = null
  if (!d.active) return
  justDragged = true // the click that follows a drag is not an open
  const task = props.tasks.find((x) => x.id === d.id)
  if (!task || d.by === 0) return
  await commit(task, d.mode === 'move' ? moved(d.origin, d.by) : resized(d.origin, d.mode, d.by), d.origin)
}
function cancelDrag() {
  drag.value = null
}
const dragTip = computed(() => {
  const d = drag.value
  if (!d || !d.active || d.by === 0) return null
  const next = d.mode === 'move' ? moved(d.origin, d.by) : resized(d.origin, d.mode, d.by)
  return { id: d.id, text: t('timeline.dragRange', { range: rangeText(next), count: lengthOf(next) }) }
})

/** U3: a plain click opens the panel; ⌘/Ctrl-, Shift- and middle-click are the browser's. A drag is no click. */
function onClick(event: MouseEvent, task: BoardTask) {
  if (justDragged) {
    justDragged = false
    event.preventDefault()
    return
  }
  if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return
  event.preventDefault()
  emit('open', task.id)
}

// ---- the keyboard: Alt+←/→ a day, Shift+Alt+←/→ the length ------------------------------------
async function onKey(event: KeyboardEvent, task: BoardTask, placed: Placed) {
  props.menu?.handlers(task).onKeydown(event)
  if (!event.altKey || (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight')) return
  event.preventDefault()
  if (!editable.value) {
    live.value = t('timeline.locked')
    return
  }
  const by = (event.key === 'ArrowRight' ? 1 : -1) * (document.dir === 'rtl' ? -1 : 1)
  await commit(task, event.shiftKey ? resized(placed, 'to', by) : moved(placed, by), placed)
  await nextTick()
  document.querySelector<HTMLElement>(`[data-tl-task="${task.id}"]`)?.focus()
}

// ---- the write and its toasts (Figma 172:27203) -----------------------------------------------
const live = ref('')
type Dates = Pick<BoardTask, 'start_on' | 'due_on' | 'due_at'>
const datesOf = (task: BoardTask): Dates => ({ start_on: task.start_on, due_on: task.due_on, due_at: task.due_at })
/** Several quick changes of one task (keys, drags within the toast's window) undo to where they began. */
const bursts = new Map<string, { origin: Dates; at: number }>()
const BURST_MS = 2000

async function commit(task: BoardTask, next: Placed, before: Placed | null, offerUndo = true) {
  const changes = before === null ? scheduleOn(task, next.to) : changesFor(task, next, props.timeZone)
  if (Object.keys(changes).length === 0) return
  const origin = datesOf(task)
  await send(task, changes, origin, before, next, offerUndo)
}

async function send(task: BoardTask, changes: Record<string, unknown>, origin: Dates, before: Placed | null, next: Placed | null, offerUndo: boolean): Promise<void> {
  const outcome = await props.write(task.id, changes)
  const title = task.title
  if (outcome === 'ok' || outcome === 'queued') {
    const now = Date.now()
    const burst = bursts.get(task.id)
    const kept = burst && now - burst.at < BURST_MS ? burst : { origin, at: now }
    kept.at = now
    bursts.set(task.id, kept)
    const description = next ? t('timeline.toast.movedBody', { title, range: rangeText(next) }) : title
    live.value = description
    if (!offerUndo) return
    toast({
      variant: 'success',
      duration: 8000,
      title: t('timeline.toast.moved'),
      description,
      action: { label: t('actions.undo'), onAction: () => void restore(task.id, kept.origin) },
      coalesce: { key: `timeline:${task.id}`, render: () => ({ title: t('timeline.toast.moved'), description }) },
    })
    return
  }
  if (outcome === 'conflict') {
    const name = lastActor(task.id)
    toast({ variant: 'info', title: name ? t('timeline.toast.changedBy', { name }) : t('timeline.toast.changedBySomeone'), description: t('timeline.toast.latestKept') })
    return
  }
  if (outcome === 'failed') {
    toast({
      variant: 'error',
      duration: 0,
      title: t('timeline.toast.failed'),
      description: before ? t('timeline.toast.failedBody', { range: rangeText(before) }) : t('timeline.toast.failedUnscheduled'),
      action: { label: t('actions.retry'), onAction: () => void retry(task.id, changes, origin, before, next) },
    })
  }
}
async function retry(id: string, changes: Record<string, unknown>, origin: Dates, before: Placed | null, next: Placed | null) {
  const task = props.tasks.find((x) => x.id === id)
  if (task) await send(task, changes, origin, before, next, true)
}
/** Undo: back to the dates before the change (only what differs is written; a second run writes nothing). */
async function restore(id: string, origin: Dates) {
  const task = props.tasks.find((x) => x.id === id)
  if (!task) return
  const changes: Record<string, unknown> = {}
  for (const key of ['start_on', 'due_on', 'due_at'] as const) if (task[key] !== origin[key]) changes[key] = origin[key]
  if (Object.keys(changes).length === 0) return
  bursts.delete(id)
  const restored = placement({ ...task, ...origin }, props.timeZone)
  await send(task, changes, datesOf(task), placement(task, props.timeZone), restored, false)
}

// ---- Unscheduled (the calendar's pattern) -----------------------------------------------------
const trayOpen = ref(false)
const traying = ref<string | null>(null)
const overDay = ref<string | null>(null)
function dayAtX(clientX: number): string | null {
  const lanes = lanesRef.value
  if (!lanes || dayPx.value === 0) return null
  const rect = lanes.getBoundingClientRect()
  const index = Math.floor((document.dir === 'rtl' ? rect.right - clientX : clientX - rect.left) / dayPx.value)
  return index < 0 || index >= days.value.length ? null : days.value[index]!
}
function onTrayDragStart(event: DragEvent, task: BoardTask) {
  if (!editable.value) return event.preventDefault()
  traying.value = task.id
  event.dataTransfer?.setData('text/plain', task.id)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}
function onGridDragOver(event: DragEvent) {
  if (!traying.value) return
  event.preventDefault()
  overDay.value = dayAtX(event.clientX)
}
async function onGridDrop(event: DragEvent) {
  const id = traying.value
  const day = dayAtX(event.clientX)
  traying.value = null
  overDay.value = null
  const task = props.tasks.find((x) => x.id === id)
  if (task && day) await schedule(task, day)
}
async function schedule(task: BoardTask, day: string) {
  const changes = scheduleOn(task, day)
  const next = placement({ ...task, ...changes }, props.timeZone)
  await send(task, changes, datesOf(task), null, next, true)
}
/** The tray's keyboard equivalent: Alt+→ schedules the task on today. */
async function onTrayKey(event: KeyboardEvent, task: BoardTask) {
  props.menu?.handlers(task).onKeydown(event)
  if (!event.altKey || event.key !== 'ArrowRight' || !editable.value) return
  event.preventDefault()
  await schedule(task, props.today)
}
const trayNote = (task: BoardTask) => (task.start_on ? t('timeline.startOnly', { date: short(task.start_on) }) : t('timeline.noDates'))

// ---- the bar's words ---------------------------------------------------------------------------
function barLabel(task: BoardTask, p: Placed): string {
  if (p.kind === 'dot') return t('timeline.dueLabel', { title: task.title, date: short(p.to) })
  if (p.kind === 'milestone') return t('timeline.dateLabel', { title: task.title, date: short(p.to) })
  return t('timeline.barLabel', { title: task.title, range: rangeText(p) })
}
/** Month zoom (Figma 172:27135): the title goes beside a bar too narrow for it. */
const outside = (task: BoardTask, p: Placed) => p.kind !== 'bar' || lengthOf(p) * dayPx.value < task.title.length * 7 + 24
const conflicts = computed(() => new Map(arrows.value.filter((a) => a.conflict).map((a) => [a.to, a] as const)))
const conflictOf = (id: string) => conflicts.value.get(id)

const groupItems = computed<VtMenuItem[]>(() => (['section', 'assignee'] as const).map((by) => ({ key: by, label: t(`timeline.groupBy.${by}`) })))
const noMenu = { onContextmenu: () => undefined, onKeydown: () => undefined }
const presses = new Map<string, ReturnType<typeof longPress>>()
function press(task: BoardTask) {
  let p = presses.get(task.id)
  if (!p) {
    p = longPress((event) => props.menu?.openFrom(task, event.target as HTMLElement, { x: event.clientX, y: event.clientY }))
    presses.set(task.id, p)
  }
  return p
}
const toolbarRange = computed(() => (visible.value ? t('timeline.range', { from: short(visible.value.from), to: short(visible.value.to) }) : ''))
// Figma 172:27271: skeleton bars at staggered starts (in grid steps).
const skeleton = [{ skip: 0, width: 2.5 }, { skip: 5, width: 3.25 }, { skip: 11, width: 2.25 }, { skip: 2.5, width: 3 }, { skip: 7.5, width: 1.75 }]
</script>

<template>
  <section class="tl" :class="[`is-${zoom}`, { 'is-phone': readOnly }]" :aria-label="t('timeline.label')" data-testid="timeline">
    <span ref="probe" class="tl__probe" aria-hidden="true" />
    <header class="tl__bar">
      <div class="tl__zoom" role="group" :aria-label="t('timeline.zoom')">
        <VtChip v-for="z in zooms" :key="z" :selected="zoom === z" :data-testid="`timeline-zoom-${z}`" @update:selected="(on: boolean) => on && emit('zoom', z)">{{ t(`timeline.zoomLevel.${z}`) }}</VtChip>
      </div>
      <span class="tl__spacer" />
      <template v-if="!readOnly">
        <VtButton variant="ghost" size="sm" icon="calendar" data-testid="timeline-today" @click="goToday">{{ t('timeline.today') }}</VtButton>
        <button type="button" class="tl__nav" :aria-label="t('timeline.earlier')" @click="page(-1)"><VtIcon name="chevron-right" :size="16" class="tl__back" /></button>
        <span class="tl__range" aria-live="polite">{{ toolbarRange }}</span>
        <button type="button" class="tl__nav" :aria-label="t('timeline.later')" @click="page(1)"><VtIcon name="chevron-right" :size="16" /></button>
        <VtMenu :items="groupItems" :label="t('timeline.groupMenu')" align="end" @select="(item) => emit('group', item.key as 'section')">
          <template #trigger="slot"><button type="button" class="tl__pill" v-bind="slot" data-testid="timeline-group"><VtIcon name="layers" :size="14" />{{ t('timeline.group', { by: t(`timeline.groupBy.${groupBy}`) }) }}<VtIcon name="chevron-down" :size="12" /></button></template>
        </VtMenu>
        <VtButton variant="secondary" size="sm" icon="inbox" :aria-expanded="trayOpen" data-testid="timeline-tray-toggle" @click="trayOpen = !trayOpen">{{ t('timeline.unscheduled', { count: unscheduled.length }) }}</VtButton>
      </template>
      <span v-else class="tl__viewonly"><VtIcon name="eye" :size="14" />{{ t('timeline.viewOnly') }}</span>
    </header>

    <div v-if="failed && tasks.length === 0" class="tl__error" role="alert" data-testid="timeline-error">
      <p class="tl__error-title"><VtIcon name="alert" :size="14" />{{ t('timeline.error.title') }}</p>
      <p class="tl__error-body">{{ t('timeline.error.body') }}</p>
      <VtButton variant="secondary" size="sm" icon="refresh" @click="emit('retry')">{{ t('actions.retry') }}</VtButton>
    </div>

    <div v-else-if="loading" class="tl__loading" :aria-label="t('timeline.loading')" aria-busy="true" data-testid="timeline-loading">
      <div v-for="(bar, i) in skeleton" :key="i" class="tl__skel" :style="{ '--skip': bar.skip }"><VtSkeleton shape="rect" :width="`calc(var(--vt-space-14) * ${bar.width})`" height="var(--vt-space-5)" /></div>
    </div>

    <div v-else class="tl__body" :class="{ 'has-tray': trayOpen && !readOnly }">
      <div class="tl__main">
      <VtEmptyState v-if="empty" icon="calendar" :title="t('timeline.empty.title')" :text="t('timeline.empty.body')" data-testid="timeline-empty">
        <template v-if="!readOnly" #action>
          <VtButton variant="secondary" size="sm" icon="plus" @click="trayOpen = true">{{ t('timeline.empty.open', { count: unscheduled.length }) }}</VtButton>
        </template>
      </VtEmptyState>

      <!-- Always drawn (also when empty): the Unscheduled tray drops onto it. -->
      <div
        ref="scroller"
        class="tl__scroll"
        :class="{ 'is-empty': empty }"
        :style="{ '--days': days.length, '--rows': rows.length, '--today': todayAt }"
        @scroll.passive="onScroll"
        @dragover="onGridDragOver"
        @drop.prevent="onGridDrop"
        @dragleave.self="overDay = null"
      >
        <div class="tl__grid">
          <div class="tl__corner">{{ t('timeline.taskColumn') }}</div>
          <div class="tl__head" aria-hidden="true">
            <div class="tl__bands">
              <span v-for="band in bands" :key="band.key" class="tl__band" :style="{ '--x': band.start, '--w': band.span }">{{ bandLabel(band) }}</span>
            </div>
            <div v-if="zoom !== 'month'" class="tl__days">
              <span v-for="day in days" :key="day" class="tl__day" :class="{ 'is-weekend': isWeekend(day), 'is-today': day === today }">{{ dayHead(day) }}</span>
            </div>
            <div v-else class="tl__ticks">
              <span v-for="tick in ticks" :key="tick.day" class="tl__tick" :style="{ '--x': tick.start }">{{ t('timeline.weekTick', { week: isoWeek(tick.day) }) }}</span>
            </div>
            <span v-if="todayAt >= 0 && todayAt < days.length" class="tl__today-pill">{{ t('timeline.today') }}</span>
          </div>

          <!-- The canvas behind the rows: day columns, weekends, today line, arrows. -->
          <div ref="lanesRef" class="tl__canvas" aria-hidden="true">
            <template v-if="zoom !== 'month'">
              <span v-for="(day, i) in days" :key="day" class="tl__col" :class="{ 'is-weekend': isWeekend(day), 'is-over': overDay === day }" :style="{ '--x': i }" />
            </template>
            <template v-else>
              <span v-for="band in bands" :key="band.key" class="tl__col tl__col--month" :style="{ '--x': band.start, '--w': band.span }" />
              <span v-if="overDay" class="tl__col is-over" :style="{ '--x': offsetOf(overDay) }" />
            </template>
            <span v-if="todayAt >= 0 && todayAt < days.length" class="tl__today" data-testid="timeline-today-line" />
            <svg class="tl__arrows" :width="days.length * dayPx" :height="rows.length * rowPx">
              <g v-for="arrow in arrows" :key="arrow.key" :class="{ 'is-conflict': arrow.conflict }" :data-testid="arrow.conflict ? 'timeline-conflict' : 'timeline-arrow'">
                <path :d="arrow.d" class="tl__arrow" />
                <path :d="`M ${arrow.x2 - 5} ${arrow.y2 - 4} L ${arrow.x2} ${arrow.y2} L ${arrow.x2 - 5} ${arrow.y2 + 4}`" class="tl__arrowhead" />
              </g>
            </svg>
          </div>

          <template v-for="(row, i) in rows" :key="row.kind === 'group' ? `g:${row.key}` : row.task.id">
            <div v-if="row.kind === 'group'" class="tl__row tl__row--group">
              <button type="button" class="tl__name tl__name--group" :style="{ gridRow: i + 2 }" :aria-expanded="!collapsed.includes(row.key)" @click="toggleGroup(row.key)">
                <VtIcon :name="collapsed.includes(row.key) ? 'chevron-right' : 'chevron-down'" :size="12" />
                <span class="tl__group-label">{{ row.label }}</span>
              </button>
              <div class="tl__lane tl__lane--group" :style="{ gridRow: i + 2 }" />
            </div>
            <div v-else class="tl__row">
              <span class="tl__name" :style="{ gridRow: i + 2 }">
                <span class="tl__title">{{ row.task.title }}</span>
                <VtIcon v-if="!editable && !readOnly" name="lock" :size="12" class="tl__lock" :aria-label="t('timeline.locked')" />
              </span>
              <div class="tl__lane" :style="{ gridRow: i + 2 }">
                <template v-for="p in [shownPlacement(row.task.id, row.placed)]" :key="p.kind">
                  <span v-if="drag?.id === row.task.id && drag.by !== 0" class="tl__ghost" :class="`is-${row.placed.kind}`" :style="{ '--x': offsetOf(row.placed.from), '--w': lengthOf(row.placed) }" />
                  <span v-if="dragTip?.id === row.task.id" class="tl__tip" role="status" :style="{ '--x': offsetOf(p.from) }">{{ dragTip.text }}</span>
                  <a
                    :href="hrefOf ? hrefOf(row.task.id) : '#'"
                    class="tl__item"
                    :class="[`is-${p.kind}`, { 'is-done': row.task.completed, 'is-locked': !editable, 'is-dragging': drag?.id === row.task.id && drag.active, 'is-outside': outside(row.task, p), 'is-context': menu?.isContext(row.task.id) }]"
                    :style="{ '--x': offsetOf(p.from), '--w': lengthOf(p) }"
                    :data-tl-task="row.task.id"
                    :data-from="p.from"
                    :data-to="p.to"
                    :aria-label="editable ? barLabel(row.task, p) : t('timeline.lockedLabel', { label: barLabel(row.task, p) })"
                    :aria-keyshortcuts="editable ? 'Alt+ArrowLeft Alt+ArrowRight Shift+Alt+ArrowLeft Shift+Alt+ArrowRight' : undefined"
                    :title="editable ? t('timeline.keys') : undefined"
                    data-testid="timeline-item"
                    draggable="false"
                    @pointerdown="onPointerDown($event, row.task, row.placed); press(row.task).onPointerdown($event)"
                    @pointermove="onPointerMove($event); press(row.task).onPointermove($event)"
                    @pointerup="onPointerUp(); press(row.task).onPointerup()"
                    @pointercancel="cancelDrag(); press(row.task).onPointercancel()"
                    @keydown.esc="cancelDrag"
                    @keydown="onKey($event, row.task, row.placed)"
                    @click="onClick($event, row.task)"
                    @click.capture="press(row.task).onClickCapture($event)"
                    @contextmenu="(menu?.handlers(row.task) ?? noMenu).onContextmenu($event)"
                  >
                    <span v-if="p.kind === 'dot'" class="tl__dot" />
                    <span v-else-if="p.kind === 'milestone'" class="tl__diamond" />
                    <template v-else>
                      <span v-if="editable" class="tl__handle" data-edge="from" />
                      <VtIcon v-if="!editable && !readOnly" name="lock" :size="12" class="tl__bar-lock" />
                      <span v-if="!outside(row.task, p)" class="tl__bar-text">{{ row.task.title }}</span>
                      <span v-if="editable" class="tl__handle tl__handle--end" data-edge="to" />
                    </template>
                  </a>
                  <span v-if="outside(row.task, p)" class="tl__aside" :style="{ '--x': offsetOf(p.from), '--w': lengthOf(p) }" aria-hidden="true">{{ p.kind === 'bar' ? row.task.title : barLabel(row.task, p) }}</span>
                  <span v-if="conflictOf(row.task.id)" class="tl__alert" :style="{ '--x': offsetOf(p.from) }" role="img" :aria-label="t('timeline.conflict', { title: conflictOf(row.task.id)!.title })" :title="t('timeline.conflict', { title: conflictOf(row.task.id)!.title })" data-testid="timeline-conflict-icon">
                    <VtIcon name="alert" :size="14" />
                  </span>
                </template>
              </div>
            </div>
          </template>
        </div>
      </div>
      </div>

      <aside v-if="trayOpen && !readOnly" class="tl__tray" :aria-label="t('timeline.unscheduledTitle')" data-testid="timeline-tray">
        <header class="tl__tray-head">
          <VtIcon name="inbox" :size="14" />
          <h4 class="tl__tray-title">{{ t('timeline.unscheduled', { count: unscheduled.length }) }}</h4>
          <button type="button" class="tl__nav" :aria-label="t('shell.dismiss')" @click="trayOpen = false"><VtIcon name="x" :size="14" /></button>
        </header>
        <p class="tl__hint">{{ t('timeline.unscheduledHint') }}</p>
        <a
          v-for="task in unscheduled"
          :key="task.id"
          :href="hrefOf ? hrefOf(task.id) : '#'"
          class="tl__tray-item"
          :class="{ 'is-dragging': traying === task.id }"
          :draggable="editable ? 'true' : 'false'"
          :aria-keyshortcuts="editable ? 'Alt+ArrowRight' : undefined"
          :title="editable ? t('timeline.trayKeys') : undefined"
          data-testid="timeline-tray-item"
          @dragstart="onTrayDragStart($event, task)"
          @dragend="traying = null; overDay = null"
          @click="onClick($event, task)"
          @keydown="onTrayKey($event, task)"
          @contextmenu="(menu?.handlers(task) ?? noMenu).onContextmenu($event)"
        >
          <VtIcon name="more" :size="12" class="tl__grip" />
          <span class="tl__tray-text"><span class="tl__tray-name">{{ task.title }}</span><span class="tl__tray-note">{{ trayNote(task) }}</span></span>
        </a>
        <p v-if="unscheduled.length === 0" class="tl__hint">{{ t('timeline.unscheduledNone') }}</p>
      </aside>
    </div>
    <p v-if="readOnly" class="tl__hint">{{ t('timeline.phoneHint') }}</p>
    <p class="tl__sr" aria-live="polite">{{ live }}</p>
  </section>
</template>

<style scoped>
.tl,
.tl * {
  box-sizing: border-box;
}
.tl {
  --tl-day: var(--vt-space-14);
  --tl-row: var(--vt-space-10);
  --tl-name: calc(var(--vt-space-14) * 4 + var(--vt-space-4));
  --tl-head: calc(var(--vt-space-10) + var(--vt-space-1));
  display: grid;
  gap: var(--vt-space-3);
  min-width: 0;
}
.tl.is-phone {
  --tl-name: calc(var(--vt-space-14) * 2);
}
.tl.is-day {
  --tl-day: calc(var(--vt-space-14) * 2);
}
.tl.is-month {
  --tl-day: calc(var(--vt-space-1) * 1.5);
}
.tl__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-1);
}
.tl__zoom {
  display: flex;
  gap: var(--vt-space-1);
}
.tl__spacer {
  flex: 1;
}
.tl__nav {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.tl__nav:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.tl__back {
  transform: scaleX(-1);
}
.tl__range {
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  white-space: nowrap;
}
.tl__pill {
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  height: var(--vt-space-8);
  padding: 0 calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.tl__viewonly {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tl__body {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  overflow: hidden;
}
.tl__body.has-tray {
  grid-template-columns: minmax(0, 1fr) calc(var(--vt-space-14) * 4.5);
}
.tl__main {
  display: grid;
  min-width: 0;
}
.tl__scroll.is-empty {
  min-height: calc(var(--vt-space-14) * 2);
}
.tl__main > [data-testid='timeline-empty'] {
  margin: var(--vt-space-4);
}
.tl__scroll {
  position: relative;
  overflow: auto;
  max-height: calc(100vh - var(--vt-space-14) * 4);
  min-height: calc(var(--vt-space-14) * 4);
}
.tl__probe {
  position: absolute;
  width: var(--tl-day);
  height: var(--tl-row);
  visibility: hidden;
  pointer-events: none;
}
.tl__grid {
  display: grid;
  grid-template-columns: var(--tl-name) calc(var(--days) * var(--tl-day));
  grid-auto-rows: var(--tl-row);
  width: max-content;
  position: relative;
}
.tl__corner {
  position: sticky;
  top: 0;
  left: 0;
  z-index: 6;
  grid-row: 1;
  grid-column: 1;
  display: flex;
  align-items: center;
  height: var(--tl-head);
  padding: 0 calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border-right: 1px solid var(--vt-border);
  border-bottom: 1px solid var(--vt-border-subtle);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tl__head {
  position: sticky;
  top: 0;
  z-index: 5;
  grid-row: 1;
  grid-column: 2;
  height: var(--tl-head);
  border-bottom: 1px solid var(--vt-border-subtle);
  background: var(--vt-surface-2);
}
.tl__grid {
  grid-template-rows: var(--tl-head);
}
.tl__bands,
.tl__days,
.tl__ticks {
  position: relative;
  height: 50%;
}
.tl__band,
.tl__tick {
  position: absolute;
  inset-inline-start: calc(var(--x) * var(--tl-day));
  padding: var(--vt-space-1) var(--vt-space-2) 0;
  /* Figma text/tertiary fails AA on surface/2 (the H43 pattern): text/secondary. */
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
  white-space: nowrap;
}
.tl__band {
  width: calc(var(--w) * var(--tl-day));
  overflow: hidden;
  text-overflow: ellipsis;
  border-inline-start: 1px solid var(--vt-border-subtle);
}
.tl__tick {
  padding: var(--vt-space-1) var(--vt-space-1) 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-transform: none;
}
.tl__days {
  display: flex;
}
.tl__day {
  flex: none;
  width: var(--tl-day);
  padding: 0 var(--vt-space-2);
  border-inline-start: 1px solid var(--vt-border-subtle);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  white-space: nowrap;
  overflow: hidden;
}
.tl__today-pill {
  position: absolute;
  bottom: calc(-1 * var(--vt-space-6) + var(--vt-space-1) / 2);
  inset-inline-start: calc(var(--today) * var(--tl-day) + var(--tl-day) / 2);
  transform: translateX(-50%);
  padding: calc(var(--vt-space-1) / 2) calc(var(--vt-space-1) * 1.5);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent);
  color: var(--vt-text-on-accent);
  font: var(--vt-type-caption);
  white-space: nowrap;
  z-index: 3;
}
.tl__canvas {
  grid-column: 2;
  grid-row: 2 / span var(--rows);
  position: relative;
  pointer-events: none;
}
.tl__col {
  position: absolute;
  top: 0;
  bottom: 0;
  inset-inline-start: calc(var(--x) * var(--tl-day));
  width: var(--tl-day);
  border-inline-start: 1px solid var(--vt-border-subtle);
}
.tl__col--month {
  width: calc(var(--w) * var(--tl-day));
}
.tl__col.is-weekend {
  background: var(--vt-surface-2);
}
.tl__col.is-over {
  background: var(--vt-accent-soft);
  outline: 1px dashed var(--vt-accent);
}
.tl__today {
  position: absolute;
  top: 0;
  bottom: 0;
  inset-inline-start: calc(var(--today) * var(--tl-day) + var(--tl-day) / 2 - 1px);
  width: 2px;
  background: var(--vt-accent);
  z-index: 1;
}
.tl__arrows {
  position: absolute;
  top: 0;
  inset-inline-start: 0;
  overflow: visible;
  z-index: 1;
}
.tl__arrow,
.tl__arrowhead {
  fill: none;
  stroke: var(--vt-text-tertiary);
  stroke-width: 1.5;
}
.is-conflict .tl__arrow,
.is-conflict .tl__arrowhead {
  stroke: var(--vt-status-danger);
}
.tl__row {
  display: contents;
}
.tl__name {
  position: sticky;
  left: 0;
  z-index: 4;
  grid-column: 1;
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  padding: 0 calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 0;
  border-right: 1px solid var(--vt-border);
  border-bottom: 1px solid var(--vt-border-subtle);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  text-align: start;
}
.tl__name--group {
  background: var(--vt-surface-2);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.tl__title,
.tl__group-label {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tl__lock {
  flex: none;
  color: var(--vt-text-tertiary);
}
.tl__lane {
  grid-column: 2;
  position: relative;
  border-bottom: 1px solid var(--vt-border-subtle);
  z-index: 2;
  pointer-events: none;
}
.tl__lane--group {
  background: var(--vt-surface-2);
  opacity: 0.6;
}
.tl__item {
  position: absolute;
  top: 50%;
  inset-inline-start: calc(var(--x) * var(--tl-day) + var(--vt-space-1));
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  height: var(--vt-space-6);
  transform: translateY(-50%);
  color: var(--vt-text-on-accent);
  font: var(--vt-type-caption);
  text-decoration: none;
  white-space: nowrap;
  pointer-events: auto;
  touch-action: pan-y;
}
/* The phone and a read-only bar only scroll: a swipe that starts on a bar moves in time (review). */
.tl.is-phone .tl__item,
.tl__item.is-locked {
  touch-action: auto;
  user-select: none;
}
.tl__item.is-bar {
  width: calc(var(--w) * var(--tl-day) - var(--vt-space-2));
  min-width: var(--vt-space-2);
  padding: 0 var(--vt-space-2);
  border-radius: calc(var(--vt-radius-sm) - var(--vt-space-1) / 2);
  background: var(--vt-accent);
  overflow: hidden;
  cursor: grab;
}
.tl__item.is-bar.is-done {
  background: var(--vt-status-success);
}
.tl__item.is-bar.is-locked {
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.tl.is-phone .tl__item.is-bar.is-locked {
  background: var(--vt-accent);
  color: var(--vt-text-on-accent);
}
.tl.is-phone .tl__item.is-bar.is-locked.is-done {
  background: var(--vt-status-success);
}
.tl__item.is-dragging {
  box-shadow: var(--vt-elevation-popover);
  cursor: grabbing;
  z-index: 3;
}
.tl__item:focus-visible {
  outline: 2px solid var(--vt-text-primary);
  outline-offset: 1px;
}
.tl__item.is-context {
  outline: 2px solid var(--vt-accent);
}
.tl__item.is-dot,
.tl__item.is-milestone {
  inset-inline-start: calc(var(--x) * var(--tl-day) + var(--tl-day) / 2 - var(--vt-space-2));
  width: var(--vt-space-4);
  justify-content: center;
  cursor: grab;
}
.tl__item.is-locked.is-dot,
.tl__item.is-locked.is-milestone {
  cursor: pointer;
}
.tl__dot {
  width: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent);
}
.is-done .tl__dot {
  background: var(--vt-status-success);
}
.tl__diamond {
  width: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  transform: rotate(45deg);
  background: var(--vt-app-task);
}
.is-done .tl__diamond {
  background: var(--vt-status-success);
}
.tl__bar-text {
  overflow: hidden;
  text-overflow: ellipsis;
}
.tl__bar-lock {
  flex: none;
}
.tl__handle {
  position: absolute;
  inset-inline-start: calc(var(--vt-space-1) / 2);
  top: calc(var(--vt-space-1) * 1.25);
  bottom: calc(var(--vt-space-1) * 1.25);
  width: var(--vt-space-1);
  border-radius: calc(var(--vt-space-1) / 2);
  background: var(--vt-text-on-accent);
  opacity: 0;
  cursor: ew-resize;
}
.tl__handle--end {
  inset-inline-start: auto;
  inset-inline-end: calc(var(--vt-space-1) / 2);
}
.tl__item:hover .tl__handle,
.tl__item:focus-visible .tl__handle,
.tl__item.is-dragging .tl__handle {
  opacity: 1;
}
.tl__ghost {
  position: absolute;
  top: 50%;
  inset-inline-start: calc(var(--x) * var(--tl-day) + var(--vt-space-1));
  width: calc(var(--w) * var(--tl-day) - var(--vt-space-2));
  height: var(--vt-space-6);
  transform: translateY(-50%);
  border: 1px dashed var(--vt-accent);
  border-radius: calc(var(--vt-radius-sm) - var(--vt-space-1) / 2);
}
.tl__ghost.is-dot,
.tl__ghost.is-milestone {
  inset-inline-start: calc(var(--x) * var(--tl-day) + var(--tl-day) / 2 - var(--vt-space-2));
  width: var(--vt-space-4);
}
.tl__tip {
  position: absolute;
  bottom: calc(100% - var(--vt-space-1));
  inset-inline-start: calc(var(--x) * var(--tl-day));
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-3);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  white-space: nowrap;
  z-index: 4;
}
.tl__aside {
  position: absolute;
  top: 50%;
  /* After the bar as drawn (a one-day bar in the month zoom is wider than its day). */
  inset-inline-start: calc(var(--x) * var(--tl-day) + max(var(--w) * var(--tl-day) - var(--vt-space-2), var(--vt-space-2)) + var(--vt-space-2));
  transform: translateY(-50%);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.tl__item.is-dot + .tl__aside,
.tl__item.is-milestone + .tl__aside {
  inset-inline-start: calc((var(--x) + 0.5) * var(--tl-day) + var(--vt-space-3));
}
.tl__alert {
  position: absolute;
  top: 50%;
  inset-inline-start: calc(var(--x) * var(--tl-day) - var(--vt-space-6));
  display: inline-grid;
  transform: translateY(-50%);
  color: var(--vt-status-danger);
  pointer-events: auto;
}
.tl__tray {
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border-inline-start: 1px solid var(--vt-border);
  background: var(--vt-bg-raised);
  overflow: auto;
}
.tl__tray-head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-primary);
}
.tl__tray-title {
  flex: 1;
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.tl__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tl__tray-item {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  text-decoration: none;
  cursor: grab;
}
.tl__tray-item.is-dragging,
.tl__tray-item:focus-visible {
  border-color: var(--vt-accent);
  background: var(--vt-surface-hover);
}
.tl__grip {
  flex: none;
  color: var(--vt-text-tertiary);
}
.tl__tray-text {
  display: grid;
  min-width: 0;
}
.tl__tray-name {
  font: var(--vt-type-body-s-medium);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tl__tray-note {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tl__loading {
  display: grid;
  gap: var(--vt-space-3);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.tl__skel {
  padding-inline-start: calc(var(--skip) * var(--vt-space-2));
}
.tl__error {
  display: grid;
  justify-items: start;
  gap: calc(var(--vt-space-1) * 1.5);
  padding: var(--vt-space-3);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-status-danger-soft);
}
.tl__error-title {
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-body-s-medium);
}
.tl__error-body {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tl__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}
@media (prefers-reduced-motion: no-preference) {
  .tl__handle {
    transition: opacity var(--vt-motion-fast-duration) var(--vt-motion-fast-easing);
  }
}
</style>
