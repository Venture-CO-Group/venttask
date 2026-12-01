<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { VtButton, VtIcon, VtSegmented } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { addDaysIso } from './dates'
import { barPart, byDay, daysOf, dueDay, moveTo, shift, weekSegments } from './calendar'
import type { BoardTask } from './types'
import { longPress, type TaskMenuBinding } from './useTaskMenu'

/**
 * Calendar view (spec 7.4, Figma 113:4120 / 113:4567): a month or a week by due date; a task with
 * a start date is a bar; drag a task to another day (or move it with the keyboard: arrows with
 * ⌘ / Ctrl); click an empty day to add a task there; tasks without a date wait in the
 * Unscheduled drawer and can be dragged onto a day.
 */
const props = defineProps<{
  tasks: BoardTask[]
  today: string
  locale: string
  weekStart: number
  timeZone?: string
  canEdit: boolean
  /** M6.2: the page's task menu (right-click, long press). */
  menu?: TaskMenuBinding<BoardTask>
  /** M6.2 U3: a task's real link. */
  hrefOf?: (id: string) => string
  /** M6.10 (Figma 153:25888): sub → name; a range bar ends with its assignee's first name. */
  names?: Record<string, string>
}>()
const emit = defineEmits<{ open: [id: string]; update: [id: string, changes: Record<string, unknown>]; create: [day: string, title: string] }>()
const { t } = useI18n()
const noMenu = { onContextmenu: () => undefined, onKeydown: () => undefined }
const pillMenu = (task: BoardTask) => props.menu?.handlers(task) ?? noMenu
const presses = new Map<string, ReturnType<typeof longPress>>()
function press(task: BoardTask) {
  let p = presses.get(task.id)
  if (!p) {
    p = longPress((event) => props.menu?.openFrom(task, event.target as HTMLElement, { x: event.clientX, y: event.clientY }))
    presses.set(task.id, p)
  }
  return p
}
/** U3: a plain click opens the panel; ⌘/Ctrl-, Shift- and middle-click are the browser's (a new tab). */
function onPillClick(event: MouseEvent, task: BoardTask) {
  if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return
  event.preventDefault()
  emit('open', task.id)
}
/** Focus the day's inline field as it appears. */
const vFocus = { mounted: (el: HTMLElement) => el.focus() }

const mode = ref<'month' | 'week'>('month')
const cursor = ref(props.today)
const drawer = ref(false)
const adding = ref<string | null>(null)
const draft = ref('')
const dragging = ref<string | null>(null)
const over = ref<string | null>(null)
const live = ref('')

const days = computed(() => daysOf(mode.value, cursor.value, props.weekStart))
// M6.2 T4: a range is one bar over its days — rounded where it starts and ends, the title where it
// starts and again at the start of each week row it continues into.
function barClass(task: BoardTask, day: string): string | undefined {
  const part = barPart(task, day, props.weekStart, props.timeZone)
  return part ? `is-bar is-bar-${part}` : undefined
}
const barHidesTitle = (task: BoardTask, day: string) => {
  const part = barPart(task, day, props.weekStart, props.timeZone)
  return part === 'middle' || part === 'end'
}
const map = computed(() => byDay(props.tasks, days.value, props.timeZone))
// M6.10 (Figma 153:25888, dev note 3): the month is six week rows; a range is ONE bar over its days
// (wrapping into the next row with a ▸ continuation), a milestone a diamond pill, the rest pills.
const weeks = computed(() => Array.from({ length: days.value.length / 7 }, (_, w) => {
  const week = days.value.slice(w * 7, w * 7 + 7)
  const segments = weekSegments(props.tasks, week, props.timeZone)
  const shownSegs = segments.filter((seg) => seg.lane < LIMIT)
  const more = week.map((_, col) => segments.filter((seg) => seg.lane >= LIMIT && seg.start <= col && col < seg.start + seg.span).length)
  return { week, segments: shownSegs, lanes: Math.min(LIMIT, Math.max(0, ...segments.map((seg) => seg.lane + 1))), more }
}))
const firstName = (sub: string | null | undefined) => (sub ? (props.names?.[sub] ?? '').split(' ')[0] : '') ?? ''
function label(task: BoardTask, ranged: boolean): string {
  const name = ranged ? firstName(task.assignee_sub) : ''
  return name ? t('calendar.withAssignee', { title: task.title, name }) : task.title
}
/** The day under the pointer in a week row (a drop on a bar lands on the day beneath it). */
function dayAt(event: DragEvent, week: string[]): string {
  const row = (event.currentTarget as HTMLElement).getBoundingClientRect()
  const col = Math.min(6, Math.max(0, Math.floor(((event.clientX - row.left) / Math.max(1, row.width)) * 7)))
  return week[document.dir === 'rtl' ? 6 - col : col]!
}
function onWeekDrop(event: DragEvent, week: string[]) {
  over.value = dayAt(event, week)
  onDrop(over.value)
}
const unscheduled = computed(() => props.tasks.filter((task) => dueDay(task, props.timeZone) === null && !task.completed))
const modes = computed(() => [{ value: 'month', label: t('calendar.month') }, { value: 'week', label: t('calendar.week') }])

const fmt = (options: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(props.locale, { ...options, timeZone: 'UTC' })
const at = (iso: string) => new Date(`${iso}T00:00:00Z`)
const title = computed(() =>
  mode.value === 'month'
    ? fmt({ month: 'long', year: 'numeric' }).format(at(cursor.value))
    : fmt({ month: 'short', day: 'numeric', year: 'numeric' }).formatRange(at(days.value[0]!), at(days.value[6]!)),
)
const weekdays = computed(() => days.value.slice(0, 7).map((d) => fmt({ weekday: 'short' }).format(at(d))))
const dayNumber = (iso: string) => (iso.slice(8) === '01' && mode.value === 'month' ? fmt({ month: 'short', day: 'numeric' }).format(at(iso)) : String(Number(iso.slice(8))))
const longDay = (iso: string) => fmt({ weekday: 'long', month: 'long', day: 'numeric' }).format(at(iso))
const outside = (iso: string) => mode.value === 'month' && iso.slice(0, 7) !== cursor.value.slice(0, 7)
const LIMIT = 3
const shown = (day: string) => (mode.value === 'month' ? (map.value[day] ?? []).slice(0, LIMIT) : (map.value[day] ?? []))
const hidden = (day: string) => (mode.value === 'month' ? Math.max(0, (map.value[day] ?? []).length - LIMIT) : 0)

function move(task: BoardTask, day: string) {
  if (!props.canEdit || dueDay(task, props.timeZone) === day) return
  emit('update', task.id, moveTo(task, day, props.timeZone))
  live.value = t('calendar.moved', { title: task.title, day: longDay(day) })
}
// ---- drag and drop (pointer) -------------------------------------------------------------------
function onDragStart(event: DragEvent, task: BoardTask) {
  if (!props.canEdit) return event.preventDefault()
  dragging.value = task.id
  event.dataTransfer?.setData('text/plain', task.id)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}
function onDrop(day: string) {
  const task = props.tasks.find((x) => x.id === dragging.value)
  dragging.value = null
  over.value = null
  if (task) move(task, day)
}
// ---- the same with the keyboard (⌘ / Ctrl + arrows: a day or a week) ---------------------------
async function onKey(event: KeyboardEvent, task: BoardTask) {
  // Enter on the link is its click (onPillClick) — opened once.
  const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[event.key]
  const from = dueDay(task, props.timeZone)
  if (!step || !(event.metaKey || event.ctrlKey) || !from) return
  event.preventDefault()
  const day = addDaysIso(from, step)
  move(task, day)
  if (!days.value.includes(day)) cursor.value = day
  await nextTick()
  document.querySelector<HTMLElement>(`[data-cal-task="${task.id}"]`)?.focus()
}

function startAdding(day: string) {
  if (!props.canEdit) return
  adding.value = day
  draft.value = ''
}
function commit() {
  const value = draft.value.trim()
  if (adding.value && value !== '') emit('create', adding.value, value)
  adding.value = null
}
</script>

<template>
  <section class="cal" :aria-label="t('calendar.label')">
    <header class="cal__bar">
      <h3 class="cal__title" aria-live="polite">{{ title }}</h3>
      <button type="button" class="cal__nav" :aria-label="t(mode === 'month' ? 'calendar.prevMonth' : 'calendar.prevWeek')" @click="cursor = shift(mode, cursor, -1)"><VtIcon name="chevron-right" :size="16" class="cal__back" /></button>
      <button type="button" class="cal__nav" :aria-label="t(mode === 'month' ? 'calendar.nextMonth' : 'calendar.nextWeek')" @click="cursor = shift(mode, cursor, 1)"><VtIcon name="chevron-right" :size="16" /></button>
      <VtButton variant="secondary" size="sm" @click="cursor = today">{{ t('calendar.today') }}</VtButton>
      <span class="cal__spacer" />
      <VtSegmented v-model="mode" :options="modes" :label="t('calendar.mode')" />
      <button type="button" class="cal__drawer-toggle" :aria-expanded="drawer" @click="drawer = !drawer"><VtIcon name="inbox" :size="16" />{{ t('calendar.unscheduled', { count: unscheduled.length }) }}</button>
    </header>

    <div class="cal__body" :class="{ 'has-drawer': drawer }">
      <div class="cal__grid" :class="`cal__grid--${mode}`" role="grid" :aria-label="title">
        <div class="cal__weekdays" role="row">
          <span v-for="(name, i) in weekdays" :key="i" role="columnheader" class="cal__weekday">{{ name }}<template v-if="mode === 'week'"> {{ Number(days[i]!.slice(8)) }}</template></span>
        </div>
        <div v-if="mode === 'month'" class="cal__weeks">
          <div
            v-for="(row, w) in weeks"
            :key="w"
            class="cal__week"
            :style="{ '--lanes': row.lanes }"
            @dragover.prevent="over = dayAt($event, row.week)"
            @dragleave.self="over = null"
            @drop.prevent="onWeekDrop($event, row.week)"
          >
            <div
              v-for="(day, col) in row.week"
              :key="day"
              role="gridcell"
              class="cal__day"
              :class="{ 'is-today': day === today, 'is-outside': outside(day), 'is-over': over === day }"
              :style="{ gridColumn: col + 1 }"
              :aria-label="longDay(day)"
              :data-day="day"
              @click.self="startAdding(day)"
            >
              <span class="cal__num" :aria-current="day === today ? 'date' : undefined" @click="startAdding(day)">{{ dayNumber(day) }}</span>
            </div>
            <a
              v-for="seg in row.segments"
              :key="seg.task.id"
              :href="hrefOf ? hrefOf(seg.task.id) : '#'"
              class="cal__task cal__seg"
              :class="{ 'is-done': seg.task.completed, 'is-dragging': dragging === seg.task.id, 'is-milestone': seg.task.type === 'milestone', 'is-range': seg.span > 1 || seg.continues || seg.carries, 'is-cont': seg.continues, 'is-carry': seg.carries, 'is-context': menu?.isContext(seg.task.id) }"
              :style="{ gridColumn: `${seg.start + 1} / span ${seg.span}`, gridRow: seg.lane + 2 }"
              :draggable="canEdit ? 'true' : 'false'"
              :data-cal-task="seg.task.id"
              :data-from="row.week[seg.start]"
              data-testid="task-link"
              :aria-keyshortcuts="canEdit ? 'Meta+ArrowLeft Meta+ArrowRight Control+ArrowLeft Control+ArrowRight' : undefined"
              @dragstart="onDragStart($event, seg.task)"
              @dragend="dragging = null; over = null"
              @click="onPillClick($event, seg.task)"
              @click.capture="press(seg.task).onClickCapture($event)"
              @keydown="pillMenu(seg.task).onKeydown($event); onKey($event, seg.task)"
              @contextmenu="pillMenu(seg.task).onContextmenu($event)"
              @pointerdown="press(seg.task).onPointerdown($event)"
              @pointermove="press(seg.task).onPointermove($event)"
              @pointerup="press(seg.task).onPointerup()"
              @pointercancel="press(seg.task).onPointercancel()"
            ><VtIcon v-if="seg.continues" name="chevron-right" :size="12" class="cal__contmark" /><span v-if="seg.task.type === 'milestone'" class="cal__diamond" aria-hidden="true" /><span class="cal__label">{{ label(seg.task, seg.span > 1 || seg.continues || seg.carries) }}</span></a>
            <template v-for="(day, col) in row.week" :key="`x-${day}`">
              <button v-if="row.more[col]! > 0" type="button" class="cal__more" :style="{ gridColumn: col + 1, gridRow: row.lanes + 2 }" @click="mode = 'week'; cursor = day">{{ t('calendar.more', { count: row.more[col]! }) }}</button>
              <input
                v-else-if="adding === day"
                v-model="draft"
                v-focus
                class="cal__input"
                :style="{ gridColumn: col + 1, gridRow: row.lanes + 2 }"
                type="text"
                :placeholder="t('calendar.newTask')"
                :aria-label="t('calendar.newTaskOn', { day: longDay(day) })"
                @keydown.enter.prevent="commit"
                @keydown.esc.stop.prevent="adding = null"
                @blur="commit"
              />
            </template>
          </div>
        </div>
        <div v-else class="cal__days">
          <div
            v-for="day in days"
            :key="day"
            role="gridcell"
            class="cal__day"
            :class="{ 'is-today': day === today, 'is-outside': outside(day), 'is-over': over === day }"
            :aria-label="longDay(day)"
            :data-day="day"
            @dragover.prevent="over = day"
            @dragleave="over === day && (over = null)"
            @drop.prevent="onDrop(day)"
            @click.self="startAdding(day)"
          >
            <a
              v-for="task in shown(day)"
              :key="task.id"
              :href="hrefOf ? hrefOf(task.id) : '#'"
              class="cal__task"
              :class="[{ 'is-done': task.completed, 'is-dragging': dragging === task.id, 'is-milestone': task.type === 'milestone', 'is-context': menu?.isContext(task.id) }, barClass(task, day)]"
              :draggable="canEdit ? 'true' : 'false'"
              :data-cal-task="task.id"
              data-testid="task-link"
              :aria-keyshortcuts="canEdit ? 'Meta+ArrowLeft Meta+ArrowRight Control+ArrowLeft Control+ArrowRight' : undefined"
              @dragstart="onDragStart($event, task)"
              @dragend="dragging = null; over = null"
              @click="onPillClick($event, task)"
              @click.capture="press(task).onClickCapture($event)"
              @keydown="pillMenu(task).onKeydown($event); onKey($event, task)"
              @contextmenu="pillMenu(task).onContextmenu($event)"
              @pointerdown="press(task).onPointerdown($event)"
              @pointermove="press(task).onPointermove($event)"
              @pointerup="press(task).onPointerup()"
              @pointercancel="press(task).onPointercancel()"
            ><span v-if="task.type === 'milestone'" class="cal__diamond" aria-hidden="true" /><span :class="{ 'cal__cont': barHidesTitle(task, day) }">{{ task.title }}</span></a>
            <button v-if="hidden(day) > 0" type="button" class="cal__more" @click="mode = 'week'; cursor = day">{{ t('calendar.more', { count: hidden(day) }) }}</button>
            <input
              v-if="adding === day"
              v-model="draft"
              v-focus
              class="cal__input"
              type="text"
              :placeholder="t('calendar.newTask')"
              :aria-label="t('calendar.newTaskOn', { day: longDay(day) })"
              @keydown.enter.prevent="commit"
              @keydown.esc.stop.prevent="adding = null"
              @blur="commit"
            />
          </div>
        </div>
      </div>

      <aside v-if="drawer" class="cal__drawer" :aria-label="t('calendar.unscheduledTitle')">
        <header class="cal__drawer-head">
          <h4 class="cal__drawer-title">{{ t('calendar.unscheduledTitle') }}</h4>
          <button type="button" class="cal__nav" :aria-label="t('shell.dismiss')" @click="drawer = false"><VtIcon name="x" :size="14" /></button>
        </header>
        <p class="cal__hint">{{ t('calendar.unscheduledHint') }}</p>
        <a
          v-for="task in unscheduled"
          :key="task.id"
          :href="hrefOf ? hrefOf(task.id) : '#'"
          class="cal__task cal__task--loose"
          :draggable="canEdit ? 'true' : 'false'"
          data-testid="task-link"
          @dragstart="onDragStart($event, task)"
          @dragend="dragging = null; over = null"
          @click="onPillClick($event, task)"
          @keydown="pillMenu(task).onKeydown($event)"
          @contextmenu="pillMenu(task).onContextmenu($event)"
        >{{ task.title }}</a>
        <p v-if="unscheduled.length === 0" class="cal__hint">{{ t('calendar.unscheduledNone') }}</p>
      </aside>
    </div>
    <p class="cal__sr" aria-live="polite">{{ live }}</p>
  </section>
</template>

<style scoped>
.cal {
  display: grid;
  gap: var(--vt-space-3);
}
.cal__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.cal__title {
  margin: 0;
  font: var(--vt-type-heading-h3);
}
.cal__spacer {
  flex: 1;
}
.cal__nav,
.cal__drawer-toggle {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.cal__back {
  transform: rotate(180deg);
}
.cal__body {
  display: grid;
  gap: var(--vt-space-3);
}
.cal__body.has-drawer {
  grid-template-columns: minmax(0, 1fr) calc(var(--vt-space-14) * 4.5);
}
.cal__grid {
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.cal__weekdays,
.cal__days,
.cal__week {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
}
/* M6.10 (Figma 153:25888): a week row — the days are its background, the bars lie over them in lanes;
   the last track holds "+n more" or the day's new-task field. */
.cal__week {
  /* the first track is the day number's (the day cells span every track behind the bars) */
  grid-template-rows: var(--vt-space-8) repeat(var(--lanes, 0), auto) minmax(var(--vt-space-6), 1fr);
  row-gap: var(--vt-space-1);
  min-height: calc(var(--vt-space-14) * 1.75);
  padding-bottom: var(--vt-space-1);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.cal__week:last-child {
  border-bottom: 0;
}
.cal__week > .cal__day {
  grid-row: 1 / -1;
  min-height: 0;
  border-bottom: 0;
}
.cal__week > .cal__day:nth-child(7) {
  border-right: 0;
}
.cal__seg,
.cal__week > .cal__more,
.cal__week > .cal__input {
  z-index: 1;
  min-width: 0;
  margin: 0 var(--vt-space-1);
}
.cal__seg {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  height: var(--vt-space-6);
  box-sizing: border-box;
  padding: 0 var(--vt-space-2);
  border-radius: calc(var(--vt-radius-sm) - var(--vt-space-1) / 2);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  font-weight: var(--vt-weight-medium);
}
.cal__label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.cal__seg.is-range {
  padding: 0 calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-accent);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.cal__seg.is-cont {
  margin-left: 0;
  border-left: 0;
  border-top-left-radius: 0;
  border-bottom-left-radius: 0;
}
.cal__seg.is-carry {
  margin-right: 0;
  border-right: 0;
  border-top-right-radius: 0;
  border-bottom-right-radius: 0;
}
.cal__contmark {
  flex: none;
  color: var(--vt-accent);
}
.cal__seg.is-milestone {
  border: 0;
  background: var(--vt-status-warning-soft);
  color: var(--vt-text-primary);
}
.cal__seg .cal__diamond {
  flex: none;
  margin-right: 0;
}
.cal__weekday {
  padding: var(--vt-space-2) var(--vt-space-3);
  border-bottom: 1px solid var(--vt-border-subtle);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.cal__day {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-width: 0;
  min-height: calc(var(--vt-space-14) * 1.75);
  padding: var(--vt-space-2);
  border-right: 1px solid var(--vt-border-subtle);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.cal__grid--week .cal__day {
  min-height: calc(var(--vt-space-14) * 7);
}
.cal__day:nth-child(7n) {
  border-right: 0;
}
.cal__day.is-outside .cal__num {
  color: var(--vt-text-secondary);
}
.cal__day.is-today {
  background: var(--vt-accent-soft);
}
.cal__day.is-over {
  outline: 1px dashed var(--vt-accent);
  outline-offset: -2px;
}
.cal__num {
  align-self: flex-start;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  cursor: default;
}
.cal__num[aria-current='date'] {
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent);
  color: var(--vt-text-on-accent);
}
.cal__task {
  display: block;
  overflow: hidden;
  text-decoration: none;
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-3);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
.cal__task.is-context {
  outline: 2px solid var(--vt-accent);
  outline-offset: -2px;
}
.cal__grid--week .cal__task,
.cal__task--loose {
  padding: var(--vt-space-2);
  white-space: normal;
}
.cal__task.is-bar {
  background: var(--vt-accent-soft);
}
.cal__task.is-bar-start {
  border-radius: var(--vt-radius-sm) 0 0 var(--vt-radius-sm);
  box-shadow: inset 2px 0 0 var(--vt-accent);
}
.cal__task.is-bar-middle {
  border-radius: 0;
}
.cal__task.is-bar-end {
  border-radius: 0 var(--vt-radius-sm) var(--vt-radius-sm) 0;
}
/* A continuation keeps its height (and its accessible name) but shows no repeated title. */
.cal__cont {
  opacity: 0;
}
.cal__diamond {
  display: inline-block;
  width: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  margin-right: var(--vt-space-1);
  box-sizing: border-box;
  border: 1.5px solid var(--vt-status-warning);
  border-radius: 1px;
  transform: rotate(45deg);
}
.cal__task.is-done .cal__diamond {
  background: var(--vt-status-warning);
}
.cal__task.is-milestone {
  font-weight: var(--vt-weight-medium);
}
.cal__task.is-done {
  color: var(--vt-text-secondary);
  text-decoration: line-through;
}
.cal__task.is-dragging {
  opacity: 0.4;
}
.cal__more {
  padding: 0 var(--vt-space-2);
  border: 0;
  background: none;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-align: left;
  cursor: pointer;
}
.cal__input {
  min-width: 0;
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
}
.cal__drawer {
  display: grid;
  align-content: start;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.cal__drawer-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.cal__drawer-title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.cal__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cal__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
@media (max-width: 767.98px) {
  .cal__body.has-drawer {
    grid-template-columns: minmax(0, 1fr);
  }
  .cal__day {
    min-height: calc(var(--vt-space-14) * 1.25);
    padding: var(--vt-space-1);
  }
  .cal__grid--week .cal__days,
  .cal__grid--week .cal__weekdays {
    grid-template-columns: minmax(0, 1fr);
  }
  .cal__grid--week .cal__weekdays {
    display: none;
  }
  .cal__grid--week .cal__day {
    min-height: 0;
    border-right: 0;
  }
  .cal__grid--week .cal__day::before {
    content: attr(aria-label);
    color: var(--vt-text-secondary);
    font: var(--vt-type-overline);
    text-transform: uppercase;
  }
}
</style>
