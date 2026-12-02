<script setup lang="ts">
import { onBeforeUnmount, reactive, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { VtAppIcon, VtButton, VtGlowLine, VtToast, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { deletionApi, type DeletedWorkspace } from '@/settings/deletion'

/**
 * M6.12 (spec 18) — the owner's deleted workspaces, reachable without them (from the switcher, the
 * "create workspace" page, and right after deleting): for 30 days each can be exported (the same
 * background archive as Settings · Import & export) or restored as it was. Then it is erased.
 * Restoring is not optimistic: the row stays until the server says yes, and a refusal is a toast.
 */
const props = defineProps<{ deleted: DeletedWorkspace[]; retentionDays: number; maxFree: number }>()
const { t, locale } = useI18n()
const { toast } = useToast()

const rows = ref<DeletedWorkspace[]>([...props.deleted])
const busy = ref<string | null>(null)
/** Per workspace: the export being prepared ('preparing') or ready to download (its id). */
const exports = reactive<Record<string, { state: 'preparing' | 'ready'; id: string }>>({})
const timers: number[] = []
onBeforeUnmount(() => timers.forEach((id) => window.clearTimeout(id)))

const day = (iso: string) => new Intl.DateTimeFormat(locale.value, { dateStyle: 'long' }).format(new Date(iso))

async function restore(row: DeletedWorkspace) {
  busy.value = row.id
  try {
    const { data } = await deletionApi.restore(row.id)
    toast({ variant: 'success', title: t('deletedWorkspaces.restored', { name: row.name }) })
    router.visit(`/w/${data.slug}`)
  } catch (error) {
    busy.value = null
    const limit = error instanceof HttpError && error.code === 'workspace_limit_reached'
    toast({ variant: 'error', title: limit ? t('deletedWorkspaces.limit', { max: props.maxFree }) : t('deletedWorkspaces.restoreFailed', { name: row.name }) })
  }
}

/** Asks for the archive, then looks every few seconds until it is ready (or failed). */
async function prepare(row: DeletedWorkspace) {
  try {
    const { data } = await deletionApi.requestExport(row.id)
    exports[row.id] = { state: 'preparing', id: data.id }
    poll(row, data.id, 0)
  } catch {
    delete exports[row.id]
    toast({ variant: 'error', title: t('deletedWorkspaces.exportFailed') })
  }
}
function poll(row: DeletedWorkspace, exportId: string, attempt: number) {
  timers.push(
    window.setTimeout(async () => {
      try {
        const run = (await deletionApi.exports(row.id)).data.find((r) => r.id === exportId)
        if (run?.status === 'done') {
          exports[row.id] = { state: 'ready', id: exportId }
          return
        }
        if (run?.status === 'failed' || attempt > 60) throw new Error('export failed')
        poll(row, exportId, attempt + 1)
      } catch {
        delete exports[row.id]
        toast({ variant: 'error', title: t('deletedWorkspaces.exportFailed') })
      }
    }, attempt === 0 ? 500 : 3000),
  )
}
async function download(row: DeletedWorkspace, exportId: string) {
  try {
    const { data } = await deletionApi.download(row.id, exportId)
    window.location.assign(data.url) // a short-lived link that always downloads (rule 9)
  } catch {
    toast({ variant: 'error', title: t('deletedWorkspaces.exportFailed') })
  }
}
</script>

<template>
  <Head :title="t('deletedWorkspaces.title')" />
  <div class="dw-page">
    <VtGlowLine app="task" />
    <header class="dw-page__top"><VtAppIcon app="task" :size="28" /><span>{{ t('app.name') }}</span></header>
    <main id="main" class="card">
      <h1 class="card__title">{{ t('deletedWorkspaces.title') }}</h1>
      <p class="card__lead">{{ t('deletedWorkspaces.lead') }}</p>
      <p v-if="rows.length === 0" class="card__lead" data-testid="deleted-empty">{{ t('deletedWorkspaces.empty') }}</p>
      <ul v-else class="list">
        <li v-for="row in rows" :key="row.id" class="row" data-testid="deleted-workspace">
          <div class="row__text">
            <p class="row__name">{{ row.name }}</p>
            <p class="row__meta">{{ t('deletedWorkspaces.deletedOn', { date: day(row.deleted_at) }) }}</p>
            <p class="row__meta row__meta--danger">{{ t('deletedWorkspaces.erasedOn', { date: day(row.purge_after) }) }}</p>
          </div>
          <div class="row__actions">
            <VtButton v-if="exports[row.id]?.state === 'ready'" variant="secondary" size="sm" icon="download" @click="download(row, exports[row.id]!.id)">{{ t('deletedWorkspaces.download') }}</VtButton>
            <VtButton v-else variant="secondary" size="sm" icon="download" :disabled="exports[row.id]?.state === 'preparing'" @click="prepare(row)">
              {{ exports[row.id]?.state === 'preparing' ? t('deletedWorkspaces.exporting') : t('deletedWorkspaces.export') }}
            </VtButton>
            <VtButton variant="primary" size="sm" icon="refresh" :disabled="busy !== null" data-testid="restore-workspace" @click="restore(row)">{{ t('deletedWorkspaces.restore') }}</VtButton>
          </div>
        </li>
      </ul>
      <Link href="/app" class="card__link">{{ t('deletedWorkspaces.back') }}</Link>
    </main>
    <!-- Outside the app shell: this page shows its own toasts (rule 6: no silent failure). -->
    <VtToast position="bottom-center" :max="3" dismiss-on-escape :close-label="t('shell.dismiss')" :more-label="(count: number) => t('shell.toastMore', { count })" />
  </div>
</template>

<style scoped>
.dw-page {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  grid-template-rows: auto auto 1fr;
  min-height: 100vh;
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
}
.dw-page__top {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-4) var(--vt-space-6);
  font: var(--vt-type-body-m-medium);
}
.card {
  display: grid;
  align-self: start;
  align-content: start;
  gap: var(--vt-space-3);
  box-sizing: border-box;
  width: min(100% - var(--vt-space-8), calc(var(--vt-space-14) * 12));
  margin: var(--vt-space-8) auto;
  padding: var(--vt-space-6);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-xl);
  background: var(--vt-surface-1);
}
.card__title {
  margin: 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.card__lead {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.card__link {
  color: var(--vt-accent);
  font: var(--vt-type-body-s);
}
.list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3) var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-2);
}
.row__text {
  display: grid;
  flex: 1 1 calc(var(--vt-space-14) * 4);
  gap: var(--vt-space-1);
  min-width: 0;
}
.row__name {
  margin: 0;
  overflow-wrap: anywhere;
  font: var(--vt-type-body-m-medium);
}
.row__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
.row__meta--danger {
  color: var(--vt-status-danger);
}
.row__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
</style>
