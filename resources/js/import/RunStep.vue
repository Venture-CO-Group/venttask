<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { VtButton, VtIcon, VtProgressBar } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { ImportRun } from './api'

/**
 * Steps 5–6 (spec 11.2, Figma 118:9344 running, 118:9633 report): progress while it runs — the
 * page may be closed meanwhile — then what arrived, file by file, with the count check first.
 */
const props = defineProps<{
  run: ImportRun
  slug: string
  changedSince: number
  onCancel: () => void
  onUndo: () => void
  onLog: () => void
  onMore: () => void
}>()
const { t, locale } = useI18n()

const running = computed(() => props.run.status === 'queued' || props.run.status === 'running')
const percent = computed(() => {
  const p = props.run.progress
  return p && p.total > 0 ? Math.min(100, Math.round((p.done / p.total) * 100)) : 0
})
const files = computed(() => props.run.report?.files ?? [])
const totals = computed(() => ({
  projects: files.value.length,
  tasks: files.value.reduce((n, f) => n + f.created + f.updated + f.unchanged + f.linked - f.subtasks, 0),
  subtasks: files.value.reduce((n, f) => n + f.subtasks, 0),
  warnings: props.run.report?.warnings.length ?? 0,
}))
// The first line of the report is always the count check against the source (uiux 5.10).
const arrived = (f: (typeof files.value)[number]) => f.created + f.updated + f.unchanged + f.linked
const until = computed(() => (props.run.undo_until ? new Intl.DateTimeFormat(locale.value, { month: 'short', day: 'numeric' }).format(new Date(props.run.undo_until)) : ''))
// M6.13 (H55 (5)): the Asana CSV's "Actual time" totals, logged as one entry each in my name.
const actual = computed(() => ({
  count: files.value.reduce((n, f) => n + (f.actual_time ?? 0), 0),
  hours: new Intl.NumberFormat(locale.value, { maximumFractionDigits: 1 }).format(files.value.reduce((n, f) => n + (f.actual_minutes ?? 0), 0) / 60),
}))
const canUndo = computed(() => props.run.undo_until !== null && new Date(props.run.undo_until).getTime() > Date.now() && props.run.status !== 'undone')
</script>

<template>
  <section v-if="running" class="card" aria-live="polite">
    <div class="head">
      <p class="big">{{ t('import.run.percent', { percent }) }}</p>
      <p class="muted">{{ run.progress ? t('import.run.progress', { file: run.progress.file, done: run.progress.done, total: run.progress.total }) : t('import.run.waiting') }}</p>
      <VtButton variant="ghost" :disabled="run.cancel_requested" @click="onCancel">{{ run.cancel_requested ? t('import.run.cancelling') : t('import.run.cancel') }}</VtButton>
    </div>
    <VtProgressBar :value="percent" :max="100" :label="t('import.run.progressLabel')" />
    <p class="muted">{{ t('import.run.leave') }}</p>
  </section>

  <template v-else>
    <p v-if="run.status === 'failed'" class="note note--bad" role="alert"><VtIcon name="alert" :size="16" />{{ t('import.run.failed') }}</p>
    <p v-if="run.status === 'cancelled'" class="note" role="status"><VtIcon name="info" :size="16" />{{ t('import.run.cancelled') }}</p>
    <p v-if="run.status === 'undone'" class="note" role="status"><VtIcon name="info" :size="16" />{{ t('import.report.undone') }}</p>
    <dl class="tiles">
      <div v-for="(value, key) in totals" :key="key" class="tile">
        <dd class="tile__value" :class="{ 'is-warn': key === 'warnings' && value > 0 }">{{ new Intl.NumberFormat(locale).format(value) }}</dd>
        <dt class="muted">{{ t(`import.report.${key}`) }}</dt>
      </div>
    </dl>
    <div class="scroll">
      <table class="tbl">
        <thead>
          <tr>
            <th scope="col">{{ t('import.report.project') }}</th>
            <th scope="col">{{ t('import.report.source') }}</th>
            <th scope="col">{{ t('import.report.tasks') }}</th>
            <th scope="col">{{ t('import.report.matches') }}</th>
            <th scope="col"><span class="sr">{{ t('import.report.open') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="file in files" :key="file.file_id">
            <td>{{ file.project }} <span class="badge">{{ file.project_new ? t('import.report.new') : t('import.report.updated') }}</span></td>
            <td>{{ file.file }}</td>
            <td>{{ t('import.report.tasksValue', { tasks: arrived(file) - file.subtasks, subtasks: file.subtasks }) }}</td>
            <td><span class="badge" :class="arrived(file) === file.selected ? 'badge--ok' : 'badge--bad'">{{ t('import.report.matchValue', { arrived: arrived(file), source: file.selected }) }}</span></td>
            <td><Link v-if="file.project_id && run.status !== 'undone'" :href="`/w/${slug}/p/${file.project_id}`">{{ t('import.report.open') }}</Link></td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-if="actual.count > 0" class="note" role="status" data-testid="import-actual-time"><VtIcon name="clock" :size="16" />{{ t('import.report.actualTime', actual) }}</p>
    <section v-if="(run.report?.warnings.length ?? 0) > 0" class="card" aria-labelledby="im-warn">
      <h2 id="im-warn" class="card__title">{{ t('import.report.warningsTitle', { count: run.report?.warnings.length ?? 0 }) }}</h2>
      <ul class="warn">
        <li v-for="w in run.report?.warnings" :key="w.code"><VtIcon name="alert" :size="16" />{{ t(`import.warnings.${w.code}`, { count: w.count }) }}</li>
      </ul>
    </section>
    <section class="card card--row">
      <span>
        <span class="card__title">{{ t('import.report.notExpected') }}</span>
        <span class="muted">{{ canUndo ? t('import.report.undoUntil', { date: until }) : t('import.report.undoGone') }}</span>
      </span>
      <span class="actions">
        <VtButton v-if="run.has_log" variant="ghost" icon="download" @click="onLog">{{ t('import.report.log') }}</VtButton>
        <VtButton v-if="canUndo" variant="ghost" @click="onUndo">{{ t('import.report.undo') }}</VtButton>
        <VtButton variant="ghost" icon="plus" @click="onMore">{{ t('import.report.more') }}</VtButton>
      </span>
    </section>
  </template>
</template>

<style scoped>
.card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.card--row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
}
.card__title {
  display: block;
  margin: 0;
  font: var(--vt-type-body-m-medium);
}
.head {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--vt-space-3);
}
.big {
  margin: 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.muted {
  display: block;
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.note {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  padding: var(--vt-space-3) var(--vt-space-4);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-md);
  font: var(--vt-type-body-s);
}
.note--bad {
  border-color: var(--vt-status-danger);
}
.tiles {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 2), 1fr));
  gap: var(--vt-space-3);
  margin: 0;
}
.tile {
  display: flex;
  flex-direction: column;
  padding: var(--vt-space-3) var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.tile__value {
  margin: 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.tile__value.is-warn {
  color: var(--vt-status-warning);
}
.scroll {
  /* The visually hidden header text stays inside the scroller (it is positioned absolutely). */
  position: relative;
  max-width: 100%;
  overflow-x: auto;
}
.tbl {
  width: 100%;
  border-collapse: collapse;
  border: 1px solid var(--vt-border-subtle);
  background: var(--vt-surface-1);
  font: var(--vt-type-body-s);
}
.tbl th {
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-align: start;
  text-transform: uppercase;
  white-space: nowrap;
}
.tbl td {
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
  white-space: nowrap;
}
.badge {
  padding: 0 var(--vt-space-2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.badge--ok {
  border-color: var(--vt-status-success);
  color: var(--vt-status-success);
}
.badge--bad {
  border-color: var(--vt-status-warning);
  color: var(--vt-status-warning);
}
.warn {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
  font: var(--vt-type-body-s);
}
.warn li {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
</style>
