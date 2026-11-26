<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtDatePicker, VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { addDaysIso, utcToZoned, zonedToUtc } from '../dates'
import { weekOf } from '../view'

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
</script>

<template>
  <div class="due">
    <div class="due__quick">
      <button type="button" class="chip" :aria-pressed="day === today" @click="setDay(today)">{{ t('project.due.today') }}</button>
      <button type="button" class="chip" :aria-pressed="day === addDaysIso(today, 1)" @click="setDay(addDaysIso(today, 1))">{{ t('project.panel.tomorrow') }}</button>
      <button type="button" class="chip" :aria-pressed="day === nextWeek" @click="setDay(nextWeek)">{{ t('project.panel.nextWeek') }}</button>
      <button type="button" class="chip" :aria-pressed="day === null" @click="setDay(null)">{{ t('project.due.none') }}</button>
    </div>
    <VtDatePicker :model-value="day" :today="today" :locale="locale" :first-day-of-week="weekStart" @update:model-value="setDay" />
    <label class="due__row">
      <VtIcon name="clock" :size="14" />
      <span>{{ t('project.panel.time') }}</span>
      <input type="time" :value="time" :disabled="!day" @change="setTime(($event.target as HTMLInputElement).value)" />
    </label>
    <label class="due__row">
      <VtIcon name="calendar" :size="14" />
      <span>{{ t('project.panel.startDate') }}</span>
      <input type="date" :value="startOn ?? ''" :max="day ?? undefined" @change="emit('change', { start_on: ($event.target as HTMLInputElement).value || null })" />
    </label>
  </div>
</template>

<style scoped>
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
