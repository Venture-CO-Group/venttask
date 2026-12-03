<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { VtBadge, VtButton, VtChip, VtSkeleton, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { Run, RunFilter, automationsApi } from './api'
import { runBadge } from './summary'

/**
 * M7.8 Run log (Figma 175:27984 + dev note 5): the last 30 days, newest first — status, task (its
 * title only when I may see it), rule, depth, time; All / Failed / Conflicts chips; "Load more".
 */
const props = defineProps<{
  api: ReturnType<typeof automationsApi>
  /** Only this rule's runs ("Run log" from a rule's menu); null = every rule. */
  rule: { id: string; name: string } | null
  zone: string
  /** Bumped by the panel after a change, to read again. */
  stamp: number
}>()
const emit = defineEmits<{ clear: [] }>()
const { t, locale } = useI18n()
const { toast } = useToast()

const filter = ref<RunFilter>('all')
const items = ref<Run[]>([])
const counts = ref({ failed: 0, conflict: 0 })
const next = ref<string | null>(null)
const loading = ref(true)
const more = ref(false)

async function load(append = false): Promise<void> {
  if (append) more.value = true
  else loading.value = true
  try {
    const page = await props.api.runs(filter.value, props.rule?.id ?? null, append ? next.value : null)
    items.value = append ? [...items.value, ...page.items] : page.items
    counts.value = page.counts
    next.value = page.next_cursor
  } catch {
    toast({ variant: 'error', title: t('automations.log.loadFailed') })
  } finally {
    loading.value = false
    more.value = false
  }
}
onMounted(() => void load())
watch(() => [filter.value, props.rule?.id, props.stamp], () => void load())

const time = (iso: string) => new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit', timeZone: props.zone }).format(new Date(iso))
const date = (iso: string) => new Intl.DateTimeFormat(locale.value, { month: 'short', day: 'numeric', timeZone: props.zone }).format(new Date(iso))
const today = computed(() => date(new Date().toISOString()))
const stamped = (iso: string) => new Intl.DateTimeFormat(locale.value, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: props.zone }).format(new Date(iso))
/** Today: the time only; earlier: the day and the time. */
const when = (iso: string) => (date(iso) === today.value ? time(iso) : stamped(iso))
</script>

<template>
  <section class="rl" :aria-label="t('automations.log.title')" data-testid="automation-log">
    <header class="rl__head">
      <h3 class="rl__title">{{ rule ? t('automations.log.of', { name: rule.name }) : t('automations.log.title') }}</h3>
      <VtButton v-if="rule" variant="ghost" size="sm" icon="x" @click="emit('clear')">{{ t('automations.log.allRules') }}</VtButton>
    </header>
    <div class="rl__filters" role="group" :aria-label="t('automations.log.filter')">
      <VtChip :selected="filter === 'all'" data-testid="automation-log-all" @update:selected="filter = 'all'">{{ t('automations.log.all') }}</VtChip>
      <VtChip :selected="filter === 'failed'" data-testid="automation-log-failed" @update:selected="filter = 'failed'">{{ t('automations.log.failed', { count: counts.failed }) }}</VtChip>
      <VtChip :selected="filter === 'conflict'" data-testid="automation-log-conflict" @update:selected="filter = 'conflict'">{{ t('automations.log.conflicts', { count: counts.conflict }) }}</VtChip>
    </div>

    <div v-if="loading" class="rl__skeleton" aria-busy="true"><VtSkeleton v-for="i in 3" :key="i" shape="text" width="90%" /></div>
    <p v-else-if="items.length === 0" class="rl__empty" data-testid="automation-log-empty">{{ t('automations.log.empty') }}</p>
    <div v-else class="rl__table" role="table" :aria-label="t('automations.log.title')">
      <div class="rl__row rl__row--head" role="row">
        <span role="columnheader">{{ t('automations.log.columns.status') }}</span>
        <span role="columnheader">{{ t('automations.log.columns.task') }}</span>
        <span role="columnheader">{{ t('automations.log.columns.rule') }}</span>
        <span role="columnheader">{{ t('automations.log.columns.depth') }}</span>
        <span role="columnheader">{{ t('automations.log.columns.time') }}</span>
      </div>
      <div v-for="r in items" :key="r.id" class="rl__row" role="row" :data-testid="`automation-run-${r.id}`">
        <span role="cell"><VtBadge :tone="runBadge(r, t).tone" :dot="r.status !== 'skipped'">{{ runBadge(r, t).label }}</VtBadge></span>
        <span role="cell" class="rl__task">{{ r.task ? r.task.title : t('automations.log.hiddenTask') }}</span>
        <span role="cell" class="rl__muted">{{ r.rule.name }}</span>
        <span role="cell" :class="r.status === 'stopped' ? 'rl__danger' : 'rl__muted'">{{ r.depth }}</span>
        <span role="cell" class="rl__muted"><time :datetime="r.created_at">{{ when(r.created_at) }}</time></span>
      </div>
    </div>
    <VtButton v-if="next" variant="ghost" size="sm" :loading="more" @click="load(true)">{{ t('automations.log.more') }}</VtButton>
    <p class="rl__note">{{ t('automations.log.note') }}</p>
  </section>
</template>

<style scoped>
.rl {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  min-width: 0;
}
.rl__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
}
.rl__title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.rl__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.rl__skeleton {
  display: grid;
  gap: var(--vt-space-2);
}
.rl__empty,
.rl__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.rl__table {
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  overflow: hidden;
}
.rl__row {
  display: grid;
  grid-template-columns: minmax(0, 1.4fr) minmax(0, 2fr) minmax(0, 1.7fr) minmax(0, 0.6fr) minmax(0, 0.9fr);
  align-items: center;
  gap: var(--vt-space-2);
  min-height: calc(var(--vt-space-10) + var(--vt-space-1));
  padding: 0 var(--vt-space-3);
  border-bottom: 1px solid var(--vt-border-subtle);
  font: var(--vt-type-body-s);
}
.rl__row:last-child {
  border-bottom: 0;
}
.rl__row--head {
  min-height: calc(var(--vt-space-8) + var(--vt-space-1));
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.rl__task {
  overflow-wrap: anywhere;
}
.rl__muted {
  color: var(--vt-text-secondary);
  overflow-wrap: anywhere;
}
.rl__danger {
  color: var(--vt-status-danger);
}
@media (max-width: 767.98px) {
  .rl__row--head {
    display: none;
  }
  .rl__row {
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas: 'status time' 'task task' 'rule depth';
    gap: var(--vt-space-1) var(--vt-space-2);
    padding: var(--vt-space-3);
  }
  .rl__row > :nth-child(1) { grid-area: status; }
  .rl__row > :nth-child(2) { grid-area: task; }
  .rl__row > :nth-child(3) { grid-area: rule; }
  .rl__row > :nth-child(4) { grid-area: depth; }
  .rl__row > :nth-child(5) { grid-area: time; }
}
</style>
