<script setup lang="ts">
import { VtToggle } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { PomodoroSettings } from './pomodoro'

/**
 * M6.10 — the Pomodoro's settings in a popover on the timer (Figma 155:26096, dev note 3 of
 * 155:26242), no longer on the Appearance tab: Focus, Short break, Long break, "Long break after"
 * (steppers in the server's ranges) and three switches — book focus rounds to the task (a time entry
 * with source pomodoro), a sound at a round's end, start the next round by itself. Per person.
 */
const props = defineProps<{ settings: PomodoroSettings }>()
const emit = defineEmits<{ change: [next: PomodoroSettings] }>()
const { t } = useI18n()

type Length = 'focus' | 'short' | 'long' | 'rounds'
/** AccountSettings::POMODORO_RANGES, and a step that suits each. */
const RANGES: Record<Length, { min: number; max: number; step: number }> = {
  focus: { min: 5, max: 90, step: 5 },
  short: { min: 1, max: 30, step: 1 },
  long: { min: 5, max: 60, step: 5 },
  rounds: { min: 2, max: 8, step: 1 },
}
const ROWS: Length[] = ['focus', 'short', 'long', 'rounds']
const label = (key: Length) => t(`timetrack.pomodoro.${key}`)
const value = (key: Length) => (key === 'rounds' ? t('timetrack.pomodoro.roundsValue', { count: props.settings.rounds }) : t('timetrack.pomodoro.min', { count: props.settings[key] }))
function step(key: Length, direction: 1 | -1) {
  const r = RANGES[key]
  const next = Math.min(r.max, Math.max(r.min, props.settings[key] + direction * r.step))
  if (next !== props.settings[key]) emit('change', { ...props.settings, [key]: next })
}
function toggle(key: 'log' | 'sound' | 'auto_start', on: boolean) {
  emit('change', { ...props.settings, [key]: on })
}
</script>

<template>
  <div class="pomo" data-testid="pomodoro-settings">
    <h2 class="pomo__title">{{ t('timetrack.pomodoro.title') }}</h2>
    <div v-for="key in ROWS" :key="key" class="pomo__row">
      <span class="pomo__label">{{ label(key) }}</span>
      <span class="pomo__stepper" role="group" :aria-label="label(key)">
        <button type="button" class="pomo__step" :aria-label="t('timetrack.pomodoro.decrease', { label: label(key) })" :disabled="settings[key] <= RANGES[key].min" :data-testid="`pomodoro-${key}-less`" @click="step(key, -1)">−</button>
        <output class="pomo__value" :data-testid="`pomodoro-${key}`" aria-live="polite">{{ value(key) }}</output>
        <button type="button" class="pomo__step" :aria-label="t('timetrack.pomodoro.increase', { label: label(key) })" :disabled="settings[key] >= RANGES[key].max" :data-testid="`pomodoro-${key}-more`" @click="step(key, 1)">+</button>
      </span>
    </div>
    <div class="pomo__row">
      <span class="pomo__label">{{ t('timetrack.pomodoro.log') }}</span>
      <VtToggle :model-value="settings.log ?? true" :label="t('timetrack.pomodoro.log')" data-testid="pomodoro-log" @update:model-value="(v: boolean) => toggle('log', v)" />
    </div>
    <div class="pomo__row">
      <span class="pomo__label">{{ t('timetrack.pomodoro.sound') }}</span>
      <VtToggle :model-value="settings.sound ?? true" :label="t('timetrack.pomodoro.sound')" data-testid="pomodoro-sound" @update:model-value="(v: boolean) => toggle('sound', v)" />
    </div>
    <div class="pomo__row">
      <span class="pomo__label">{{ t('timetrack.pomodoro.autoStart') }}</span>
      <VtToggle :model-value="settings.auto_start ?? false" :label="t('timetrack.pomodoro.autoStart')" data-testid="pomodoro-auto" @update:model-value="(v: boolean) => toggle('auto_start', v)" />
    </div>
  </div>
</template>

<style scoped>
.pomo {
  display: grid;
  gap: var(--vt-space-3);
  width: min(calc(100vw - var(--vt-space-8)), calc(var(--vt-space-14) * 5 + var(--vt-space-6)));
  padding: var(--vt-space-4);
}
.pomo__title {
  margin: 0 0 var(--vt-space-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h3);
}
.pomo__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
  min-height: var(--vt-space-7);
}
.pomo__label {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.pomo__stepper {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  padding: 0 var(--vt-space-1);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
}
.pomo__step {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
  cursor: pointer;
}
.pomo__step:hover:not(:disabled) {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.pomo__step:disabled {
  cursor: default;
  opacity: 0.4;
}
.pomo__step:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.pomo__value {
  min-width: calc(var(--vt-space-12) + var(--vt-space-2));
  color: var(--vt-text-primary);
  font: var(--vt-type-mono-s);
  font-variant-numeric: tabular-nums;
  text-align: center;
}
</style>
