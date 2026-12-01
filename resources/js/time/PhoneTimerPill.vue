<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { VtIcon } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { elapsedSeconds, timer, useNow, useTimer } from './timer'
import { formatClock } from './duration'

/**
 * M6.10 — the phone's stopwatch pill (Figma 155:26239 rules + 155:26214, dev note 5 of 155:26242):
 * it floats above the tab bar on every screen while a timer runs. Tap = open the task; ⏸ = pause
 * (the time so far is booked; ▶ goes on on the same task); ✓ = stop & log. Swiping it down folds it
 * into a 44 px dot with the elapsed time; a tap on the dot brings it back. A timer running in
 * another workspace shows only that it runs (never which task) and can still be stopped.
 */
const props = defineProps<{ slug: string }>()
const { t } = useI18n()
const now = useNow()
const { start, stop } = useTimer()
const ready = ref(false)
onMounted(() => void loadNamespace('timetrack').catch(() => undefined).then(() => (ready.value = true)))

const running = computed(() => timer.current)
const paused = computed(() => (running.value ? null : timer.paused))
const visible = computed(() => ready.value && (!!running.value || !!paused.value))
const clock = computed(() => (running.value ? formatClock(elapsedSeconds(running.value.started_at, now.value)) : ''))
const title = computed(() => {
  if (paused.value) return paused.value.title
  return running.value?.elsewhere || !running.value?.title ? t('timetrack.pill.elsewhere') : running.value.title
})
const taskId = computed(() => (paused.value ? paused.value.taskId : running.value && !running.value.elsewhere ? running.value.task_id : null))

const collapsed = ref(false)
let touchY: number | null = null
function onTouchStart(event: TouchEvent) {
  touchY = event.touches[0]?.clientY ?? null
}
function onTouchEnd(event: TouchEvent) {
  const end = event.changedTouches[0]?.clientY ?? null
  if (touchY !== null && end !== null && end - touchY > 24) collapsed.value = true
  touchY = null
}

function open() {
  if (taskId.value) router.visit(`/w/${paused.value?.slug ?? props.slug}?task=${taskId.value}`)
}
async function pause() {
  const current = running.value
  if (!current || current.elsewhere || !current.task_id) return
  if (await stop()) timer.paused = { taskId: current.task_id, title: current.title ?? '', slug: props.slug }
}
async function resume() {
  const p = timer.paused
  if (p) await start(p.slug, { id: p.taskId, title: p.title })
}
async function done() {
  if (paused.value) {
    timer.paused = null
    return
  }
  await stop()
}
</script>

<template>
  <div v-if="visible" class="ppill" :class="{ 'is-dot': collapsed }" data-testid="phone-timer-pill">
    <button v-if="collapsed" type="button" class="ppill__dot" :aria-label="t('timetrack.pill.expand', { time: clock || t('timetrack.pill.paused') })" data-testid="phone-timer-dot" @click="collapsed = false">
      <span v-if="clock" class="ppill__time">{{ clock }}</span>
      <VtIcon v-else name="pause" :size="16" />
    </button>
    <div v-else class="ppill__bar" role="group" :aria-label="t('time.timer.running')" @touchstart.passive="onTouchStart" @touchend.passive="onTouchEnd">
      <button type="button" class="ppill__main" :disabled="!taskId" :aria-label="t('timetrack.pill.open', { title })" data-testid="phone-timer-open" @click="open">
        <span class="ppill__rec" :class="{ 'is-paused': !!paused }" aria-hidden="true" />
        <span class="ppill__text">
          <span class="ppill__title">{{ title }}</span>
          <span class="ppill__clock" role="timer" aria-live="off" data-testid="timer-clock">{{ paused ? t('timetrack.pill.paused') : clock }}</span>
        </span>
      </button>
      <button
        v-if="paused || (running && !running.elsewhere)"
        type="button"
        class="ppill__icon"
        :aria-label="paused ? t('timetrack.pill.resume') : t('timetrack.pill.pause')"
        :title="paused ? t('timetrack.pill.resume') : t('timetrack.pill.pause')"
        data-testid="phone-timer-pause"
        @click="paused ? resume() : pause()"
      >
        <VtIcon :name="paused ? 'timer' : 'pause'" :size="16" />
      </button>
      <button type="button" class="ppill__icon" :aria-label="t('timetrack.pill.done')" :title="t('timetrack.pill.done')" data-testid="timer-stop" @click="done">
        <VtIcon name="check" :size="16" />
      </button>
      <button type="button" class="ppill__fold" :aria-label="t('timetrack.pill.collapse')" data-testid="phone-timer-collapse" @click="collapsed = true">
        <VtIcon name="chevron-down" :size="14" />
      </button>
    </div>
  </div>
</template>

<style scoped>
.ppill {
  position: fixed;
  z-index: var(--vt-z-sticky);
  inset: auto var(--vt-space-4) calc(var(--shell-bottom-inset, 0px) + var(--vt-space-3)) var(--vt-space-4);
  display: flex;
  justify-content: stretch;
  pointer-events: none;
}
.ppill.is-dot {
  justify-content: flex-end;
}
.ppill__bar,
.ppill__dot {
  pointer-events: auto;
}
.ppill__bar {
  display: flex;
  flex: 1;
  align-items: center;
  gap: var(--vt-space-1);
  min-width: 0;
  padding: var(--vt-space-2) var(--vt-space-2) var(--vt-space-2) var(--vt-space-4);
  border: 1px solid var(--vt-app-task);
  border-radius: var(--vt-radius-full);
  background: var(--vt-bg-raised);
  box-shadow: var(--vt-elevation-popover);
}
.ppill__main {
  all: unset;
  display: flex;
  flex: 1;
  align-items: center;
  gap: var(--vt-space-3);
  min-width: 0;
  min-height: var(--vt-space-8);
  cursor: pointer;
}
.ppill__rec {
  flex: none;
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-status-danger);
}
.ppill__rec.is-paused {
  background: var(--vt-text-secondary);
}
.ppill__text {
  display: grid;
  min-width: 0;
}
.ppill__title {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.ppill__clock {
  color: var(--vt-app-task);
  font: var(--vt-type-mono-s);
  font-variant-numeric: tabular-nums;
}
.ppill__icon,
.ppill__fold {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-primary);
  cursor: pointer;
}
.ppill__fold {
  width: var(--vt-space-6);
  color: var(--vt-text-secondary);
}
.ppill__main:focus-visible,
.ppill__icon:focus-visible,
.ppill__fold:focus-visible,
.ppill__dot:focus-visible {
  border-radius: var(--vt-radius-full);
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.ppill__dot {
  all: unset;
  display: grid;
  place-items: center;
  width: calc(var(--vt-space-10) + var(--vt-space-1));
  height: calc(var(--vt-space-10) + var(--vt-space-1));
  border: 1px solid var(--vt-app-task);
  border-radius: var(--vt-radius-full);
  background: var(--vt-bg-raised);
  box-shadow: var(--vt-elevation-popover);
  cursor: pointer;
}
.ppill__time {
  color: var(--vt-app-task);
  font: var(--vt-type-mono-s);
  font-size: var(--vt-type-caption-size);
  font-variant-numeric: tabular-nums;
}
/* The app's yellow reads on the dark surface only (2.6:1 on white): the light theme writes the time in text colour. */
:root[data-theme='light'] .ppill__clock,
:root[data-theme='light'] .ppill__time {
  color: var(--vt-text-primary);
}
</style>
