<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { VtButton, VtCheckbox, VtIcon, VtModal, VtPopover, VtToast, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { settingsApi } from '@/settings/api'
import { HttpError } from '@/http'
import type { WorkspaceItem } from '@/shell'
import { myDayApi, type DayItem } from '@/myday/api'
import { projectApi } from '@/project/api'
import { appearance } from '@/settings/appearance'
import { focusApi, timeApi, type FocusState } from '@/time/api'
import { elapsedSeconds, setTimer, timer, useNow, useTimer } from '@/time/timer'
import { formatClock, formatCountdown } from '@/time/duration'
import { DEFAULT_POMODORO, initialState, nextPhase, phaseSeconds, remaining, toggleRunning, type PomodoroSettings, type PomodoroState } from '@/focus/pomodoro'

/**
 * M6.4 U7 — focus mode (Figma 142:22586 + dev notes): only today's tasks of this workspace, one
 * column, nothing else (no sidebar, no topbar). F or the My Day button opens it, Esc or "Exit focus"
 * goes back. The Pomodoro (25 / 5, a long break after 4 — Appearance) books its focus time to the
 * current task's timer (T5) and holds notifications meanwhile (the server waits with e-mail; the
 * Inbox still collects). Its state is the server's, so a reload continues it. Reduced motion: the
 * ring does not move — numbers only — and completing has no animation.
 *
 * M6.10 (Figma 155:26096, 155:26173; dev notes 3, 5 of 155:26242): the Pomodoro's settings are a
 * popover on the timer (lengths, rounds; book focus rounds to the task — a time entry with source
 * pomodoro, no longer the stopwatch; a sound; auto-start). Up to 3 picked ("pinned") tasks are the
 * session's list; without them, today's. Nothing at all: "Nothing to focus on" — Pick tasks / Exit focus.
 */
const PomodoroSettings = defineAsyncComponent(() => import('@/focus/PomodoroSettings.vue'))
const props = defineProps<{ workspace: WorkspaceItem; session: FocusState | null; now: string }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const page = usePage()
const stopwatch = useTimer()
const clock = useNow()

// The server's clock as seen here (the stamp in the state is the server's).
const skew = Date.parse(props.now) - Date.now()
const serverNow = () => Date.now() + skew

const shellTimer = (page.props as { shell?: { timer?: typeof timer.current } | null }).shell?.timer ?? null
setTimer(shellTimer ?? null)

const settings = ref<PomodoroSettings>({ ...DEFAULT_POMODORO, ...((page.props as { preferences?: { pomodoro?: Partial<PomodoroSettings> } | null }).preferences?.pomodoro ?? {}) })
const ready = ref(false)
onMounted(() => void loadNamespace('timetrack').catch(() => undefined).then(() => (ready.value = true)))
const settingsOpen = ref(false)
/** The popover's change: shown at once, saved for the person, back with a toast when refused (rule 6). */
async function changeSettings(next: PomodoroSettings) {
  const before = settings.value
  settings.value = next
  // A fresh phase that has not started yet takes the new length.
  if (!state.value.running && state.value.leftSeconds === phaseSeconds(state.value.phase, before)) state.value = { ...state.value, leftSeconds: phaseSeconds(state.value.phase, next) }
  try {
    await settingsApi.savePreferences({ pomodoro: { focus: next.focus, short: next.short, long: next.long, rounds: next.rounds, log: next.log ?? true, sound: next.sound ?? true, auto_start: next.auto_start ?? false } })
  } catch {
    settings.value = before
    toast({ variant: 'error', title: t('timetrack.pomodoro.saveFailed') })
  }
}
const state = ref<PomodoroState>(
  props.session
    ? { phase: props.session.phase, round: props.session.round, running: props.session.running, leftSeconds: props.session.left_seconds, at: Date.parse(props.session.at) }
    : initialState(settings.value, serverNow()),
)
const skipBreak = ref(false)
const left = computed(() => {
  void clock.value
  return remaining(state.value, serverNow())
})

// ---- today's tasks (this workspace, open, in My Day order) -------------------------------------
const tasks = ref<DayItem[]>([])
const loading = ref(true)
const done = ref<string | null>(null)
const pinned = ref<string[]>(props.session?.pinned ?? [])
/** Every open task of mine here — the "Pick tasks" list. */
const mine = ref<DayItem[]>([])
async function load() {
  try {
    const { blocks } = await myDayApi.day(props.workspace.id)
    mine.value = [...blocks.overdue, ...blocks.today, ...blocks.next, ...blocks.later].filter((x) => !x.completed && x.workspace.slug === props.workspace.slug)
    const picked = pinned.value.map((id) => mine.value.find((x) => x.id === id)).filter((x): x is DayItem => !!x)
    const list = picked.length > 0 ? picked : [...blocks.overdue, ...blocks.today].filter((x) => !x.completed && x.workspace.slug === props.workspace.slug)
    // The task the Pomodoro was on comes first again.
    const at = props.session?.task_id ? list.findIndex((x) => x.id === props.session?.task_id) : -1
    tasks.value = at > 0 ? [list[at]!, ...list.slice(0, at), ...list.slice(at + 1)] : list
  } catch {
    toast({ variant: 'error', title: t('focus.toast.loadFailed') })
  } finally {
    loading.value = false
  }
}
const current = computed(() => tasks.value[0] ?? null)
const upNext = computed(() => tasks.value.slice(1))

// ---- the Pomodoro and the timer ---------------------------------------------------------------
async function persist() {
  const s = state.value
  try {
    await focusApi.save({ phase: s.phase, round: s.round, running: s.running, left_seconds: Math.round(remaining(s, serverNow())), task_id: current.value?.id ?? null, pinned: pinned.value })
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
const timerOnCurrent = computed(() => !!current.value && timer.current?.task_id === current.value.id && !timer.current.elsewhere)
/**
 * M6.10 (dev note 3 of 155:26242): a finished focus round is booked to the current task — a time
 * entry with source pomodoro — when "Log focus rounds to the task" is on (the default).
 */
async function logRound(minutes: number) {
  const item = current.value
  if (!item || settings.value.log === false || minutes < 1) return
  try {
    await timeApi.log(props.workspace.slug, item.id, { minutes: Math.min(1440, Math.round(minutes)), source: 'pomodoro' })
  } catch {
    toast({ variant: 'error', title: t('timetrack.pomodoro.loggedFailed') })
  }
}
/** A short tone at a round's end (Web Audio, no file; quiet when off or not allowed). */
function chime() {
  if (settings.value.sound === false || typeof window === 'undefined') return
  try {
    const Ctx = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext
    if (!Ctx) return
    const ctx = new Ctx()
    const osc = ctx.createOscillator()
    const gain = ctx.createGain()
    osc.frequency.value = 880
    gain.gain.setValueAtTime(0.08, ctx.currentTime)
    gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.6)
    osc.connect(gain).connect(ctx.destination)
    osc.start()
    osc.stop(ctx.currentTime + 0.6)
    osc.onended = () => void ctx.close()
  } catch {
    // no sound is no failure
  }
}
function setState(next: PomodoroState) {
  state.value = next
  void persist()
}
function toggle() {
  setState(toggleRunning(state.value, serverNow()))
}
function skip() {
  if (state.value.phase === 'focus') skipBreak.value = !skipBreak.value
  else setState(nextPhase(state.value, settings.value, serverNow()))
}
watch(left, (value) => {
  if (value <= 0 && state.value.running) {
    if (state.value.phase === 'focus') void logRound(settings.value.focus)
    chime()
    const next = nextPhase(state.value, settings.value, serverNow(), skipBreak.value)
    setState(settings.value.auto_start === false ? { ...next, running: false } : next)
    skipBreak.value = false
  }
})

// ---- the current task -------------------------------------------------------------------------
async function complete() {
  const item = current.value
  if (!item) return
  done.value = item.id
  const before = tasks.value
  const wasTiming = timerOnCurrent.value
  try {
    if (wasTiming) await stopwatch.stop()
    await projectApi(item.workspace.slug).updateTask(item.id, item.version, { completed: true })
    tasks.value = tasks.value.filter((x) => x.id !== item.id)
    pinned.value = pinned.value.filter((id) => id !== item.id)
    void persist()
  } catch (error) {
    tasks.value = before
    toast({ variant: error instanceof HttpError && error.status === 409 ? 'info' : 'error', title: t(error instanceof HttpError && error.status === 409 ? 'project.toast.conflict' : 'toast.saveFailed') })
    if (error instanceof HttpError && error.status === 409) void load()
  } finally {
    done.value = null
  }
}
async function nextTask() {
  if (tasks.value.length < 2) return
  tasks.value = [...tasks.value.slice(1), tasks.value[0]!]
  void persist()
}

// ---- leaving ----------------------------------------------------------------------------------
async function exit() {
  try {
    await focusApi.save({ phase: null })
  } catch {
    // leaving anyway: the state stays, and the next focus picks it up
  }
  if (window.history.length > 1 && document.referrer.startsWith(window.location.origin)) window.history.back()
  else router.visit(`/w/${props.workspace.slug}`)
}
function onKey(event: KeyboardEvent) {
  if (event.key === 'Escape' && !event.defaultPrevented) {
    event.preventDefault()
    void exit()
  }
}
const column = ref<HTMLElement>()
onMounted(() => {
  document.addEventListener('keydown', onKey)
  void load()
  void nextTick(() => column.value?.querySelector<HTMLElement>('[data-testid="focus-toggle"]')?.focus())
})
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))

// ---- picking tasks (Figma 155:26173) ----------------------------------------------------------
const picking = ref(false)
const chosen = ref<string[]>([])
function openPick() {
  chosen.value = [...pinned.value]
  picking.value = true
}
function choose(id: string, on: boolean) {
  chosen.value = on ? [...chosen.value.filter((x) => x !== id), id].slice(0, 3) : chosen.value.filter((x) => x !== id)
}
async function savePick() {
  const before = pinned.value
  pinned.value = [...chosen.value]
  picking.value = false
  const picked = pinned.value.map((id) => mine.value.find((x) => x.id === id)).filter((x): x is DayItem => !!x)
  if (picked.length > 0) tasks.value = picked
  try {
    const s = state.value
    await focusApi.save({ phase: s.phase, round: s.round, running: s.running, left_seconds: Math.round(remaining(s, serverNow())), task_id: picked[0]?.id ?? null, pinned: pinned.value })
  } catch {
    pinned.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
    void load()
  }
}

// ---- what is shown ----------------------------------------------------------------------------
const reduced = ref(false)
onMounted(() => {
  const query = typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-reduced-motion: reduce)') : null
  const update = () => (reduced.value = appearance.reduceMotion === true || (appearance.reduceMotion === null && !!query?.matches))
  update()
  query?.addEventListener?.('change', update)
})
const RADIUS = 104
const CIRCUMFERENCE = 2 * Math.PI * RADIUS
const fraction = computed(() => {
  const total = phaseSeconds(state.value.phase, settings.value)
  return total > 0 ? Math.min(1, Math.max(0, left.value / total)) : 0
})
const phaseLabel = computed(() =>
  state.value.phase === 'focus'
    ? t('focus.phase.focus', { round: state.value.round, rounds: settings.value.rounds, focus: settings.value.focus, short: settings.value.short })
    : t(state.value.phase === 'long' ? 'focus.phase.long' : 'focus.phase.short', { minutes: state.value.phase === 'long' ? settings.value.long : settings.value.short }),
)
const pausedUntil = computed(() => {
  if (state.value.phase !== 'focus' || !state.value.running) return null
  const end = new Date(Date.now() + left.value * 1000)
  return new Intl.DateTimeFormat(locale.value === 'en' ? 'en-US' : locale.value, { hour: 'numeric', minute: '2-digit', timeZone: (page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone }).format(end)
})
const today = computed(() => new Intl.DateTimeFormat('en-CA', { timeZone: (page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone }).format(new Date()))
function meta(item: DayItem): string {
  const parts = [item.project?.name ?? t('focus.noProject')]
  const due = item.due_date ?? item.due_on ?? null
  const dueText = due === null ? null : due < today.value ? t('focus.overdue') : due === today.value ? t('focus.dueToday') : null
  const subs = item.subtasks && item.subtasks.total > 0 ? t('focus.subtasks', { done: item.subtasks.done, total: item.subtasks.total }) : null
  const running = timerOnCurrent.value && timer.current ? t('focus.timerRunning', { time: formatClock(elapsedSeconds(timer.current.started_at, clock.value)) }) : null
  return [...parts, dueText, subs, running].filter((x): x is string => !!x).join(' · ')
}
const primaryLabel = computed(() => (state.value.running ? t('focus.pause') : left.value < phaseSeconds(state.value.phase, settings.value) ? t('focus.resume') : t('focus.start')))
</script>

<template>
  <Head :title="t('focus.title')" />
  <div class="focus">
    <header class="focus__bar">
      <VtIcon name="target" :size="18" class="focus__mark" />
      <h1 class="focus__title">{{ t('focus.title') }}</h1>
      <span class="focus__spacer" />
      <p v-if="pausedUntil" class="focus__paused" data-testid="focus-paused">{{ t('focus.notificationsPaused', { time: pausedUntil }) }}</p>
      <VtButton variant="ghost" size="sm" icon="x" data-testid="focus-exit" aria-keyshortcuts="Escape" @click="exit">
        {{ t('focus.exit') }}<kbd class="focus__kbd" aria-hidden="true">{{ t('focus.escKey') }}</kbd>
      </VtButton>
    </header>

    <main id="main" ref="column" class="focus__column" tabindex="-1">
      <div class="ring" :class="{ 'is-reduced': reduced }" data-testid="pomodoro" role="timer" :aria-label="t('focus.ringLabel', { time: formatCountdown(left), phase: phaseLabel })">
        <svg class="ring__svg" viewBox="0 0 220 220" aria-hidden="true" focusable="false">
          <circle class="ring__track" cx="110" cy="110" :r="RADIUS" />
          <circle
            v-if="!reduced"
            class="ring__arc"
            cx="110"
            cy="110"
            :r="RADIUS"
            :stroke-dasharray="CIRCUMFERENCE"
            :stroke-dashoffset="CIRCUMFERENCE * (1 - fraction)"
            transform="rotate(-90 110 110)"
          />
        </svg>
        <div class="ring__text" aria-hidden="true">
          <span class="ring__time" data-testid="pomodoro-time">{{ formatCountdown(left) }}</span>
          <span class="ring__phase" data-testid="pomodoro-phase">{{ phaseLabel }}</span>
        </div>
      </div>

      <div class="focus__controls">
        <VtButton variant="secondary" :icon="state.running ? 'pause' : 'timer'" data-testid="focus-toggle" @click="toggle">{{ primaryLabel }}</VtButton>
        <VtPopover v-if="ready" v-model:open="settingsOpen" :label="t('timetrack.pomodoro.open')" placement="bottom-start">
          <template #trigger
            ><span class="focus__gear" :title="t('timetrack.pomodoro.open')" data-testid="pomodoro-open"><VtIcon name="sliders" :size="16" /><span class="focus__sr">{{ t('timetrack.pomodoro.open') }}</span></span></template
          >
          <PomodoroSettings v-if="settingsOpen" :settings="settings" @change="changeSettings" />
        </VtPopover>
        <VtButton variant="ghost" data-testid="focus-skip" :aria-pressed="state.phase === 'focus' ? (skipBreak ? 'true' : 'false') : undefined" @click="skip">
          {{ state.phase === 'focus' && skipBreak ? t('focus.keepBreak') : t('focus.skipBreak') }}
        </VtButton>
      </div>

      <p v-if="loading" class="focus__state">{{ t('project.loading') }}</p>
      <section v-else-if="current" class="card" :class="{ 'is-done': done === current.id }" data-testid="focus-current" :aria-label="t('focus.current')">
        <div class="card__head">
          <span class="card__check" aria-hidden="true"><VtIcon v-if="done === current.id" name="check" :size="14" /></span>
          <h2 class="card__title">{{ current.title }}</h2>
        </div>
        <p class="card__meta">{{ meta(current) }}</p>
        <div class="card__actions">
          <VtButton icon="check" data-testid="focus-complete" :disabled="done !== null" @click="complete">{{ t('focus.complete') }}</VtButton>
          <VtButton variant="secondary" data-testid="focus-next" :disabled="upNext.length === 0" @click="nextTask">{{ t('focus.next') }}</VtButton>
        </div>
      </section>
      <div v-else-if="ready" class="empty" data-testid="focus-empty">
        <VtIcon name="target" :size="24" class="empty__icon" />
        <h2 class="empty__title">{{ t('timetrack.focus.emptyTitle') }}</h2>
        <p class="empty__text">{{ t('timetrack.focus.emptyText') }}</p>
        <div class="empty__actions">
          <VtButton icon="plus" data-testid="focus-pick" @click="openPick">{{ t('timetrack.focus.pick') }}</VtButton>
          <VtButton variant="ghost" icon="x" @click="exit">{{ t('focus.exit') }}</VtButton>
        </div>
      </div>

      <section v-if="upNext.length > 0" class="next" :aria-labelledby="'focus-next-title'">
        <h2 id="focus-next-title" class="next__title">{{ t('focus.upNext') }}</h2>
        <ul class="next__list">
          <li v-for="item in upNext" :key="item.id" class="next__item" data-testid="focus-upnext">
            <span class="next__dot" aria-hidden="true" />
            <span class="next__name">{{ item.title }}</span>
          </li>
        </ul>
      </section>
    </main>
    <VtModal v-if="ready" :open="picking" :title="t('timetrack.focus.pickTitle')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (picking = v)">
      <div class="pick__head">
        <p class="pick__hint">{{ t('timetrack.focus.pickHint') }}</p>
        <span class="pick__count" aria-live="polite">{{ t('timetrack.focus.pickCount', { count: chosen.length }) }}</span>
      </div>
      <ul v-if="mine.length > 0" class="pick__list" data-testid="focus-pick-list">
        <li v-for="item in mine" :key="item.id">
          <VtCheckbox :model-value="chosen.includes(item.id)" :disabled="!chosen.includes(item.id) && chosen.length >= 3" :data-testid="`focus-pick-${item.id}`" @update:model-value="(v: boolean) => choose(item.id, v)">{{ item.title }}</VtCheckbox>
        </li>
      </ul>
      <p v-else class="pick__hint">{{ t('timetrack.focus.pickNone') }}</p>
      <template #footer>
        <VtButton variant="ghost" @click="picking = false">{{ t('timetrack.form.cancel') }}</VtButton>
        <VtButton :disabled="chosen.length === 0" data-testid="focus-pick-save" @click="savePick">{{ t('timetrack.focus.pickSave') }}</VtButton>
      </template>
    </VtModal>
    <VtToast position="bottom-center" :max="3" dismiss-on-escape :close-label="t('shell.dismiss')" :more-label="(count: number) => t('shell.toastMore', { count })" />
  </div>
</template>

<style scoped>
.focus__gear {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.focus__gear:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.focus__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.empty {
  display: grid;
  justify-items: center;
  gap: var(--vt-space-2);
  width: 100%;
  padding: var(--vt-space-6) var(--vt-space-4);
  border: 1px dashed var(--vt-border-strong);
  border-radius: var(--vt-radius-lg);
  text-align: center;
}
.empty__icon {
  color: var(--vt-text-secondary);
}
.empty__title {
  margin: 0;
  font: var(--vt-type-heading-h3);
}
.empty__text {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.empty__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: var(--vt-space-3);
  margin-top: var(--vt-space-2);
}
.pick__head {
  display: flex;
  justify-content: space-between;
  gap: var(--vt-space-3);
}
.pick__hint,
.pick__count {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.pick__list {
  display: grid;
  gap: var(--vt-space-2);
  max-height: 50vh;
  margin: var(--vt-space-3) 0 0;
  padding: 0;
  overflow: auto;
  list-style: none;
}
.focus {
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  min-height: 100vh;
  padding: var(--vt-space-6) var(--vt-space-10) var(--vt-space-14);
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
}
.focus__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
}
.focus__mark {
  color: var(--vt-app-task);
}
.focus__title {
  margin: 0;
  font: var(--vt-type-heading-h2);
}
.focus__spacer {
  flex: 1;
}
.focus__paused {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.focus__kbd {
  margin-left: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.focus__column {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--vt-space-7);
  width: 100%;
  max-width: calc(var(--vt-space-14) * 11 + var(--vt-space-6));
  margin: var(--vt-space-12) auto 0;
  outline: none;
}
.ring {
  position: relative;
  width: calc(var(--vt-space-14) * 3 + var(--vt-space-12));
  max-width: 70vw;
  aspect-ratio: 1;
}
.ring__svg {
  display: block;
  width: 100%;
  height: 100%;
}
.ring__track,
.ring__arc {
  fill: none;
  stroke-width: 8;
}
.ring__track {
  stroke: var(--vt-surface-3);
}
.ring__arc {
  stroke: var(--vt-app-task);
  stroke-linecap: round;
}
.ring__text {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: calc(var(--vt-space-1) / 2);
  text-align: center;
}
.ring__time {
  font: var(--vt-type-display-l);
  font-variant-numeric: tabular-nums;
}
.ring__phase {
  max-width: 80%;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.focus__controls {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: var(--vt-space-2);
}
.focus__state {
  margin: 0;
  color: var(--vt-text-secondary);
}
.card {
  box-sizing: border-box;
  display: grid;
  gap: var(--vt-space-3);
  width: 100%;
  padding: var(--vt-space-6);
  border: 1px solid var(--vt-app-task);
  border-radius: var(--vt-radius-xl);
  background: var(--vt-bg-raised);
}
.card.is-done {
  animation: done var(--vt-motion-base-duration) var(--vt-motion-base-easing);
}
@keyframes done {
  from { opacity: 1; transform: none; }
  to { opacity: 0.4; transform: translateY(calc(-1 * var(--vt-space-2))); }
}
@media (prefers-reduced-motion: reduce) {
  .card.is-done {
    animation: none;
  }
}
:global(:root[data-motion='reduce']) .card.is-done {
  animation: none;
}
.card__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
}
.card__check {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: calc(var(--vt-space-5) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-5) + var(--vt-space-1) / 2);
  border: 1.5px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
}
.card__title {
  min-width: 0;
  margin: 0;
  overflow-wrap: anywhere;
  font: var(--vt-type-heading-h2);
}
.card__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.next {
  display: grid;
  gap: var(--vt-space-2);
  width: 100%;
}
.next__title {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.next__list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.next__item {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.next__dot {
  flex: none;
  width: var(--vt-space-4);
  height: var(--vt-space-4);
  border: 1.5px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
}
.next__name {
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
@media (max-width: 767.98px) {
  .focus {
    padding: var(--vt-space-4) var(--vt-space-4) var(--vt-space-8);
  }
  .focus__column {
    margin-top: var(--vt-space-6);
  }
  .card {
    padding: var(--vt-space-4);
  }
}
</style>
