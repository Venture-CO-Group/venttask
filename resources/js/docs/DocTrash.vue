<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtButton, VtIcon, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { DocPage, DocsApi, TrashedDoc } from './api'

/**
 * M6.13 (owner decision 2026-12-01, H57 7): the project's doc trash. No Figma frame of its own
 * (HUMAN-QUEUE „Figma hiányzik: doksi-lomtár"): it reuses Settings · Trash (Figma 116:5931) — the
 * page, who deleted it, when it goes, Restore. Pages stay 30 days, then the daily job removes them
 * with their history. Restore is shown at once; refused, the row comes back with an error toast.
 */
const props = defineProps<{ api: DocsApi; projectId: string; locale: string }>()
const emit = defineEmits<{ restored: [page: DocPage]; close: [] }>()
const { t } = useI18n()
const { toast } = useToast()

const items = ref<TrashedDoc[] | null>(null)
const days = ref(30)

async function load(): Promise<void> {
  try {
    const answer = await props.api.trash(props.projectId)
    items.value = answer.data
    days.value = answer.meta.retention_days
  } catch {
    items.value = []
    toast({ variant: 'error', title: t('msgdocs.trash.loadFailed') })
  }
}
onMounted(load)

function expires(iso: string): { text: string; soon: boolean } {
  const left = Math.max(0, Math.ceil((Date.parse(iso) - Date.now()) / 86_400_000))
  return { text: new Intl.RelativeTimeFormat(props.locale, { numeric: 'auto' }).format(left, 'day'), soon: left <= 1 }
}

async function restore(item: TrashedDoc): Promise<void> {
  const before = items.value ?? []
  items.value = before.filter((i) => i.id !== item.id)
  try {
    const { data } = await props.api.untrash(item.id)
    toast({ variant: 'success', title: t('msgdocs.trash.restored', { title: item.title }) })
    emit('restored', data)
  } catch {
    items.value = before
    toast({ variant: 'error', title: t('msgdocs.trash.restoreFailed', { title: item.title }) })
  }
}

const empty = computed(() => items.value !== null && items.value.length === 0)
</script>

<template>
  <section class="trash" :aria-labelledby="`doc-trash-${projectId}`" data-testid="doc-trash">
    <header class="trash__head">
      <div>
        <h2 :id="`doc-trash-${projectId}`" class="trash__title">{{ t('msgdocs.trash.title') }}</h2>
        <p class="trash__sub">{{ t('msgdocs.trash.subtitle', { days }) }}</p>
      </div>
      <VtButton variant="ghost" size="sm" data-testid="doc-trash-close" @click="emit('close')">{{ t('msgdocs.trash.back') }}</VtButton>
    </header>

    <p v-if="items === null" class="trash__sub">{{ t('project.loading') }}</p>
    <div v-else class="tbl" role="table" :aria-label="t('msgdocs.trash.title')">
      <div class="tbl__row tbl__row--head" role="row">
        <span role="columnheader">{{ t('msgdocs.trash.columns.page') }}</span>
        <span role="columnheader" class="tbl__opt">{{ t('msgdocs.trash.columns.deletedBy') }}</span>
        <span role="columnheader">{{ t('msgdocs.trash.columns.expires') }}</span>
        <span role="columnheader"><span class="sr">{{ t('members.columns.actions') }}</span></span>
      </div>
      <div v-for="item in items" :key="item.id" class="tbl__row" role="row" data-testid="doc-trash-row">
        <span role="cell" class="trash__item">
          <VtIcon name="book" :size="14" />
          <span class="trash__name">{{ item.title }}</span>
          <span v-if="item.subpages > 0" class="trash__muted">{{ t('msgdocs.trash.subpages', { count: item.subpages }) }}</span>
        </span>
        <span role="cell" class="tbl__opt trash__muted">{{ item.deleted_by.name || t('realtime.someone') }}</span>
        <span role="cell" class="trash__muted" :class="{ 'is-soon': expires(item.expires_at).soon }">{{ expires(item.expires_at).text }}</span>
        <span role="cell" class="trash__end">
          <VtButton variant="ghost" size="sm" icon="refresh" :aria-label="t('msgdocs.trash.restoreItem', { title: item.title })" data-testid="doc-trash-restore" @click="restore(item)">{{ t('msgdocs.trash.restore') }}</VtButton>
        </span>
      </div>
      <p v-if="empty" class="trash__empty">{{ t('msgdocs.trash.none') }}</p>
    </div>
  </section>
</template>

<style scoped>
.trash {
  display: grid;
  gap: var(--vt-space-4);
  min-width: 0;
}
.trash__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--vt-space-4);
}
.trash__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.trash__sub,
.trash__empty,
.trash__muted {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.trash__empty {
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
  grid-template-columns: minmax(0, 2.4fr) minmax(0, 1.2fr) minmax(0, 1fr) auto;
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
.trash__item {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.trash__name {
  overflow: hidden;
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.trash__end {
  display: flex;
  justify-content: flex-end;
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
@media (max-width: 640px) {
  .tbl__row {
    grid-template-columns: minmax(0, 1fr) auto auto;
  }
  .tbl__opt {
    display: none;
  }
}
</style>
