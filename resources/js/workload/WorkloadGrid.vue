<script setup lang="ts">
import ViewLoadError from '@/components/ViewLoadError.vue'
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { VtAvatar, VtButton, VtChip, VtEmptyState, VtIcon, VtInput, VtMenu, VtPopover, VtProgressBar, VtSkeleton, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { shortDate } from '@/project/dates'
import { handOverAssignee } from '@/project/assignees'
import { workloadApi, type WorkloadCell, type WorkloadData, type WorkloadPerson, type WorkloadTask } from './api'
import { barOf, cellLevelOf, daysBetween, dueDay, hours, recompute, shiftChanges, topTasks, weekLabel, type Mode } from './workload'

/**
 * M6.3 N8 — the Workload (Figma 141:21436 + dev notes): people × weeks. Hours (estimates) or task
 * count; capacity less out-of-office; ≤ 80 % accent, ≤ 100 % warning, above it danger — the
 * number always printed. Hover / focus a cell: the tasks in a tooltip; click: the side list,
 * whose tasks drag to another week (reschedule) or person (hand over) — task PATCH with If-Match,
 * optimistic, back with an error toast if refused, Undo after. Keyboard: ←/→ by week, ↑/↓ by
 * person, Enter opens the list; each task's menu moves it without dragging.
 */
const props = defineProps<{
  slug: string
  /** One project's Workload; null: the workspace's (all projects the viewer sees). */
  projectId: string | null
  me: string
  locale: string
  timeZone: string
}>()

const WEEKS = 12
const { t } = useI18n()
const { toast } = useToast()
const api = computed(() => workloadApi(props.slug))

const data = ref<WorkloadData | null>(null)
const failed = ref(false)
const mode = ref<Mode>('count')
const taskMap = computed(() => new Map((data.value?.tasks ?? []).map((task) => [task.id, task])))

async function load() {
  failed.value = false
  try {
    const { data: answer } = await api.value.load({ project: props.projectId, weeks: WEEKS })
    data.value = answer
    mode.value = answer.default_mode
  } catch {
    failed.value = true
    toast({ variant: 'error', title: t('workload.loadFailed') })
  }
}
onMounted(load)
watch(() => props.projectId, () => {
  selected.value = null
  void load()
})

const maxCount = computed(() => Math.max(1, ...(data.value?.people ?? []).flatMap((p) => p.cells.map((c) => c.count))))
const weekNames = computed(() => (data.value?.weeks ?? []).map((w) => weekLabel(w.start, w.end, props.locale)))
const personName = (p: WorkloadPerson) => (p.guest ? t('workload.guestName', { name: p.name }) : p.name)

// M6.13 (H54 (3)): in task-count mode the person's weekly task limit, when set, gives the same signal as hours.
function cellLevel(cell: WorkloadCell, person: WorkloadPerson) {
  return cellLevelOf(cell, mode.value, person.task_limit ?? null)
}
function cellText(cell: WorkloadCell, person: WorkloadPerson): string {
  if (mode.value === 'hours') return t('workload.cell.hours', { load: hours(cell.minutes, props.locale), capacity: hours(cell.capacity_minutes, props.locale) })
  return person.task_limit ? t('workload.cell.countOf', { count: cell.count, limit: person.task_limit }) : t('workload.cell.count', { count: cell.count })
}
function cellLabel(person: WorkloadPerson, week: number, cell: WorkloadCell): string {
  const base = { name: personName(person), week: weekNames.value[week] ?? '' }
  if (cell.away === 'full') return t('workload.cell.ariaAway', base)
  const state = t(`workload.level.${cellLevel(cell, person)}`)
  return t('workload.cell.aria', { ...base, value: cellText(cell, person), state })
}
const tone = (cell: WorkloadCell, person: WorkloadPerson) => ({ ok: 'accent', warn: 'warning', over: 'danger' })[cellLevel(cell, person)] as 'accent' | 'warning' | 'danger'

// ---- tooltip (hover / focus) --------------------------------------------------------------------
const grid = ref<HTMLElement>()
const tip = reactive<{ open: boolean; person: number; week: number; x: number; y: number }>({ open: false, person: 0, week: 0, x: 0, y: 0 })
const tipCell = computed(() => data.value?.people[tip.person]?.cells[tip.week] ?? null)
const tipTop = computed(() => (tipCell.value ? topTasks(tipCell.value, taskMap.value) : null))
function showTip(event: Event, person: number, week: number) {
  const target = event.currentTarget as HTMLElement
  const box = grid.value?.getBoundingClientRect()
  const rect = target.getBoundingClientRect()
  if (!box) return
  Object.assign(tip, { open: true, person, week, x: rect.left - box.left + (grid.value?.scrollLeft ?? 0), y: rect.bottom - box.top + 4 })
}
const hideTip = () => (tip.open = false)
const tipId = computed(() => `wl-tip-${props.projectId ?? 'ws'}`)

// ---- keyboard: ←/→ by week, ↑/↓ by person ---------------------------------------------------------
function cellRef(person: number, week: number): HTMLElement | null {
  return grid.value?.querySelector<HTMLElement>(`[data-cell="${person}:${week}"]`) ?? null
}
function onCellKey(event: KeyboardEvent, person: number, week: number) {
  const moves: Record<string, [number, number]> = { ArrowLeft: [0, -1], ArrowRight: [0, 1], ArrowUp: [-1, 0], ArrowDown: [1, 0] }
  const move = moves[event.key]
  if (!move) return
  event.preventDefault()
  const next = cellRef(person + move[0], week + move[1])
  if (next) {
    next.focus()
    next.scrollIntoView({ block: 'nearest', inline: 'nearest' })
  }
}

// ---- side list ------------------------------------------------------------------------------------
const selected = ref<{ sub: string; week: number } | null>(null)
const selectedPerson = computed(() => data.value?.people.find((p) => p.sub === selected.value?.sub) ?? null)
const selectedTasks = computed(() => {
  const cell = selectedPerson.value?.cells[selected.value?.week ?? -1]
  return (cell?.tasks ?? []).map((id) => taskMap.value.get(id)).filter((x): x is WorkloadTask => !!x)
})
function openCell(person: WorkloadPerson, week: number) {
  selected.value = { sub: person.sub, week }
  hideTip()
}
const taskDates = (task: WorkloadTask) => {
  const due = dueDay(task, props.timeZone)
  if (!due) return ''
  return task.start_on && task.start_on < due
    ? t('workload.side.range', { start: shortDate(task.start_on, props.locale), due: shortDate(due, props.locale) })
    : shortDate(due, props.locale)
}
const taskHref = (task: WorkloadTask) => (task.project_id ? `/w/${props.slug}/p/${task.project_id}?task=${task.id}` : `/w/${props.slug}?task=${task.id}`)
function menuOf(task: WorkloadTask): VtMenuItem[] {
  // M7.2a: the side list is one person's (the selected row) — they hand over to someone not on the task.
  const on = listOf(task)
  const people = (data.value?.people ?? []).filter((p) => p.sub !== selected.value?.sub && !on.includes(p.sub) && !p.guest)
  return [
    { key: 'week:-1', label: t('workload.side.earlier') },
    { key: 'week:1', label: t('workload.side.later') },
    ...people.map((p) => ({ key: `to:${p.sub}`, label: t('workload.side.handTo', { name: p.name }) })),
  ]
}
function onMenu(task: WorkloadTask, key: string) {
  if (key.startsWith('week:')) void move(task, { weeks: Number(key.slice(5)) })
  else if (key.startsWith('to:') && selected.value) void move(task, { from: selected.value.sub, to: key.slice(3) })
}

// ---- drag a task from the side list onto a cell ---------------------------------------------------
// Its own type: a link inside the row would otherwise hand over its URL as the dragged text.
const DRAG_TYPE = 'application/x-venttask-task'
const dragging = ref<string | null>(null)
const dropAt = ref<string | null>(null)
function onDragStart(event: DragEvent, task: WorkloadTask) {
  dragging.value = task.id
  event.dataTransfer?.setData(DRAG_TYPE, task.id)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}
function onDrop(event: DragEvent, person: WorkloadPerson, week: number) {
  dropAt.value = null
  const id = event.dataTransfer?.getData(DRAG_TYPE) || dragging.value
  dragging.value = null
  const task = id ? taskMap.value.get(id) : undefined
  if (!task || !selected.value) return
  const weeks = week - selected.value.week
  // M7.2a: the row it came from decides — its own row (any assignee's) is only a new week.
  void move(task, { weeks, from: selected.value.sub, to: person.sub })
}

/** The task's assignees as Workload knows them (only the people it shows). */
const listOf = (task: WorkloadTask): string[] => (task.assignees?.length ? task.assignees : task.assignee_sub ? [task.assignee_sub] : [])

/**
 * Reschedule (whole weeks) and / or hand over: shown at once, then written with If-Match (rule 7);
 * refused — back where it was, with the reason; done — an Undo.
 *
 * M7.2a (ADR-0027): a hand-over moves the task from one person's row (`from`) to another's (`to`):
 * the full list is read (Workload knows only the people it shows), `to` takes `from`'s place, the
 * others stay — PUT …/assignees, then the dates with the version that gave. A move within the same
 * row is only a new week: the assignees are never written. `list` (Undo) puts a whole list back.
 */
async function move(task: WorkloadTask, how: { weeks?: number; from?: string; to?: string; list?: string[] }, undo = true): Promise<void> {
  const handover = how.list !== undefined || (!!how.from && !!how.to && how.from !== how.to)
  if (!data.value || !task.can_edit || (!how.weeks && !handover)) return
  const dates = how.weeks ? shiftChanges(task, how.weeks) : {}
  const before = { ...task }
  const index = data.value.tasks.findIndex((x) => x.id === task.id)
  if (index < 0) return
  const shown = data.value.people.map((p) => p.sub)
  const local = how.list ? how.list.filter((s) => shown.includes(s)) : handover ? handOverAssignee(listOf(task), how.from!, how.to!) : listOf(task)
  data.value.tasks[index] = { ...task, ...(dates as Partial<WorkloadTask>), ...(handover ? { assignees: local, assignee_sub: local[0] ?? task.assignee_sub } : {}) }
  recompute(data.value, props.timeZone)
  if (selected.value && how.weeks) selected.value = { ...selected.value }
  let previous: string[] | null = null
  let listSaved = false
  try {
    let version = task.version
    let saved: string[] | null = null
    if (handover) {
      const { data: full } = await api.value.getTask(task.id)
      // Someone changed it since Workload read it: the same answer as a 409 (rule 7).
      if (full.version !== task.version) throw new HttpError(409, 'version_conflict', { current: full })
      previous = full.assignees ?? (full.assignee_sub ? [full.assignee_sub] : [])
      const next = how.list ?? handOverAssignee(previous, how.from!, how.to!)
      const { data: put } = await api.value.setAssignees(task.id, version, next)
      listSaved = true
      version = put.version
      saved = put.assignees ?? next
    }
    if (how.weeks) version = (await api.value.updateTask(task.id, version, dates)).data.version
    const at = data.value.tasks.findIndex((x) => x.id === task.id)
    if (at >= 0) {
      const list = saved?.filter((s) => shown.includes(s))
      data.value.tasks[at] = { ...data.value.tasks[at]!, version, ...(list ? { assignees: list, assignee_sub: saved![0] ?? data.value.tasks[at]!.assignee_sub } : {}) }
      recompute(data.value, props.timeZone)
    }
    const who = how.to && handover ? data.value.people.find((p) => p.sub === how.to)?.name ?? '' : ''
    const message = who && how.weeks ? t('workload.moved.both', { title: task.title, name: who }) : who ? t('workload.moved.person', { title: task.title, name: who }) : t('workload.moved.week', { title: task.title })
    if (undo) {
      const back = previous
      toast({ variant: 'undo', duration: 8000, title: message, action: { label: t('actions.undo'), onAction: () => void moveBack(task.id, before, back) } })
    }
  } catch (error) {
    const at = data.value.tasks.findIndex((x) => x.id === task.id)
    if (at >= 0) data.value.tasks[at] = before
    recompute(data.value, props.timeZone)
    const conflict = error instanceof HttpError && error.status === 409
    toast({ variant: conflict ? 'info' : 'error', title: conflict ? t('project.toast.conflict') : t('toast.saveFailed') })
    // A conflict, or the list saved but the dates refused: read the truth again.
    if (conflict || listSaved) void load()
  }
}
/** Undo: the dates it had, and — after a hand-over — the whole list it had (never just a primary). */
async function moveBack(id: string, before: WorkloadTask, list: string[] | null) {
  const now = taskMap.value.get(id)
  if (!now) return
  const weeks = before.due_on && now.due_on ? Math.round(daysBetween(now.due_on, before.due_on) / 7) : before.due_at && now.due_at ? Math.round((Date.parse(before.due_at) - Date.parse(now.due_at)) / (7 * 86_400_000)) : 0
  await move(now, { weeks: weeks || undefined, ...(list ? { list } : {}) }, false)
}

// ---- capacity -------------------------------------------------------------------------------------
const capacityOpen = ref<string | null>(null)
const capacityDraft = ref('')
/** M6.13 (H54 (3)): the weekly task limit; empty — no limit, no signal. */
const limitDraft = ref('')
const daysDraft = ref<number[]>([])
// ISO weekdays in order, named in the person's language (30 Nov 2026 is a Monday).
const weekdayNames = computed(() => [1, 2, 3, 4, 5, 6, 7].map((day) => ({
  day,
  short: new Intl.DateTimeFormat(props.locale, { weekday: 'narrow', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 10, 29 + day))),
  long: new Intl.DateTimeFormat(props.locale, { weekday: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 10, 29 + day))),
})))
function toggleDay(day: number) {
  daysDraft.value = daysDraft.value.includes(day) ? daysDraft.value.filter((d) => d !== day) : [...daysDraft.value, day].sort()
}
const canEditCapacity = (person: WorkloadPerson) => data.value?.capacity_edit === 'all' || (data.value?.capacity_edit === 'self' && person.sub === props.me)
function openCapacity(person: WorkloadPerson, open: boolean) {
  capacityOpen.value = open ? person.sub : null
  capacityDraft.value = String(person.hours_per_week)
  limitDraft.value = person.task_limit ? String(person.task_limit) : ''
  daysDraft.value = [...(person.working_days ?? [1, 2, 3, 4, 5])]
}
async function saveCapacity(person: WorkloadPerson) {
  const value = Number(capacityDraft.value)
  if (!Number.isInteger(value) || value < 0 || value > 168) {
    toast({ variant: 'error', title: t('workload.capacity.invalid') })
    return
  }
  if (daysDraft.value.length === 0) {
    toast({ variant: 'error', title: t('workload.capacity.noDays') })
    return
  }
  const limitText = limitDraft.value.trim()
  const limit = limitText === '' ? null : Number(limitText)
  if (limit !== null && (!Number.isInteger(limit) || limit < 1 || limit > 999)) {
    toast({ variant: 'error', title: t('workload.capacity.limitInvalid') })
    return
  }
  const beforeLimit = person.task_limit ?? null
  person.task_limit = limit
  const days = [...daysDraft.value]
  const daysChanged = days.join() !== (person.working_days ?? [1, 2, 3, 4, 5]).join()
  const beforeDays = person.working_days
  person.working_days = days
  const before = person.hours_per_week
  const ratio = before > 0 ? value / before : null
  capacityOpen.value = null
  person.hours_per_week = value
  const cells = person.cells.map((c) => c.capacity_minutes)
  // Shown at once: every week scales with the new hours (absences stay subtracted).
  if (ratio !== null) person.cells.forEach((c) => (c.capacity_minutes = Math.round(c.capacity_minutes * ratio)))
  try {
    await api.value.setCapacity(person.sub, value, days, limit)
    // Other working days move load and capacity between weeks: the server recounts them.
    if (ratio === null || daysChanged) void load()
    toast({ variant: 'success', title: t('workload.capacity.saved', { name: person.name, hours: value }) })
  } catch {
    person.hours_per_week = before
    person.working_days = beforeDays
    person.task_limit = beforeLimit
    person.cells.forEach((c, i) => (c.capacity_minutes = cells[i] ?? c.capacity_minutes))
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const capacityNote = computed(() => t('workload.capacityNote', { hours: data.value?.default_hours ?? 40 }))
const empty = computed(() => (data.value?.people.length ?? 0) === 0)
const noEstimates = computed(() => mode.value === 'hours' && !(data.value?.tasks ?? []).some((task) => (task.estimate_minutes ?? 0) > 0))

// Focus the side list's heading when it opens (keyboard users land in it).
const sideHeading = ref<HTMLElement>()
watch(() => selected.value?.sub + ':' + selected.value?.week, async () => {
  await nextTick()
  if (selected.value) sideHeading.value?.focus()
})
</script>

<template>
  <section class="wl-wrap" :aria-label="t('workload.title')" data-testid="workload">
    <div v-if="!data && !failed" class="wl wl--loading" aria-busy="true">
      <VtSkeleton v-for="i in 4" :key="i" shape="rect" class="wl__skeleton" />
    </div>
    <ViewLoadError v-else-if="failed" @retry="load" />
    <template v-else-if="data">
      <div class="wl">
        <div class="wl__bar">
          <VtChip :selected="mode === 'hours'" data-testid="workload-hours" @update:selected="(on: boolean) => on && (mode = 'hours')">{{ t('workload.mode.hours') }}</VtChip>
          <VtChip :selected="mode === 'count'" data-testid="workload-count" @update:selected="(on: boolean) => on && (mode = 'count')">{{ t('workload.mode.count') }}</VtChip>
          <span class="wl__spacer" />
          <span class="wl__note">{{ capacityNote }}</span>
        </div>

        <VtEmptyState v-if="empty" icon="users" :title="t('workload.empty.title')" :text="t('workload.empty.body')" />
        <!-- Figma 154:26060: hours mode with no estimate on any task — offer the task count instead. -->
        <div v-else-if="noEstimates" class="wl-noest" data-testid="workload-no-estimates">
          <VtIcon name="gauge" :size="24" class="wl-noest__icon" />
          <p class="wl-noest__title">{{ t('workload.noEstimates.title') }}</p>
          <p class="wl-noest__body">{{ t('workload.noEstimates.body') }}</p>
          <VtButton variant="secondary" size="sm" @click="mode = 'count'">{{ t('workload.noEstimates.action') }}</VtButton>
        </div>
        <div v-else ref="grid" class="wl__scroll" @scroll="hideTip">
          <table class="wl__table">
            <caption class="sr">{{ t('workload.caption') }}</caption>
            <thead>
              <tr>
                <th scope="col" class="wl__person wl__head">{{ t('workload.person') }}</th>
                <th v-for="(name, w) in weekNames" :key="w" scope="col" class="wl__head">{{ name }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(person, p) in data.people" :key="person.sub" class="wl__row" :data-sub="person.sub">
                <th scope="row" class="wl__person">
                  <span class="wl__who">
                    <VtAvatar :name="person.name" size="sm" alt="" />
                    <VtPopover
                      v-if="canEditCapacity(person)"
                      :open="capacityOpen === person.sub"
                      :label="t('workload.capacity.title', { name: person.name })"
                      @update:open="(v: boolean) => openCapacity(person, v)"
                    >
                      <template #trigger>
                        <span class="wl__name wl__name--edit" :title="t('workload.capacity.title', { name: person.name })">{{ personName(person) }}</span>
                      </template>
                      <form class="wl__capacity" @submit.prevent="saveCapacity(person)">
                        <p class="wl__capacity-head">
                          <VtAvatar :name="person.name" size="sm" alt="" />
                          <span>{{ t('workload.capacity.header', { name: person.name }) }}</span>
                        </p>
                        <label class="wl__capacity-label">
                          <span>{{ t('workload.capacity.label') }}</span>
                          <VtInput v-model="capacityDraft" type="number" min="0" max="168" step="1" data-testid="capacity-input" />
                        </label>
                        <fieldset class="wl__capacity-days">
                          <legend class="wl__capacity-label">{{ t('workload.capacity.days') }}</legend>
                          <div class="wl__days">
                            <VtChip
                              v-for="d in weekdayNames"
                              :key="d.day"
                              :selected="daysDraft.includes(d.day)"
                              :aria-label="d.long"
                              :title="d.long"
                              :data-testid="`capacity-day-${d.day}`"
                              @update:selected="toggleDay(d.day)"
                            >{{ d.short }}</VtChip>
                          </div>
                        </fieldset>
                        <label class="wl__capacity-label">
                          <span>{{ t('workload.capacity.limitLabel') }}</span>
                          <VtInput v-model="limitDraft" type="number" min="1" max="999" step="1" :placeholder="t('workload.capacity.limitNone')" data-testid="capacity-limit" />
                        </label>
                        <p class="wl__capacity-hint">{{ t('workload.capacity.hint') }}</p>
                        <p class="wl__capacity-hint">{{ t('workload.capacity.limitHint') }}</p>
                        <div class="wl__capacity-actions">
                          <VtButton type="button" variant="ghost" size="sm" @click="capacityOpen = null">{{ t('actions.cancel') }}</VtButton>
                          <VtButton type="submit" size="sm" data-testid="capacity-save">{{ t('project.save') }}</VtButton>
                        </div>
                      </form>
                    </VtPopover>
                    <span v-else class="wl__name">{{ personName(person) }}</span>
                  </span>
                </th>
                <td
                  v-for="(cell, w) in person.cells"
                  :key="w"
                  class="wl__cell"
                  :class="{ 'is-drop': dropAt === `${p}:${w}`, 'is-selected': selected?.sub === person.sub && selected?.week === w }"
                  @dragover.prevent="dragging && (dropAt = `${p}:${w}`)"
                  @dragleave="dropAt === `${p}:${w}` && (dropAt = null)"
                  @drop.prevent="onDrop($event, person, w)"
                >
                  <button
                    type="button"
                    class="wl__hit"
                    :data-cell="`${p}:${w}`"
                    :data-level="cell.away === 'full' ? 'away' : cellLevel(cell, person)"
                    :aria-label="cellLabel(person, w, cell)"
                    :aria-describedby="tip.open && tip.person === p && tip.week === w ? tipId : undefined"
                    @pointerenter="showTip($event, p, w)"
                    @pointerleave="hideTip"
                    @focus="showTip($event, p, w)"
                    @blur="hideTip"
                    @keydown="onCellKey($event, p, w)"
                    @click="openCell(person, w)"
                  >
                    <span v-if="cell.away === 'full'" class="wl__away"><VtIcon name="calendar" :size="12" />{{ t('workload.away') }}</span>
                    <template v-else>
                      <VtProgressBar class="wl__meter" aria-hidden="true" :label="cellLabel(person, w, cell)" :value="barOf(cell, mode, maxCount, person.task_limit ?? null).value" :max="barOf(cell, mode, maxCount, person.task_limit ?? null).max" :tone="tone(cell, person)" />
                      <span class="wl__value" :class="{ 'is-over': cellLevel(cell, person) === 'over' }">
                        {{ cellText(cell, person) }}
                        <VtIcon v-if="cell.away === 'partial'" name="calendar" :size="12" class="wl__partial" :title="t('workload.partlyAway')" />
                      </span>
                    </template>
                  </button>
                </td>
              </tr>
            </tbody>
          </table>

          <div v-if="tip.open && tipCell && tipTop" :id="tipId" class="wl__tip" role="tooltip" :style="{ left: `${tip.x}px`, top: `${tip.y}px` }">
            <p class="wl__tip-head">
              {{ mode === 'hours'
                ? t('workload.tooltip.head', { name: data.people[tip.person]?.name ?? '', week: weekNames[tip.week] ?? '', load: hours(tipCell.minutes, locale), capacity: hours(tipCell.capacity_minutes, locale) })
                : t('workload.tooltip.headCount', { name: data.people[tip.person]?.name ?? '', week: weekNames[tip.week] ?? '', count: tipCell.count }) }}
            </p>
            <p v-if="tipCell.count === 0" class="wl__tip-line">{{ t('workload.tooltip.none') }}</p>
            <p v-for="task in tipTop.shown" :key="task.id" class="wl__tip-line">
              {{ task.estimate_minutes === null ? task.title : t('workload.tooltip.task', { title: task.title, hours: hours(task.estimate_minutes, locale) }) }}
            </p>
            <p v-if="tipTop.more > 0" class="wl__tip-line">{{ t('workload.tooltip.more', { count: tipTop.more, hours: hours(tipTop.moreMinutes, locale) }) }}</p>
          </div>
        </div>
      </div>

      <aside v-if="selected && selectedPerson" class="wl-side" :aria-labelledby="`wl-side-${projectId ?? 'ws'}`" data-testid="workload-side">
        <header class="wl-side__head">
          <h3 :id="`wl-side-${projectId ?? 'ws'}`" ref="sideHeading" class="wl-side__title" tabindex="-1">
            {{ t('workload.side.title', { name: selectedPerson.name, week: weekNames[selected.week] ?? '' }) }}
          </h3>
          <button type="button" class="wl-side__close" :aria-label="t('workload.side.close')" @click="selected = null"><VtIcon name="x" :size="16" /></button>
        </header>
        <p class="wl-side__hint">{{ t('workload.side.hint') }}</p>
        <p v-if="selectedTasks.length === 0" class="wl-side__empty">{{ t('workload.tooltip.none') }}</p>
        <ul v-else class="wl-side__list">
          <li
            v-for="task in selectedTasks"
            :key="task.id"
            class="wl-side__task"
            :class="{ 'is-dragging': dragging === task.id }"
            :draggable="task.can_edit ? 'true' : 'false'"
            @dragstart="onDragStart($event, task)"
            @dragend="dragging = null; dropAt = null"
          >
            <span class="wl-side__text">
              <a :href="taskHref(task)" class="wl-side__name" draggable="false">{{ task.title }}</a>
              <span class="wl-side__meta">
                {{ taskDates(task) }}<template v-if="task.estimate_minutes !== null"> · {{ t('workload.side.estimate', { hours: hours(task.estimate_minutes, locale) }) }}</template>
              </span>
            </span>
            <VtMenu v-if="task.can_edit" :items="menuOf(task)" :label="t('workload.side.move', { title: task.title })" align="end" @select="(item) => onMenu(task, item.key)">
              <template #trigger="slot">
                <button type="button" class="wl-side__more" v-bind="slot" :aria-label="t('workload.side.move', { title: task.title })"><VtIcon name="more" :size="16" /></button>
              </template>
            </VtMenu>
          </li>
        </ul>
      </aside>
    </template>
  </section>
</template>

<style scoped>
.wl-wrap {
  display: flex;
  gap: var(--vt-space-4);
  align-items: flex-start;
  min-width: 0;
}
.wl {
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  background: var(--vt-bg-raised);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
}
.wl--loading {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
}
.wl__skeleton {
  height: var(--vt-space-12);
}
.wl__bar {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  align-items: center;
  padding: var(--vt-space-3) var(--vt-space-4);
}
.wl__spacer {
  flex: 1 1 auto;
}
.wl__note {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wl__scroll {
  position: relative;
  overflow-x: auto;
}
.wl__table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;
  min-width: calc(var(--vt-space-14) * 3.6 + var(--vt-space-14) * 2.65 * 12);
}
.wl__head {
  padding: var(--vt-space-2) var(--vt-space-3) var(--vt-space-2) 0;
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-align: left;
  text-transform: uppercase;
  white-space: nowrap;
}
.wl__head:first-child {
  padding-left: var(--vt-space-4);
}
.wl__person {
  position: sticky;
  left: 0;
  z-index: 1;
  width: calc(var(--vt-space-14) * 3.6);
  padding: 0 var(--vt-space-3) 0 var(--vt-space-4);
  background: var(--vt-bg-raised);
  text-align: left;
}
.wl__head.wl__person {
  background: var(--vt-surface-2);
}
.wl__row {
  border-top: 1px solid var(--vt-border-subtle);
}
.wl__who {
  display: flex;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  align-items: center;
  min-width: 0;
}
.wl__name {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.wl__name--edit {
  text-decoration: underline dotted var(--vt-text-tertiary);
  text-underline-offset: 3px;
  cursor: pointer;
}
.wl__cell {
  height: calc(var(--vt-space-8) * 2);
  padding: 0;
  vertical-align: middle;
}
.wl__cell.is-drop .wl__hit {
  outline: 2px dashed var(--vt-accent-line);
  outline-offset: -4px;
}
.wl__cell.is-selected .wl__hit {
  background: var(--vt-accent-soft);
}
.wl__hit {
  all: unset;
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-1) * 1.5);
  justify-content: center;
  width: 100%;
  height: 100%;
  padding: var(--vt-space-2) var(--vt-space-3) var(--vt-space-2) 0;
  border-radius: var(--vt-radius-sm);
  cursor: pointer;
}
.wl__hit:hover {
  background: var(--vt-surface-hover);
}
.wl__hit:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: -2px;
}
.wl__meter {
  width: 100%;
}
.wl__value {
  display: inline-flex;
  gap: var(--vt-space-1);
  align-items: center;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.wl__value.is-over {
  color: var(--vt-status-danger);
}
.wl__partial {
  color: var(--vt-status-warning);
}
.wl__away {
  display: inline-flex;
  gap: calc(var(--vt-space-1) * 1.5);
  align-items: center;
  padding: calc(var(--vt-space-1) * 1.5) var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.wl__tip {
  position: absolute;
  z-index: var(--vt-z-overlay);
  display: grid;
  gap: var(--vt-space-1);
  min-width: calc(var(--vt-space-14) * 4.6);
  max-width: calc(var(--vt-space-14) * 6);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  box-shadow: var(--vt-elevation-popover);
  pointer-events: none;
}
.wl__tip-head {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.wl__tip-line {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wl__capacity {
  display: grid;
  gap: var(--vt-space-2);
  min-width: calc(var(--vt-space-14) * 4);
  padding: var(--vt-space-3);
}
.wl__capacity-head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  font: var(--vt-type-body-s-medium);
  color: var(--vt-text-primary);
}
.wl__capacity-days {
  margin: 0;
  padding: 0;
  border: 0;
  display: grid;
  gap: var(--vt-space-2);
}
.wl__days {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
}
.wl__capacity-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--vt-space-2);
}
.wl__capacity-label {
  display: grid;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wl__capacity-hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wl-side {
  flex: 0 0 calc(var(--vt-space-14) * 5.4);
  display: grid;
  gap: var(--vt-space-2);
  align-content: start;
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-bg-raised);
}
.wl-side__head {
  display: flex;
  gap: var(--vt-space-2);
  align-items: flex-start;
  justify-content: space-between;
}
.wl-side__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.wl-side__title:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.wl-side__close,
.wl-side__more {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.wl-side__close:hover,
.wl-side__more:hover {
  background: var(--vt-surface-hover);
}
.wl-side__close:focus-visible,
.wl-side__more:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.wl-side__hint,
.wl-noest {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--vt-space-2);
  padding: calc(var(--vt-space-4) + var(--vt-space-1));
  border: 1px dashed var(--vt-border);
  border-radius: var(--vt-radius-md);
  text-align: center;
}
.wl-noest__icon {
  color: var(--vt-text-secondary);
}
.wl-noest__title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
  color: var(--vt-text-primary);
}
.wl-noest__body {
  margin: 0;
  font: var(--vt-type-caption);
  color: var(--vt-text-secondary);
}
.wl-side__empty {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wl-side__list {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.wl-side__task {
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
}
.wl-side__task[draggable='true'] {
  cursor: grab;
}
.wl-side__task.is-dragging {
  opacity: 0.5;
}
.wl-side__text {
  display: grid;
  flex: 1 1 auto;
  min-width: 0;
}
.wl-side__name {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.wl-side__name:hover {
  text-decoration: underline;
}
.wl-side__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}
@media (max-width: 768px) {
  .wl-wrap {
    flex-direction: column;
    align-items: stretch;
  }
  .wl-side {
    flex-basis: auto;
  }
  .wl__person {
    width: calc(var(--vt-space-14) * 2.6);
  }
}
</style>
