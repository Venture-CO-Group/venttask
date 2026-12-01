<script setup lang="ts">
import ViewLoadError from '@/components/ViewLoadError.vue'
import { computed, onMounted, ref, watch } from 'vue'
import { VtBadge, VtButton, VtEmptyState, VtHorizontalBarChart, VtKpiCard, VtSkeleton, useToast, type VtHorizontalBarDatum } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { shortDate } from '@/project/dates'
import { hours } from '@/workload/workload'
import { dashboardApi, type DashboardData, type DashboardPersonCount } from './api'
import { gridLines, linePoints, niceMax } from './chart'

/**
 * M6.3 N9 — the Dashboard (Figma 141:21924 + dev notes): KPIs, burn-up (scope vs done, daily),
 * open by assignee, milestones; then by section (by project at workspace level), overdue by
 * assignee, estimated vs logged (empty until M6.4). Colours only from the chart / status tokens;
 * every value also as text; the burn-up has a table view. Its own chunk (loaded with the tab).
 */
const props = defineProps<{
  slug: string
  /** One project's Dashboard; null: the workspace's. */
  projectId: string | null
  locale: string
}>()

const { t } = useI18n()
const { toast } = useToast()
const data = ref<DashboardData | null>(null)
const failed = ref(false)
const asTable = ref(false)

async function load() {
  failed.value = false
  try {
    data.value = (await dashboardApi(props.slug).load(props.projectId)).data
  } catch {
    failed.value = true
    toast({ variant: 'error', title: t('dashboard.loadFailed') })
  }
}
onMounted(load)
watch(() => props.projectId, () => void load())
defineExpose({ reload: load })

const number = (n: number) => new Intl.NumberFormat(props.locale).format(n)
const kpi = computed(() => data.value?.kpi ?? null)
const openDelta = computed(() => (kpi.value ? t('dashboard.kpi.openChange', { change: signed(kpi.value.open_change) }) : ''))
const doneDelta = computed(() => {
  const change = kpi.value?.done_change ?? 0
  return t('dashboard.kpi.doneChange', { change: signed(change) })
})
function signed(n: number): string {
  return new Intl.NumberFormat(props.locale, { signDisplay: 'exceptZero' }).format(n)
}
const timeValue = computed(() => (kpi.value?.logged_minutes == null ? t('dashboard.kpi.timeNone') : t('dashboard.hours', { hours: hours(kpi.value.logged_minutes, props.locale) })))
const timeDelta = computed(() => {
  if (!kpi.value) return ''
  if (kpi.value.logged_minutes == null) return t('dashboard.kpi.timeNotYet')
  return kpi.value.estimate_minutes == null ? t('dashboard.kpi.noEstimate') : t('dashboard.kpi.ofEstimate', { hours: hours(kpi.value.estimate_minutes, props.locale) })
})

const personLabel = (p: { sub: string | null; name: string | null }) => (p.sub === null ? t('dashboard.unassigned') : p.name || t('dashboard.unknownPerson'))
function personBars(list: { rows: DashboardPersonCount[]; others: number } | undefined): VtHorizontalBarDatum[] {
  if (!list) return []
  return [
    ...list.rows.map((r) => ({ key: r.sub ?? '-', label: personLabel(r), value: r.count, displayValue: number(r.count) })),
    ...(list.others > 0 ? [{ key: '+', label: t('dashboard.others'), value: list.others, displayValue: number(list.others) }] : []),
  ]
}
const openBars = computed(() => personBars(data.value?.open_by_assignee))
const overdueBars = computed(() => personBars(data.value?.overdue_by_assignee))
const groupBars = computed<VtHorizontalBarDatum[]>(() =>
  (data.value?.groups ?? []).map((g) => ({
    key: g.id ?? '-',
    label: g.name ?? t('dashboard.noSection'),
    value: g.open + g.done,
    displayValue: t('dashboard.openDone', { open: number(g.open), done: number(g.done) }),
  })),
)
// M6.10 (Figma 154:26144): two bars per task on one scale — estimate (neutral) and logged
// (danger when it ran over, with the numbers printed).
const timeRows = computed(() => {
  const rows = data.value?.time_by_task ?? []
  const max = Math.max(1, ...rows.flatMap((r) => [r.estimate_minutes ?? 0, r.logged_minutes]))
  return rows.map((r) => ({
    ...r,
    over: r.estimate_minutes !== null && r.logged_minutes > r.estimate_minutes,
    estimatePct: ((r.estimate_minutes ?? 0) / max) * 100,
    loggedPct: (r.logged_minutes / max) * 100,
    caption: r.estimate_minutes === null
      ? t('dashboard.timeRowNoEstimate', { logged: hours(r.logged_minutes, props.locale) })
      : t('dashboard.timeRow', { estimate: hours(r.estimate_minutes, props.locale), logged: hours(r.logged_minutes, props.locale) }),
  }))
})
const timeBars = computed<VtHorizontalBarDatum[]>(() =>
  (data.value?.time_by_assignee ?? []).map((r) => ({
    key: r.sub ?? '-',
    label: personLabel(r),
    value: r.logged_minutes,
    displayValue: t('dashboard.loggedOf', { logged: hours(r.logged_minutes, props.locale), estimate: hours(r.estimate_minutes, props.locale) }),
  })),
)

// ---- burn-up -------------------------------------------------------------------------------------
const W = 508
const H = 200
const burnup = computed(() => data.value?.burnup ?? [])
const top = computed(() => niceMax(Math.max(0, ...burnup.value.map((p) => p.scope))))
const scopeLine = computed(() => linePoints(burnup.value.map((p) => p.scope), W, H, top.value))
const doneLine = computed(() => linePoints(burnup.value.map((p) => p.done), W, H, top.value))
const grid = gridLines(H)
const last = computed(() => burnup.value[burnup.value.length - 1] ?? null)
const burnupSummary = computed(() => (last.value ? t('dashboard.burnup.summary', { days: burnup.value.length, scope: number(last.value.scope), done: number(last.value.done) }) : ''))

const milestoneDate = (m: { due_on: string | null; due_at: string | null }) => (m.due_on ? shortDate(m.due_on, props.locale) : m.due_at ? shortDate(m.due_at, props.locale) : t('dashboard.noDate'))
const milestoneTone = { at_risk: 'warning', overdue: 'danger' } as const
const groupTitle = computed(() => (data.value?.scope === 'workspace' ? t('dashboard.byProject') : t('dashboard.bySection')))
</script>

<template>
  <section class="db" :aria-label="t('dashboard.title')" data-testid="dashboard">
    <div v-if="!data && !failed" class="db__kpis" aria-busy="true">
      <VtSkeleton v-for="i in 4" :key="i" shape="rect" class="db__skeleton" />
    </div>
    <ViewLoadError v-else-if="failed" @retry="load" />
    <VtEmptyState v-else-if="data && kpi && kpi.total === 0" icon="chart" :title="t('dashboard.empty.title')" :text="t('dashboard.empty.body')" />
    <template v-else-if="data && kpi">
      <div class="db__kpis">
        <VtKpiCard :label="t('dashboard.kpi.open')" :value="number(kpi.open)" :delta="openDelta" trend="flat" data-testid="kpi-open" />
        <VtKpiCard :label="t('dashboard.kpi.doneThisWeek')" :value="number(kpi.done_this_week)" :delta="doneDelta" :trend="kpi.done_change > 0 ? 'up' : kpi.done_change < 0 ? 'down' : 'flat'" data-testid="kpi-done" />
        <VtKpiCard
          :label="t('dashboard.kpi.overdue')"
          :value="number(kpi.overdue)"
          :delta="t('dashboard.kpi.overdueHigh', { count: kpi.overdue_high })"
          :trend="kpi.overdue_high > 0 ? 'down' : 'flat'"
          data-testid="kpi-overdue"
        />
        <VtKpiCard :label="t('dashboard.kpi.time')" :value="timeValue" :delta="timeDelta" trend="flat" data-testid="kpi-time" />
      </div>

      <div class="db__row">
        <article class="db__card db__card--wide">
          <header class="db__head">
            <h3 class="db__title">{{ t('dashboard.burnup.title') }}</h3>
            <button type="button" class="db__toggle" :aria-pressed="asTable" data-testid="burnup-table" @click="asTable = !asTable">{{ asTable ? t('dashboard.viewAsChart') : t('dashboard.viewAsTable') }}</button>
          </header>
          <div v-if="asTable" class="db__table-wrap">
            <table class="db__table">
              <caption class="sr">{{ t('dashboard.burnup.title') }}</caption>
              <thead>
                <tr>
                  <th scope="col">{{ t('dashboard.burnup.day') }}</th>
                  <th scope="col">{{ t('dashboard.burnup.scope') }}</th>
                  <th scope="col">{{ t('dashboard.burnup.done') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="p in burnup" :key="p.day">
                  <th scope="row">{{ shortDate(p.day, locale) }}</th>
                  <td>{{ number(p.scope) }}</td>
                  <td>{{ number(p.done) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <template v-else>
            <svg class="db__chart" :viewBox="`0 -10 ${W} ${H + 20}`" preserveAspectRatio="none" role="img" :aria-label="burnupSummary">
              <line v-for="y in grid" :key="y" class="db__grid" x1="0" :x2="W" :y1="y" :y2="y" />
              <polyline class="db__scope" :points="scopeLine" />
              <polyline class="db__done" :points="doneLine" />
            </svg>
            <p class="db__legend">
              <span class="db__key"><span class="db__swatch db__swatch--scope" aria-hidden="true" />{{ t('dashboard.burnup.scopeLegend', { count: number(last?.scope ?? 0) }) }}</span>
              <span class="db__key"><span class="db__swatch db__swatch--done" aria-hidden="true" />{{ t('dashboard.burnup.doneLegend', { count: number(last?.done ?? 0) }) }}</span>
            </p>
          </template>
        </article>

        <article class="db__card">
          <h3 class="db__title">{{ t('dashboard.openByAssignee') }}</h3>
          <VtHorizontalBarChart :series="openBars" color="series-2" :label="t('dashboard.openByAssignee')" :empty-label="t('dashboard.nothingOpen')" />
        </article>

        <article class="db__card">
          <h3 class="db__title">{{ t('dashboard.milestones') }}</h3>
          <p v-if="data.milestones.length === 0" class="db__empty">{{ t('dashboard.noMilestones') }}</p>
          <ul v-else class="db__milestones">
            <li v-for="m in data.milestones" :key="m.id" class="db__milestone">
              <span class="db__diamond" :class="{ 'is-done': m.state === 'done' }" aria-hidden="true" />
              <span class="db__milestone-text">
                <span class="db__milestone-name">{{ m.title }}</span>
                <span class="db__milestone-date">{{ milestoneDate(m) }}<span v-if="m.state === 'done'" class="sr">{{ t('dashboard.milestoneDone') }}</span></span>
              </span>
              <VtBadge v-if="m.state === 'at_risk' || m.state === 'overdue'" :tone="milestoneTone[m.state]" dot>{{ t(`dashboard.milestone.${m.state}`) }}</VtBadge>
            </li>
          </ul>
        </article>
      </div>

      <div class="db__row">
        <article class="db__card db__card--wide">
          <h3 class="db__title">{{ groupTitle }}</h3>
          <VtHorizontalBarChart :series="groupBars" color="series-1" :label="groupTitle" :empty-label="t('dashboard.nothingYet')" />
        </article>
        <article class="db__card">
          <h3 class="db__title">{{ t('dashboard.overdueByAssignee') }}</h3>
          <VtHorizontalBarChart :series="overdueBars" color="series-3" :label="t('dashboard.overdueByAssignee')" :empty-label="t('dashboard.nothingOverdue')" />
        </article>
        <article class="db__card" data-testid="time-card">
          <h3 class="db__title">{{ t('dashboard.estimateVsLogged') }}</h3>
          <p v-if="data.time_by_assignee === null" class="db__empty">{{ t('dashboard.timeEmpty') }}</p>
          <ul v-else-if="data.time_by_task" class="db__time" data-testid="time-by-task">
            <li v-if="timeRows.length === 0" class="db__empty">{{ t('dashboard.nothingYet') }}</li>
            <li v-for="r in timeRows" :key="r.id" class="db__time-row">
              <span class="db__time-title">{{ r.title }}</span>
              <span class="db__time-track" aria-hidden="true"><span class="db__time-bar db__time-bar--estimate" :style="{ width: `${r.estimatePct}%` }" /></span>
              <span class="db__time-track" aria-hidden="true"><span class="db__time-bar" :class="r.over ? 'db__time-bar--over' : 'db__time-bar--logged'" :style="{ width: `${r.loggedPct}%` }" /></span>
              <span class="db__time-caption" :class="{ 'is-over': r.over }">{{ r.caption }}</span>
            </li>
          </ul>
          <VtHorizontalBarChart v-else :series="timeBars" color="series-4" :label="t('dashboard.estimateVsLogged')" :empty-label="t('dashboard.nothingYet')" />
        </article>
      </div>
    </template>
  </section>
</template>

<style scoped>
.db__time {
  display: grid;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}
.db__time-row {
  display: grid;
  gap: var(--vt-space-1);
}
.db__time-title {
  font: var(--vt-type-caption);
  color: var(--vt-text-secondary);
}
.db__time-track {
  display: block;
  height: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  overflow: hidden;
}
.db__time-bar {
  display: block;
  height: 100%;
  border-radius: var(--vt-radius-full);
}
.db__time-bar--estimate {
  background: var(--vt-chart-neutral-2);
}
.db__time-bar--logged {
  background: var(--vt-chart-series-2);
}
.db__time-bar--over {
  background: var(--vt-status-danger);
}
.db__time-caption {
  font: var(--vt-type-caption);
  color: var(--vt-text-secondary);
}
.db__time-caption.is-over {
  color: var(--vt-status-danger);
}
.db {
  display: grid;
  gap: var(--vt-space-4);
  min-width: 0;
}
.db__kpis {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--vt-space-4);
}
.db__skeleton {
  height: calc(var(--vt-space-14) * 2);
}
.db__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
}
.db__card {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  min-width: 0;
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-bg-raised);
}
.db__head {
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
  justify-content: space-between;
}
.db__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.db__toggle {
  all: unset;
  padding: var(--vt-space-1) var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.db__toggle:hover {
  background: var(--vt-surface-hover);
}
.db__toggle:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.db__chart {
  width: 100%;
  height: calc(var(--vt-space-14) * 3.9);
  overflow: visible;
}
.db__grid {
  stroke: var(--vt-border-subtle);
  stroke-width: 1;
  vector-effect: non-scaling-stroke;
}
.db__scope,
.db__done {
  fill: none;
  stroke-width: 2;
  stroke-linejoin: round;
  vector-effect: non-scaling-stroke;
}
.db__scope {
  stroke: var(--vt-chart-neutral-2);
  stroke-dasharray: 6 4;
}
.db__done {
  stroke: var(--vt-chart-series-1);
}
.db__legend {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-4);
  margin: 0;
}
.db__key {
  display: inline-flex;
  gap: calc(var(--vt-space-1) * 1.5);
  align-items: center;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.db__swatch {
  width: var(--vt-space-3);
  height: calc(var(--vt-space-1) * 0.75);
  border-radius: 2px;
}
.db__swatch--scope {
  background: var(--vt-chart-neutral-2);
}
.db__swatch--done {
  background: var(--vt-chart-series-1);
}
.db__table-wrap {
  max-height: calc(var(--vt-space-14) * 4.3);
  overflow: auto;
}
.db__table {
  width: 100%;
  border-collapse: collapse;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.db__table th,
.db__table td {
  padding: var(--vt-space-1) var(--vt-space-2);
  border-bottom: 1px solid var(--vt-border-subtle);
  text-align: left;
}
.db__table thead th {
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.db__empty {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.db__milestones {
  display: grid;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}
.db__milestone {
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
}
.db__diamond {
  flex: none;
  box-sizing: border-box;
  width: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  margin: calc(var(--vt-space-1) / 2);
  border: 1.5px solid var(--vt-status-warning);
  transform: rotate(45deg);
}
.db__diamond.is-done {
  background: var(--vt-status-warning);
}
.db__milestone-text {
  display: grid;
  flex: 1 1 auto;
  min-width: 0;
}
.db__milestone-name {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.db__milestone-date {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}
@media (max-width: 1024px) {
  .db__kpis {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .db__row {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
