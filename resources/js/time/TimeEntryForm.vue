<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { VtButton, VtInput, VtSegmented } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { utcToZoned, zonedToUtc } from '@/project/dates'
import { formatDuration, parseDuration } from './duration'
import type { EntryInput, TimeEntry } from './api'

/**
 * M6.4 T5 (dev note 2): a manual entry — a duration or from–to, the day, a note. Also edits one's
 * own entry (the same fields). The duration takes "1h 30m", "90m", "1,5 h" in any of the five languages.
 */
const props = defineProps<{ today: string; timeZone?: string; entry?: TimeEntry | null }>()
const emit = defineEmits<{ save: [input: EntryInput, minutes: number]; cancel: [] }>()
const { t } = useI18n()

const MAX_MINUTES = 1440
const start = props.entry?.started_at ? utcToZoned(props.entry.started_at, props.timeZone) : null
const end = props.entry?.ended_at ? utcToZoned(props.entry.ended_at, props.timeZone) : null
const mode = ref<'duration' | 'range'>(start && end ? 'range' : 'duration')
const amount = ref(props.entry?.minutes ? formatDuration(props.entry.minutes, t) : '')
const day = ref(props.entry?.spent_on || props.today)
const from = ref(start?.time ?? '')
const to = ref(end?.time ?? '')
const note = ref(props.entry?.note ?? '')
const tried = ref(false)

const rangeMinutes = computed(() => {
  if (!from.value || !to.value) return null
  const [fh, fm] = from.value.split(':').map(Number)
  const [th, tm] = to.value.split(':').map(Number)
  const minutes = th * 60 + tm - (fh * 60 + fm)
  return minutes > 0 ? minutes : null
})
const minutes = computed(() => (mode.value === 'duration' ? parseDuration(amount.value) : rangeMinutes.value))
const error = computed(() => {
  if (!tried.value) return null
  if (minutes.value === null || minutes.value < 1) return t(mode.value === 'duration' ? 'time.form.invalidDuration' : 'time.form.invalidRange')
  if (minutes.value > MAX_MINUTES) return t('time.form.tooLong')
  if (!/^\d{4}-\d{2}-\d{2}$/.test(day.value)) return t('time.form.invalidDay')
  return null
})

function submit() {
  tried.value = true
  if (error.value || minutes.value === null) return
  const base: EntryInput = { spent_on: day.value, note: note.value.trim() === '' ? null : note.value.trim() }
  if (mode.value === 'duration') emit('save', { ...base, minutes: minutes.value }, minutes.value)
  else emit('save', { ...base, started_at: zonedToUtc(day.value, from.value, props.timeZone), ended_at: zonedToUtc(day.value, to.value, props.timeZone) }, minutes.value)
}

const first = ref<InstanceType<typeof VtInput>>()
onMounted(() => void nextTick(() => first.value?.focus()))
const ids = { amount: `te-amount-${Math.random().toString(36).slice(2, 8)}` }
</script>

<template>
  <form class="tef" data-testid="time-entry-form" novalidate @submit.prevent="submit" @keydown.esc.stop="emit('cancel')">
    <VtSegmented
      v-model="mode"
      :label="t('time.form.kind')"
      :options="[{ value: 'duration', label: t('time.form.duration') }, { value: 'range', label: t('time.form.range') }]"
    />
    <label v-if="mode === 'duration'" class="tef__field">
      <span class="tef__label">{{ t('time.form.duration') }}</span>
      <VtInput :id="ids.amount" ref="first" v-model="amount" data-testid="time-entry-amount" :placeholder="t('time.form.durationPlaceholder')" :invalid="!!error" />
    </label>
    <label class="tef__field">
      <span class="tef__label">{{ t('time.form.day') }}</span>
      <VtInput v-model="day" type="date" data-testid="time-entry-day" />
    </label>
    <div v-if="mode === 'range'" class="tef__pair">
      <label class="tef__field">
        <span class="tef__label">{{ t('time.form.from') }}</span>
        <VtInput v-model="from" type="time" data-testid="time-entry-from" />
      </label>
      <label class="tef__field">
        <span class="tef__label">{{ t('time.form.to') }}</span>
        <VtInput v-model="to" type="time" data-testid="time-entry-to" />
      </label>
    </div>
    <label class="tef__field">
      <span class="tef__label">{{ t('time.form.note') }}</span>
      <VtInput v-model="note" maxlength="500" data-testid="time-entry-note" :placeholder="t('time.form.notePlaceholder')" />
    </label>
    <p v-if="error" class="tef__error" role="alert">{{ error }}</p>
    <div class="tef__actions">
      <VtButton variant="ghost" size="sm" @click="emit('cancel')">{{ t('actions.cancel') }}</VtButton>
      <VtButton size="sm" type="submit" data-testid="time-entry-save">{{ entry ? t('time.form.save') : t('time.form.add') }}</VtButton>
    </div>
  </form>
</template>

<style scoped>
.tef {
  display: grid;
  gap: var(--vt-space-3);
  width: min(calc(100vw - var(--vt-space-8)), calc(var(--vt-space-14) * 5));
  padding: var(--vt-space-3);
}
.tef__field {
  display: grid;
  gap: var(--vt-space-1);
}
.tef__pair {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--vt-space-2);
}
.tef__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tef__error {
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.tef__actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--vt-space-2);
}
</style>
