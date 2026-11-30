<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtIcon, VtPopover } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { formatDuration, formatDurationLong, MAX_ESTIMATE_MINUTES, parseDuration } from './duration'
import type { TaskTimeSummary } from './api'

/**
 * M6.4 T5 (Figma 142:22446, 142:22435, dev note 1): the panel's "Estimate" and "Time" rows, in the
 * one field grid (B6). The estimate takes "1h 30m", "90m", "1,5 h" and saves through the task's
 * If-Match PATCH (rule 7); the time is everyone's on the task and its subtasks.
 */
const props = defineProps<{ estimate: number | null; summary: TaskTimeSummary | null; canEdit: boolean; running: boolean; title: string }>()
const emit = defineEmits<{ estimate: [minutes: number | null] }>()
const { t } = useI18n()

const open = ref(false)
const text = ref('')
const invalid = ref(false)
function opened(value: boolean) {
  open.value = value
  if (value) {
    text.value = props.estimate === null ? '' : formatDuration(props.estimate, t)
    invalid.value = false
  }
}
function save() {
  const value = text.value.trim() === '' ? null : parseDuration(text.value)
  if (value !== null && (value < 0 || value > MAX_ESTIMATE_MINUTES)) return void (invalid.value = true)
  if (text.value.trim() !== '' && value === null) return void (invalid.value = true)
  open.value = false
  if (value !== props.estimate) emit('estimate', value)
}
const estimateLabel = computed(() => (props.estimate === null ? t('time.estimate.none') : formatDuration(props.estimate, t)))
const logged = computed(() => {
  const total = props.summary?.total_minutes ?? 0
  if (total === 0 && !props.running) return t('time.row.none')
  return t(props.running ? 'time.row.loggedRunning' : 'time.row.logged', { time: formatDuration(total, t) })
})
</script>

<template>
  <dt><VtIcon name="timer" :size="14" /><span class="fields__label">{{ t('time.estimate.label') }}</span></dt>
  <dd>
    <VtPopover v-if="canEdit" :open="open" :label="t('time.estimate.pick', { title })" @update:open="opened">
      <template #trigger><span class="value" :class="{ 'is-empty': estimate === null }" data-testid="estimate-value" :aria-label="estimate === null ? undefined : formatDurationLong(estimate, t)">{{ estimateLabel }}</span></template>
      <form class="est" @submit.prevent="save">
        <label class="est__label" for="estimate-input">{{ t('time.estimate.label') }}</label>
        <input
          id="estimate-input"
          v-model="text"
          class="est__input"
          :class="{ 'is-invalid': invalid }"
          data-testid="estimate-input"
          autocomplete="off"
          :placeholder="t('time.form.durationPlaceholder')"
          :aria-invalid="invalid ? 'true' : undefined"
          :aria-describedby="invalid ? 'estimate-error' : undefined"
          @keydown.esc.stop="open = false"
        />
        <p v-if="invalid" id="estimate-error" class="est__error" role="alert">{{ t('time.form.invalidDuration') }}</p>
        <p class="est__hint">{{ t('time.estimate.hint') }}</p>
      </form>
    </VtPopover>
    <span v-else class="value" :class="{ 'is-empty': estimate === null }">{{ estimateLabel }}</span>
  </dd>
  <dt><VtIcon name="timer" :size="14" /><span class="fields__label">{{ t('time.row.label') }}</span></dt>
  <dd>
    <span class="logged" data-testid="time-row">{{ logged }}</span>
  </dd>
</template>

<style scoped>
.est {
  display: grid;
  gap: var(--vt-space-2);
  width: min(calc(100vw - var(--vt-space-8)), calc(var(--vt-space-14) * 4));
  padding: var(--vt-space-3);
}
.est__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.est__input {
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.est__input:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.est__input.is-invalid {
  border-color: var(--vt-status-danger);
}
.est__error {
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.est__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.value {
  all: unset;
  display: block;
  padding: var(--vt-space-1) 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.value:hover {
  color: var(--vt-accent);
}
.value:focus-visible {
  border-radius: var(--vt-radius-sm);
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.value.is-empty {
  color: var(--vt-text-secondary);
}
.logged {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
</style>
