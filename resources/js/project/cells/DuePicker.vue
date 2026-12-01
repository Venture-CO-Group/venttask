<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { VtDatePicker, VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { addDaysIso, shortDate, utcToZoned, zonedToUtc } from '../dates'
import { weekOf } from '../view'
import { useRangeHighlight } from './rangeHighlight'

/**
 * Figma 114:5098 "Due date": Today / Tomorrow / Next week / No date, a calendar, an optional time
 * (a timed due date is stored in UTC from the user's zone) and a start date. Repeat comes with M3.5.
 */
const props = defineProps<{ dueOn: string | null; dueAt: string | null; startOn: string | null; today: string; locale: string; weekStart: number; timeZone?: string }>()
const emit = defineEmits<{ change: [changes: Record<string, unknown>] }>()
const { t } = useI18n()

const zoned = computed(() => (props.dueAt ? utcToZoned(props.dueAt, props.timeZone) : null))
const day = computed(() => props.dueOn ?? zoned.value?.date ?? null)
const time = ref(zoned.value?.time ?? '')

function setDay(iso: string | null) {
  if (iso === null) emit('change', { due_on: null, due_at: null })
  else if (time.value) emit('change', { due_at: zonedToUtc(iso, time.value, props.timeZone), due_on: null })
  else emit('change', { due_on: iso, due_at: null })
}
function setTime(value: string) {
  time.value = value
  if (!day.value) return
  emit('change', value ? { due_at: zonedToUtc(day.value, value, props.timeZone), due_on: null } : { due_on: day.value, due_at: null })
}
const nextWeek = computed(() => addDaysIso(weekOf(props.today, props.weekStart)[0], 7))

// M6.2 T4 (Figma 138:19620 dev note 1): a Start / Due switch on top; with Start active the calendar
// sets start_on (never after the due day); × on the Start chip clears it.
const active = ref<'start' | 'due'>('due')
function setStart(iso: string | null) {
  emit('change', { start_on: iso })
  if (iso !== null) active.value = 'due'
}
// M6.10 (Figma 153:25953, dev note 5): start and due filled accent, the days between accent-soft, the
// range the next click would make outlined (pointer hover, or Shift + arrows), today a ring.
const cal = ref<HTMLElement>()
const hovered = ref<string | null>(null)
const previewRange = (): [string | null, string | null] => {
  const h = hovered.value
  if (!h) return [null, null]
  if (active.value === 'due') return props.startOn && h >= props.startOn ? [props.startOn, h] : [null, null]
  return day.value && h <= day.value ? [h, day.value] : [null, null]
}
useRangeHighlight(cal, () => [props.startOn, day.value], previewRange)
function onHover(event: Event) {
  hovered.value = (event.target as HTMLElement).closest<HTMLElement>('[data-iso]')?.dataset.iso ?? null
}
async function onKeys(event: KeyboardEvent) {
  if (!event.key.startsWith('Arrow')) return
  await nextTick()
  hovered.value = event.shiftKey ? ((document.activeElement as HTMLElement | null)?.dataset.iso ?? null) : null
}
const chipDate = (iso: string | null) => (iso ? shortDate(iso, props.locale) : t('tasklevel.range.none'))
</script>

<template>
  <div class="due">
    <div class="due__switch" role="group" :aria-label="t('tasklevel.range.label')">
      <span class="chip chip--end" :aria-pressed="active === 'start'">
        <button type="button" class="chip__main" data-testid="range-start" :aria-pressed="active === 'start'" @click="active = 'start'">{{ t('tasklevel.range.start', { date: chipDate(startOn) }) }}</button>
        <button v-if="startOn" type="button" class="chip__clear" :aria-label="t('tasklevel.range.clearStart')" data-testid="range-clear-start" @click="setStart(null)"><VtIcon name="x" :size="12" /></button>
      </span>
      <button type="button" class="chip" data-testid="range-due" :aria-pressed="active === 'due'" @click="active = 'due'">{{ t('tasklevel.range.due', { date: chipDate(day) }) }}</button>
    </div>
    <div v-if="active === 'due'" class="due__quick">
      <button type="button" class="chip" :aria-pressed="day === today" @click="setDay(today)">{{ t('project.due.today') }}</button>
      <button type="button" class="chip" :aria-pressed="day === addDaysIso(today, 1)" @click="setDay(addDaysIso(today, 1))">{{ t('project.panel.tomorrow') }}</button>
      <button type="button" class="chip" :aria-pressed="day === nextWeek" @click="setDay(nextWeek)">{{ t('project.panel.nextWeek') }}</button>
      <button type="button" class="chip" :aria-pressed="day === null" @click="setDay(null)">{{ t('project.due.none') }}</button>
    </div>
    <div ref="cal" class="due__cal" data-testid="range-calendar" @mouseover="onHover" @mouseleave="hovered = null" @keydown="onKeys">
      <VtDatePicker v-if="active === 'due'" :model-value="day" :today="today" :locale="locale" :first-day-of-week="weekStart" :min="startOn ?? undefined" @update:model-value="setDay" />
      <VtDatePicker v-else :model-value="startOn" :today="today" :locale="locale" :first-day-of-week="weekStart" :max="day ?? undefined" @update:model-value="setStart" />
    </div>
    <label class="due__row">
      <VtIcon name="clock" :size="14" />
      <span>{{ t('project.panel.time') }}</span>
      <input type="time" :value="time" :disabled="!day" @change="setTime(($event.target as HTMLInputElement).value)" />
    </label>
  </div>
</template>

<style scoped>
/* Figma 153:25953: rounded-square days; the range's ends filled, its inside soft, the preview outlined. */
.due__cal :deep(.vt-datepicker__day) {
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
}
.due__cal :deep(.vt-datepicker__day.is-today) {
  border-color: var(--vt-border-strong);
}
.due__cal :deep(.vt-datepicker__day[data-range='in']),
.due__cal :deep(.vt-datepicker__day[data-preview='in']) {
  border-radius: 0;
  background: var(--vt-accent-soft);
}
.due__cal :deep(.vt-datepicker__day[data-preview='end']:not([data-range='end'])) {
  border-color: var(--vt-accent);
  background: var(--vt-accent-soft);
}
.due__cal :deep(.vt-datepicker__day[data-range='end']) {
  border-color: var(--vt-accent);
  background: var(--vt-accent);
  color: var(--vt-text-on-accent);
}
.due {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
}
.due__quick {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
}
.chip {
  all: unset;
  padding: var(--vt-space-1) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.due__switch {
  display: flex;
  flex-wrap: wrap;
  gap: calc(var(--vt-space-1) * 1.5);
}
.chip--end {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  cursor: default;
}
.chip__main,
.chip__clear {
  all: unset;
  cursor: pointer;
}
.chip__clear {
  display: inline-grid;
  place-items: center;
  /* WCAG 2.5.8: a 24 px target that does not make the chip taller. */
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  margin: calc(var(--vt-space-1) * -1.5) calc(var(--vt-space-2) * -1) calc(var(--vt-space-1) * -1.5) 0;
  border-radius: var(--vt-radius-full);
}
.chip__main:focus-visible,
.chip__clear:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.chip[aria-pressed='true'] {
  border-color: var(--vt-accent-line);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.chip:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.due__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.due__row span {
  flex: 1;
}
.due__row input {
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  color-scheme: dark;
}
</style>
