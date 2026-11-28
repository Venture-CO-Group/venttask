<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { VtButton, VtIcon, VtModal, VtSegmented, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { requestJson } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import type { WorkspaceItem } from '@/shell'

/**
 * Settings · Trash (spec 8.5, Figma 116:5931): deleted tasks and projects stay 30 days. Restore
 * puts one back; deleting for good and emptying the trash cannot be undone, so they ask first
 * (rule 4). Rows leave at once and come back with a toast if the server refuses.
 */
interface TrashItem {
  kind: 'task' | 'project'
  id: string
  title: string
  from: string | null
  deletedBy: string
  expiresAt: string | null
}
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const base = computed(() => `/api/v1/w/${props.workspace.slug}`)
const key = () => ({ 'Idempotency-Key': crypto.randomUUID() })

const items = ref<TrashItem[] | null>(null)
const canEmpty = ref(false)
const days = ref(30)
const filter = ref('all')
const confirming = ref<TrashItem | 'all' | null>(null)
const busy = ref(false)

async function load() {
  try {
    const data = await requestJson<{
      retention_days: number
      can_empty: boolean
      projects: { id: string; name: string; deleted_by_name: string; expires_at: string | null }[]
      tasks: { id: string; title: string; from: string | null; deleted_by_name: string; expires_at: string | null }[]
    }>('GET', `${base.value}/trash`)
    days.value = data.retention_days
    canEmpty.value = data.can_empty === true
    items.value = [
      ...(Array.isArray(data.tasks) ? data.tasks : []).map((x): TrashItem => ({ kind: 'task', id: x.id, title: x.title, from: x.from, deletedBy: x.deleted_by_name, expiresAt: x.expires_at })),
      ...(Array.isArray(data.projects) ? data.projects : []).map((x): TrashItem => ({ kind: 'project', id: x.id, title: x.name, from: null, deletedBy: x.deleted_by_name, expiresAt: x.expires_at })),
    ].sort((a, b) => (a.expiresAt ?? '').localeCompare(b.expiresAt ?? ''))
  } catch {
    toast({ variant: 'error', title: t('trash.loadFailed') })
  }
}
onMounted(load)

const counts = computed(() => ({ all: items.value?.length ?? 0, task: items.value?.filter((i) => i.kind === 'task').length ?? 0, project: items.value?.filter((i) => i.kind === 'project').length ?? 0 }))
const filters = computed(() => (['all', 'task', 'project'] as const).map((k) => ({ value: k, label: t(`trash.filter.${k}`, { count: counts.value[k] }) })))
const shown = computed(() => (items.value ?? []).filter((i) => filter.value === 'all' || i.kind === filter.value))

function expires(iso: string | null): { text: string; soon: boolean } {
  if (!iso) return { text: '', soon: false }
  const left = Math.max(0, Math.ceil((Date.parse(iso) - Date.now()) / 86_400_000))
  return { text: new Intl.RelativeTimeFormat(locale.value, { numeric: 'auto' }).format(left, 'day'), soon: left <= 1 }
}
function take(item: TrashItem): TrashItem[] {
  const before = items.value ?? []
  items.value = before.filter((i) => !(i.kind === item.kind && i.id === item.id))
  return before
}
async function restore(item: TrashItem) {
  const before = take(item)
  try {
    await requestJson('POST', `${base.value}/${item.kind === 'task' ? 'tasks' : 'projects'}/${item.id}/restore`, {}, key())
    toast({ variant: 'success', title: t('trash.restored', { title: item.title }) })
  } catch {
    items.value = before
    toast({ variant: 'error', title: t('trash.restoreFailed', { title: item.title }) })
  }
}
async function purge() {
  const target = confirming.value
  if (!target) return
  busy.value = true
  const before = items.value ?? []
  try {
    if (target === 'all') {
      await requestJson('DELETE', `${base.value}/trash`)
      await load()
      toast({ variant: 'success', title: t('trash.emptied') })
    } else {
      take(target)
      await requestJson('DELETE', `${base.value}/trash/${target.kind === 'task' ? 'tasks' : 'projects'}/${target.id}`)
      toast({ variant: 'success', title: t('trash.purged', { title: target.title }) })
    }
    confirming.value = null
  } catch {
    items.value = before
    toast({ variant: 'error', title: t('trash.purgeFailed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Head :title="t('trash.title')" />
  <AppShell :workspace="workspace" :title="t('trash.title')" active="settings">
    <div class="st">
      <SettingsNav :workspace="workspace" active="trash" />
      <section class="st__main">
        <header class="tr__head">
          <div>
            <h2 class="tr__title">{{ t('trash.title') }}</h2>
            <p class="tr__sub">{{ t('trash.subtitle', { days }) }}</p>
          </div>
          <VtButton v-if="canEmpty" variant="danger" icon="trash" :disabled="(items?.length ?? 0) === 0" @click="confirming = 'all'">{{ t('trash.empty') }}</VtButton>
        </header>
        <div class="tr__filters"><VtSegmented v-model="filter" :options="filters" :label="t('trash.filter.label')" /></div>

        <p v-if="!items" class="tr__sub">{{ t('project.loading') }}</p>
        <div v-else class="tbl" role="table" :aria-label="t('trash.title')">
          <div class="tbl__row tbl__row--head" role="row">
            <span role="columnheader">{{ t('trash.columns.item') }}</span>
            <span role="columnheader" class="tbl__opt">{{ t('trash.columns.from') }}</span>
            <span role="columnheader" class="tbl__opt">{{ t('trash.columns.deletedBy') }}</span>
            <span role="columnheader">{{ t('trash.columns.expires') }}</span>
            <span role="columnheader"><span class="sr">{{ t('members.columns.actions') }}</span></span>
          </div>
          <div v-for="item in shown" :key="item.kind + item.id" class="tbl__row" role="row">
            <span role="cell" class="tr__item"><VtIcon :name="item.kind === 'task' ? 'check' : 'layout'" :size="14" /><span class="tr__name">{{ item.title }}</span></span>
            <span role="cell" class="tbl__opt muted">{{ item.kind === 'project' ? t('trash.workspace') : (item.from ?? t('search.privateTask')) }}</span>
            <span role="cell" class="tbl__opt muted">{{ item.deletedBy }}</span>
            <span role="cell" class="muted" :class="{ 'is-soon': expires(item.expiresAt).soon }">{{ expires(item.expiresAt).text }}</span>
            <span role="cell" class="end">
              <VtButton variant="ghost" size="sm" icon="refresh" :aria-label="t('trash.restoreItem', { title: item.title })" @click="restore(item)">{{ t('trash.restore') }}</VtButton>
              <button type="button" class="act" :aria-label="t('trash.deleteItem', { title: item.title })" :title="t('trash.deleteItem', { title: item.title })" @click="confirming = item"><VtIcon name="trash" :size="14" /></button>
            </span>
          </div>
          <p v-if="shown.length === 0" class="tr__empty">{{ t('trash.none') }}</p>
        </div>
        <p class="tr__sub">{{ t('trash.hint') }}</p>
      </section>
    </div>

    <VtModal :open="confirming !== null" :title="confirming === 'all' ? t('trash.confirm.emptyTitle') : t('trash.confirm.title', { title: confirming?.title ?? '' })" :close-label="t('shell.dismiss')" @update:open="(v) => !v && (confirming = null)">
      <p class="tr__sub">{{ confirming === 'all' ? t('trash.confirm.emptyText', { count: items?.length ?? 0 }) : t('trash.confirm.text') }}</p>
      <template #footer>
        <VtButton variant="ghost" @click="confirming = null">{{ t('actions.cancel') }}</VtButton>
        <VtButton variant="danger" :disabled="busy" @click="purge">{{ confirming === 'all' ? t('trash.confirm.empty') : t('trash.confirm.delete') }}</VtButton>
      </template>
    </VtModal>
  </AppShell>
</template>

<style scoped>
.st {
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 3.5) minmax(0, 1fr);
  gap: var(--vt-space-6);
}
.st__main {
  display: grid;
  /* One column that never grows past its track, whatever is inside (tabs, filters, long buttons). */
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-4);
  min-width: 0;
}
.tr__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--vt-space-4);
}
/* A row of filters never makes the page wider than the screen: it scrolls on its own. */
.tr__filters {
  max-width: 100%;
  overflow-x: auto;
}
.tr__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.tr__sub,
.tr__empty,
.muted {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.tr__empty {
  padding: var(--vt-space-4);
}
.is-soon {
  color: var(--vt-status-warning);
}
.tbl {
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.tbl__row {
  display: grid;
  grid-template-columns: minmax(0, 2.2fr) minmax(0, 1.2fr) minmax(0, 1.2fr) minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.tbl__row:last-child {
  border-bottom: 0;
}
.tbl__row--head {
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.tr__item {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.tr__name {
  overflow: hidden;
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.end {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--vt-space-1);
}
.act {
  display: inline-grid;
  place-items: center;
  padding: var(--vt-space-1);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: none;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.act:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-status-danger);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
@media (max-width: 1023.98px) {
  .st {
    grid-template-columns: minmax(0, 1fr);
  }
  .tbl__opt {
    display: none;
  }
  .tbl__row {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  }
  /* The actions get their own line: "Restore" is long in some languages and must not push Delete away. */
  .tbl__row .end {
    grid-column: 1 / -1;
  }
  .tbl__row--head > :last-child {
    display: none;
  }
}
</style>
