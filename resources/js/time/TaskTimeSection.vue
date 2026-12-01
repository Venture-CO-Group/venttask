<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, ref, watch } from 'vue'
import { VtAvatar, VtButton, VtIcon, VtProgressBar } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { useContextMenu } from '@/composables/useContextMenu'
import { shortDate, utcToZoned, addDaysIso } from '@/project/dates'
import { elapsedSeconds, timer, useNow, useTimer } from './timer'
import { formatClock, formatDuration, formatDurationLong } from './duration'
import { timeApi, type EntryInput, type MyTimer, type TaskTimeSummary, type TimeEntry } from './api'

// M6.10: the dialogs are their own chunks (the panel opens on My Day — its budget).
const TimeEntryDialog = defineAsyncComponent(() => import('./TimeEntryDialog.vue'))
const TimeExportDialog = defineAsyncComponent(() => import('./TimeExportDialog.vue'))

/**
 * M6.4 T5 (Figma 142:22500) and M6.10 (Figma 155:25889, 155:25963, 155:26037, 155:26137; dev notes
 * 155:26242): the panel's time section — "Logged … · est …", Start / Stop, "Add time", "CSV"; the
 * entries with date · source and a ··· menu (Edit entry — mine, or anyone's for a workspace admin;
 * Delete entry — mine, with a 10 s Undo); the running one live. When my timer runs in another of
 * my workspaces, starting here shows the warning block: "Stop it & start here" / "Open it".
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
const { start, stop, takeOver } = useTimer()
const menu = useContextMenu()
const ready = ref(false)
onMounted(() => void loadNamespace('timetrack').catch(() => undefined).then(() => (ready.value = true)))

const runsHere = computed(() => timer.current?.task_id === props.task.id && !timer.current.elsewhere)
const total = computed(() => props.summary?.total_minutes ?? 0)
const estimate = computed(() => props.summary?.estimate_minutes ?? null)
const heading = computed(() =>
  estimate.value === null ? t('timetrack.logged', { logged: formatDuration(total.value, t) }) : t('timetrack.loggedOf', { logged: formatDuration(total.value, t), estimate: formatDuration(estimate.value, t) }),
)
const canLog = computed(() => props.summary?.can_log ?? false)

function toggle() {
  if (runsHere.value) void stop()
  else void start(props.slug, props.task, true)
}

// ---- running elsewhere (Figma 155:26137) ---------------------------------------------------------
const conflict = computed(() => timer.conflict?.taskId === props.task.id)
const mine = ref<MyTimer | null>(null)
watch(
  conflict,
  async (on) => {
    mine.value = null
    if (!on) return
    try {
      mine.value = (await timeApi.mine()).data
    } catch {
      // the block still offers the switch, without the name
    }
  },
  { immediate: true },
)
const elsewhereTitle = computed(() => {
  const time = mine.value ? formatClock(elapsedSeconds(mine.value.started_at, now.value)) : ''
  return mine.value?.workspace ? t('timetrack.elsewhere.title', { workspace: mine.value.workspace.name, time }) : t('timetrack.elsewhere.titleUnknown', { time })
})
const elsewhereHref = computed(() => (mine.value?.workspace && mine.value.task_id ? `/w/${mine.value.workspace.slug}?task=${mine.value.task_id}` : mine.value?.workspace ? `/w/${mine.value.workspace.slug}` : null))

// ---- entries ------------------------------------------------------------------------------------
const dialog = ref<{ entry: TimeEntry | null } | null>(null)
const exporting = ref(false)
async function saved(input: EntryInput, minutes: number) {
  const entry = dialog.value?.entry ?? null
  dialog.value = null
  if (entry) await props.update(entry, input, minutes)
  else await props.log(input, minutes)
}
async function discard(entry: TimeEntry) {
  if (entry.running && runsHere.value) timer.current = null
  await props.remove(entry)
}
function openMenu(event: MouseEvent, entry: TimeEntry) {
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  const items = [
    ...(entry.can_edit ?? entry.mine ? [{ key: 'edit', label: t('timetrack.editEntry'), icon: 'edit' as const, testid: 'time-entry-edit' }] : []),
    ...(entry.can_delete ?? entry.mine ? [{ key: 'delete', label: t('timetrack.deleteEntry'), icon: 'trash' as const, danger: true, testid: 'time-entry-delete' }] : []),
  ]
  menu.openAt(box.right, box.bottom + 4, items, (item) => {
    if (item.key === 'edit') dialog.value = { entry }
    else void discard(entry)
  }, button, { align: 'end', label: t('timetrack.more') })
}

const time = (iso: string) => new Intl.DateTimeFormat(props.locale, { hour: 'numeric', minute: '2-digit', timeZone: props.timeZone }).format(new Date(iso))
function dayName(day: string): string {
  if (day === props.today) return t('time.entry.today')
  if (day === addDaysIso(props.today, -1)) return t('time.entry.yesterday')
  return shortDate(day, props.locale)
}
function meta(entry: TimeEntry): string {
  const day = dayName(entry.started_at ? utcToZoned(entry.started_at, props.timeZone).date : entry.spent_on)
  return t('timetrack.meta', { day, source: t(`timetrack.source.${entry.source}`) })
}
const runningEntry = computed(() => props.summary?.running ?? null)
const others = computed(() => (props.summary?.entries ?? []).filter((e) => !e.running))
const hasMenu = (entry: TimeEntry) => (entry.can_edit ?? entry.mine) || (entry.can_delete ?? entry.mine)
</script>

<template>
  <section v-if="ready" class="time" :aria-label="t('time.section.label')" data-testid="time-section">
    <div class="time__head">
      <h3 class="time__title" data-testid="time-heading">{{ heading }}</h3>
      <span class="time__spacer" />
      <VtButton
        v-if="canLog"
        size="sm"
        :variant="runsHere ? 'primary' : 'ghost'"
        :icon="runsHere ? 'pause' : 'timer'"
        data-testid="timer-toggle"
        :aria-pressed="runsHere ? 'true' : 'false'"
        aria-keyshortcuts="T"
        @click="toggle"
      >
        {{ runsHere ? t('time.timer.stopShort') : t('time.timer.start') }}
      </VtButton>
      <VtButton v-if="canLog" size="sm" variant="secondary" icon="plus" data-testid="time-add" @click="dialog = { entry: null }">{{ t('timetrack.addTime') }}</VtButton>
      <VtButton size="sm" variant="ghost" icon="download" :aria-label="t('timetrack.csvLabel')" :title="t('timetrack.csvLabel')" data-testid="time-export" @click="exporting = true">{{ t('timetrack.csv') }}</VtButton>
    </div>
    <VtProgressBar
      v-if="estimate !== null && estimate > 0"
      class="time__bar"
      :value="Math.min(total, estimate)"
      :max="estimate"
      :tone="total > estimate ? 'warning' : 'accent'"
      :label="t('time.section.progress')"
      :value-text="t('time.section.progressValue', { logged: formatDurationLong(total, t), estimate: formatDurationLong(estimate, t) })"
    />

    <div v-if="conflict" class="elsewhere" role="alert" data-testid="timer-elsewhere">
      <p class="elsewhere__title"><VtIcon name="timer" :size="16" />{{ elsewhereTitle }}</p>
      <p class="elsewhere__text">{{ t('timetrack.elsewhere.text', { title: task.title }) }}</p>
      <div class="elsewhere__actions">
        <VtButton size="sm" data-testid="timer-take-over" @click="takeOver(slug, task)">{{ t('timetrack.elsewhere.stopAndStart') }}</VtButton>
        <a v-if="elsewhereHref" class="elsewhere__open" :href="elsewhereHref" data-testid="timer-elsewhere-open"><VtIcon name="external" :size="14" />{{ t('timetrack.elsewhere.open') }}</a>
      </div>
    </div>

    <ul class="time__list">
      <li v-if="runningEntry" class="entry is-running" data-testid="time-entry-running">
        <VtAvatar :name="runningEntry.name" size="xs" alt="" />
        <span class="entry__text">
          <span class="entry__title">{{ runningEntry.note ?? runningEntry.name }}</span>
          <span class="entry__meta">{{ runningEntry.started_at ? t('time.entry.since', { day: dayName(utcToZoned(runningEntry.started_at, timeZone).date), from: time(runningEntry.started_at) }) : '' }}</span>
        </span>
        <span class="entry__amount is-live" role="timer">{{ runningEntry.started_at ? formatClock(elapsedSeconds(runningEntry.started_at, now)) : '' }}</span>
        <button type="button" class="entry__icon" :aria-label="t('time.entry.discard')" :title="t('time.entry.discard')" @click="discard(runningEntry)"><VtIcon name="trash" :size="12" /></button>
      </li>
      <li v-for="entry in others" :key="entry.id" class="entry" data-testid="time-entry">
        <VtAvatar :name="entry.name" size="xs" :alt="entry.name" :title="entry.name" />
        <span class="entry__text">
          <span class="entry__title">{{ entry.note ?? entry.name }}</span>
          <span class="entry__meta">{{ meta(entry) }}</span>
        </span>
        <span class="entry__amount" :aria-label="formatDurationLong(entry.minutes ?? 0, t)">{{ formatDuration(entry.minutes ?? 0, t) }}</span>
        <button v-if="hasMenu(entry)" type="button" class="entry__icon" aria-haspopup="menu" :aria-label="t('timetrack.more')" :title="t('timetrack.more')" data-testid="time-entry-more" @click="openMenu($event, entry)">
          <VtIcon name="more" :size="14" />
        </button>
        <span v-else class="entry__gap" aria-hidden="true" />
      </li>
      <li v-if="!runningEntry && others.length === 0" class="time__empty">{{ t('time.section.empty') }}</li>
    </ul>

    <TimeEntryDialog v-if="dialog" :open="!!dialog" :today="today" :time-zone="timeZone" :entry="dialog.entry" @save="saved" @close="dialog = null" />
    <TimeExportDialog
      v-if="exporting"
      :open="exporting"
      :slug="slug"
      :task-id="task.id"
      :project-id="projectId"
      :workspace-admin="summary?.workspace_admin ?? false"
      :today="today"
      initial-scope="task"
      @close="exporting = false"
    />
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
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.time__bar {
  width: 100%;
}
.time__spacer {
  flex: 1;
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
  gap: var(--vt-space-3);
  min-height: var(--vt-space-10);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.entry.is-running {
  background: var(--vt-accent-soft);
}
.entry__text {
  display: grid;
  flex: 1;
  min-width: 0;
}
.entry__title,
.entry__meta {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.entry__title {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.entry__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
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
.entry__gap {
  flex: none;
  width: var(--vt-space-6);
}
.entry__icon:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.entry__icon:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.time__empty {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.elsewhere {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3) var(--vt-space-4);
  border-radius: var(--vt-radius-md);
  background: var(--vt-status-warning-soft);
}
.elsewhere__title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-warning);
  font: var(--vt-type-body-s-medium);
}
.elsewhere__text {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.elsewhere__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-4);
}
.elsewhere__open {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-6);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  text-decoration: none;
}
.elsewhere__open:hover {
  color: var(--vt-accent);
}
.elsewhere__open:focus-visible {
  border-radius: var(--vt-radius-sm);
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
</style>
