<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtIcon, VtInput, VtModal } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { utcToZoned, zonedToUtc } from '@/project/dates'
import { formatDuration, parseDuration } from './duration'
import type { EntryInput, TimeEntry } from './api'

/**
 * M6.10 — "Add time" / "Edit time entry" (Figma 155:25963, dev note 1 of 155:26242): Date and
 * Duration, Start and End (optional — given both, they decide the duration), Note. A future day is
 * refused here and on the server ("Can't log time on a future day.", 422 future_date). The same
 * dialog, empty, is "Add time". The texts are the timetrack namespace (loaded by the time section).
 */
const props = defineProps<{ open: boolean; today: string; timeZone?: string; entry?: TimeEntry | null }>()
const emit = defineEmits<{ save: [input: EntryInput, minutes: number]; close: [] }>()
const { t } = useI18n()

const MAX_MINUTES = 1440
const day = ref('')
const amount = ref('')
const from = ref('')
const to = ref('')
const note = ref('')
const tried = ref(false)

watch(
  () => props.open,
  (open) => {
    if (!open) return
    const entry = props.entry ?? null
    const start = entry?.started_at ? utcToZoned(entry.started_at, props.timeZone) : null
    const end = entry?.ended_at ? utcToZoned(entry.ended_at, props.timeZone) : null
    day.value = entry?.spent_on || props.today
    amount.value = entry?.minutes ? formatDuration(entry.minutes, t) : ''
    from.value = start?.time ?? ''
    to.value = end?.time ?? ''
    note.value = entry?.note ?? ''
    tried.value = false
  },
  { immediate: true },
)

const rangeMinutes = computed(() => {
  if (!from.value || !to.value) return null
  const [fh, fm] = from.value.split(':').map(Number)
  const [th, tm] = to.value.split(':').map(Number)
  const minutes = th * 60 + tm - (fh * 60 + fm)
  return minutes > 0 ? minutes : null
})
// Start and end, when both are there, give the duration (the field follows them).
watch(rangeMinutes, (value) => {
  if (value !== null) amount.value = formatDuration(value, t)
})
const minutes = computed(() => (from.value && to.value ? rangeMinutes.value : parseDuration(amount.value)))
const future = computed(() => /^\d{4}-\d{2}-\d{2}$/.test(day.value) && day.value > props.today)
const error = computed(() => {
  if (future.value) return t('timetrack.form.future')
  if (!tried.value) return null
  if (from.value && to.value && rangeMinutes.value === null) return t('time.form.invalidRange')
  if (minutes.value === null || minutes.value < 1) return t('time.form.invalidDuration')
  if (minutes.value > MAX_MINUTES) return t('time.form.tooLong')
  if (!/^\d{4}-\d{2}-\d{2}$/.test(day.value)) return t('time.form.invalidDay')
  return null
})

function submit() {
  tried.value = true
  if (error.value || minutes.value === null) return
  const base: EntryInput = { spent_on: day.value, note: note.value.trim() === '' ? null : note.value.trim() }
  if (from.value && to.value) emit('save', { ...base, started_at: zonedToUtc(day.value, from.value, props.timeZone), ended_at: zonedToUtc(day.value, to.value, props.timeZone) }, minutes.value)
  else emit('save', { ...base, minutes: minutes.value, ...(props.entry?.started_at ? { started_at: null, ended_at: null } : {}) }, minutes.value)
}
const ids = Math.random().toString(36).slice(2, 8)
</script>

<template>
  <VtModal :open="open" :title="entry ? t('timetrack.form.editTitle') : t('timetrack.form.addTitle')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <form class="tef" data-testid="time-entry-form" novalidate @submit.prevent="submit">
      <div class="tef__pair">
        <label class="tef__field" :for="`te-day-${ids}`">
          <span class="tef__label">{{ t('timetrack.form.date') }}</span>
          <VtInput :id="`te-day-${ids}`" v-model="day" type="date" icon="calendar" :max="today" :invalid="future" data-testid="time-entry-day" />
        </label>
        <label class="tef__field" :for="`te-amount-${ids}`">
          <span class="tef__label">{{ t('timetrack.form.duration') }}</span>
          <VtInput :id="`te-amount-${ids}`" v-model="amount" icon="clock" autofocus :placeholder="t('time.form.durationPlaceholder')" :disabled="!!(from && to)" data-testid="time-entry-amount" />
        </label>
      </div>
      <div class="tef__pair">
        <label class="tef__field" :for="`te-from-${ids}`">
          <span class="tef__label">{{ t('timetrack.form.start') }}</span>
          <VtInput :id="`te-from-${ids}`" v-model="from" type="time" data-testid="time-entry-from" />
        </label>
        <label class="tef__field" :for="`te-to-${ids}`">
          <span class="tef__label">{{ t('timetrack.form.end') }}</span>
          <VtInput :id="`te-to-${ids}`" v-model="to" type="time" data-testid="time-entry-to" />
        </label>
      </div>
      <label class="tef__field" :for="`te-note-${ids}`">
        <span class="tef__label">{{ t('timetrack.form.note') }}</span>
        <VtInput :id="`te-note-${ids}`" v-model="note" maxlength="500" :placeholder="t('time.form.notePlaceholder')" data-testid="time-entry-note" />
      </label>
      <p v-if="error" class="tef__error" role="alert" data-testid="time-entry-error"><VtIcon name="alert" :size="14" />{{ error }}</p>
      <button type="submit" hidden />
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('timetrack.form.cancel') }}</VtButton>
      <VtButton :disabled="future" data-testid="time-entry-save" @click="submit">{{ t('timetrack.form.save') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.tef {
  display: grid;
  gap: var(--vt-space-3);
}
.tef__field {
  display: grid;
  gap: var(--vt-space-1);
  min-width: 0;
}
.tef__pair {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--vt-space-3);
}
.tef__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tef__error {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
</style>
