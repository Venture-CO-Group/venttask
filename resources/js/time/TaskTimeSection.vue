<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtAvatar, VtButton, VtIcon, VtPopover, VtProgressBar } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { shortDate, utcToZoned, addDaysIso } from '@/project/dates'
import { elapsedSeconds, timer, useNow, useTimer } from './timer'
import { formatClock, formatDuration, formatDurationLong } from './duration'
import TimeEntryForm from './TimeEntryForm.vue'
import { timeApi, type EntryInput, type TaskTimeSummary, type TimeEntry } from './api'

/**
 * M6.4 T5 (Figma 142:22500, dev notes 1–2): the panel's time section — logged of the estimate with a
 * bar, Start / Stop, Add time; my entries (everyone's for the project admin), the running one live.
 * The author edits and deletes their own (Undo); the CSV is formula-safe on the server.
 */
const props = defineProps<{
  slug: string
  task: { id: string; title: string }
  projectId: string | null
  summary: TaskTimeSummary | null
  today: string
  locale: string
  timeZone?: string
  log: (input: EntryInput, minutes: number) => Promise<boolean>
  update: (entry: TimeEntry, input: EntryInput, minutes: number | null) => Promise<boolean>
  remove: (entry: TimeEntry) => Promise<void>
}>()
const { t } = useI18n()
const now = useNow()
const { toggle } = useTimer()

const runsHere = computed(() => timer.current?.task_id === props.task.id && !timer.current.elsewhere)
const total = computed(() => props.summary?.total_minutes ?? 0)
const estimate = computed(() => props.summary?.estimate_minutes ?? null)
const heading = computed(() =>
  estimate.value === null ? t('time.section.title', { logged: formatDuration(total.value, t) }) : t('time.section.titleOf', { logged: formatDuration(total.value, t), estimate: formatDuration(estimate.value, t) }),
)
const canLog = computed(() => props.summary?.can_log ?? false)

const adding = ref(false)
const editing = ref<string | null>(null)
async function add(input: EntryInput, minutes: number) {
  if (await props.log(input, minutes)) adding.value = false
}
async function save(entry: TimeEntry, input: EntryInput, minutes: number) {
  editing.value = null
  await props.update(entry, input, minutes)
}
async function discard(entry: TimeEntry) {
  editing.value = null
  if (entry.running && runsHere.value) timer.current = null
  await props.remove(entry)
}

const time = (iso: string) => new Intl.DateTimeFormat(props.locale, { hour: 'numeric', minute: '2-digit', timeZone: props.timeZone }).format(new Date(iso))
function dayName(day: string): string {
  if (day === props.today) return t('time.entry.today')
  if (day === addDaysIso(props.today, -1)) return t('time.entry.yesterday')
  return shortDate(day, props.locale)
}
function label(entry: TimeEntry): string {
  const day = dayName(entry.started_at ? utcToZoned(entry.started_at, props.timeZone).date : entry.spent_on)
  const when = entry.running && entry.started_at
    ? t('time.entry.since', { day, from: time(entry.started_at) })
    : entry.started_at && entry.ended_at ? t('time.entry.range', { day, from: time(entry.started_at), to: time(entry.ended_at) }) : day
  return entry.note ? t('time.entry.withNote', { when, note: entry.note }) : when
}
const runningEntry = computed(() => props.summary?.running ?? null)
const others = computed(() => (props.summary?.entries ?? []).filter((e) => !e.running))
const exportHref = computed(() => timeApi.exportUrl(props.slug, props.summary?.sees_all ? props.projectId : null))
</script>

<template>
  <section class="time" :aria-label="t('time.section.label')" data-testid="time-section">
    <div class="time__head">
      <h3 class="time__title">{{ heading }}</h3>
      <VtProgressBar
        v-if="estimate !== null && estimate > 0"
        class="time__bar"
        :value="Math.min(total, estimate)"
        :max="estimate"
        :tone="total > estimate ? 'warning' : 'accent'"
        :label="t('time.section.progress')"
        :value-text="t('time.section.progressValue', { logged: formatDurationLong(total, t), estimate: formatDurationLong(estimate, t) })"
      />
      <span class="time__spacer" />
      <VtButton
        v-if="canLog"
        size="sm"
        :variant="runsHere ? 'primary' : 'secondary'"
        :icon="runsHere ? 'pause' : 'timer'"
        data-testid="timer-toggle"
        :aria-pressed="runsHere ? 'true' : 'false'"
        aria-keyshortcuts="T"
        @click="toggle(slug, task)"
      >
        {{ runsHere ? t('time.timer.stopShort') : t('time.timer.start') }}
      </VtButton>
      <VtPopover v-if="canLog" v-model:open="adding" :label="t('time.form.title', { title: task.title })" placement="bottom-end">
        <template #trigger><span class="time__add" data-testid="time-add"><VtIcon name="plus" :size="16" />{{ t('time.form.addTime') }}</span></template>
        <TimeEntryForm v-if="adding" :today="today" :time-zone="timeZone" @save="add" @cancel="adding = false" />
      </VtPopover>
    </div>

    <ul class="time__list">
      <li v-if="runningEntry" class="entry is-running" data-testid="time-entry-running">
        <VtAvatar :name="runningEntry.name" size="xs" alt="" />
        <span class="entry__label">{{ label(runningEntry) }}</span>
        <span class="entry__amount is-live" role="timer">{{ runningEntry.started_at ? formatClock(elapsedSeconds(runningEntry.started_at, now)) : '' }}</span>
        <button type="button" class="entry__icon" :aria-label="t('time.entry.discard')" :title="t('time.entry.discard')" @click="discard(runningEntry)"><VtIcon name="trash" :size="12" /></button>
      </li>
      <li v-for="entry in others" :key="entry.id" class="entry" data-testid="time-entry">
        <VtAvatar :name="entry.name" size="xs" :alt="entry.name" :title="entry.name" />
        <span class="entry__label">{{ label(entry) }}</span>
        <span class="entry__amount" :aria-label="formatDurationLong(entry.minutes ?? 0, t)">{{ formatDuration(entry.minutes ?? 0, t) }}</span>
        <template v-if="entry.mine">
          <VtPopover :open="editing === entry.id" :label="t('time.entry.edit')" placement="bottom-end" @update:open="(v: boolean) => (editing = v ? entry.id : null)">
            <template #trigger><span class="entry__icon" data-testid="time-entry-edit"><VtIcon name="edit" :size="12" /><span class="entry__sr">{{ t('time.entry.edit') }}</span></span></template>
            <TimeEntryForm v-if="editing === entry.id" :today="today" :time-zone="timeZone" :entry="entry" @save="(input, minutes) => save(entry, input, minutes)" @cancel="editing = null" />
          </VtPopover>
          <button type="button" class="entry__icon" data-testid="time-entry-delete" :aria-label="t('time.entry.delete')" :title="t('time.entry.delete')" @click="discard(entry)"><VtIcon name="trash" :size="12" /></button>
        </template>
      </li>
      <li v-if="!runningEntry && others.length === 0" class="time__empty">{{ t('time.section.empty') }}</li>
    </ul>
    <a v-if="others.length > 0" class="time__export" :href="exportHref" download data-testid="time-export">
      <VtIcon name="download" :size="14" />{{ summary?.sees_all ? t('time.export.project') : t('time.export.mine') }}
    </a>
  </section>
</template>

<style scoped>
.time {
  display: grid;
  gap: var(--vt-space-2);
}
.time__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-8);
}
.time__title {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
}
.time__bar {
  width: calc(var(--vt-space-14) * 3 + var(--vt-space-4));
  max-width: 40%;
}
.time__spacer {
  flex: 1;
}
.time__add {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-1) var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.time__add:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.time__list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.entry {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-8);
  padding: var(--vt-space-1) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.entry.is-running {
  background: var(--vt-accent-soft);
}
.entry__label {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.entry__amount {
  flex: none;
  color: var(--vt-text-primary);
  font: var(--vt-type-mono-s);
  font-variant-numeric: tabular-nums;
}
.entry__icon {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.entry__icon:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.entry__icon:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.entry__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.time__empty {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.time__export {
  display: inline-flex;
  align-items: center;
  justify-self: start;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-6);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-decoration: none;
}
.time__export:hover {
  color: var(--vt-text-primary);
}
.time__export:focus-visible {
  border-radius: var(--vt-radius-sm);
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
</style>
