<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { elapsedSeconds, timer, useNow, useTimer } from './timer'
import { formatClock } from './duration'

/**
 * M6.4 T5 (Figma 142:22551, dev note 2): my running timer in the topbar on every page — the time,
 * the task (a link to it), ■ stops it. A timer running in another workspace shows only that it runs
 * (never which task) and can still be stopped.
 */
const props = defineProps<{ slug: string; compact?: boolean }>()
const { t } = useI18n()
const now = useNow()
const { stop } = useTimer()

const running = computed(() => timer.current)
const clock = computed(() => (running.value ? formatClock(elapsedSeconds(running.value.started_at, now.value)) : ''))
const label = computed(() => (running.value?.elsewhere || !running.value?.title ? t('time.timer.elsewhereShort') : running.value.title))
const href = computed(() => (running.value?.task_id && !running.value.elsewhere ? `/w/${props.slug}?task=${running.value.task_id}` : null))
</script>

<template>
  <div v-if="running" class="pill" :class="{ 'is-compact': compact }" data-testid="timer-pill" role="group" :aria-label="t('time.timer.running')">
    <component :is="href ? Link : 'span'" :href="href ?? undefined" class="pill__main" :title="label">
      <span class="pill__dot" aria-hidden="true" />
      <span class="pill__clock" data-testid="timer-clock" role="timer" aria-live="off">{{ clock }}</span>
      <span v-if="!compact" class="pill__title">{{ label }}</span>
      <span v-else class="pill__sr">{{ label }}</span>
    </component>
    <button type="button" class="pill__stop" data-testid="timer-stop" :aria-label="t('time.timer.stop')" :title="t('time.timer.stop')" @click="stop">
      <VtIcon name="pause" :size="14" />
    </button>
  </div>
</template>

<style scoped>
.pill {
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: var(--vt-space-1);
  min-width: 0;
  max-width: min(40vw, calc(var(--vt-space-14) * 5));
  padding: 0 var(--vt-space-1) 0 var(--vt-space-3);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
}
.pill__main {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  min-height: var(--vt-space-6);
  color: inherit;
  text-decoration: none;
}
.pill__main:focus-visible,
.pill__stop:focus-visible {
  border-radius: var(--vt-radius-full);
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.pill__dot {
  flex: none;
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-status-danger);
}
.pill__clock {
  flex: none;
  color: var(--vt-text-primary);
  font: var(--vt-type-mono-s);
  font-variant-numeric: tabular-nums;
}
.pill__title {
  min-width: 0;
  overflow: hidden;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.pill__stop {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-primary);
  cursor: pointer;
}
.pill__stop:hover {
  background: var(--vt-surface-hover);
}
.pill__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
