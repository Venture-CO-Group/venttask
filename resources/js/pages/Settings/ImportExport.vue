<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtSelect, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError, requestJson } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import type { ShellProps, WorkspaceItem } from '@/shell'

/**
 * Settings · Import & export (spec 11.6, Figma 118:9968): the import history with each report,
 * a project out as CSV or JSON, and the whole workspace as one archive prepared in the background.
 */
interface ImportRow {
  id: string
  status: string
  source: string
  created_at: string
  created_by_name: string
  undo_until: string | null
  files: { format: string | null }[]
  report: { files: { created: number; updated: number; unchanged: number; linked: number }[] } | null
}
interface ExportRow {
  id: string
  status: 'queued' | 'running' | 'done' | 'failed' | 'expired'
  bytes: number | null
  created_at: string
  expires_at: string | null
}
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const page = usePage()
const shell = computed(() => (page?.props?.shell ?? null) as ShellProps | null)
const base = computed(() => `/api/v1/w/${props.workspace.slug}`)

const imports = ref<ImportRow[] | null>(null)
const exports = ref<ExportRow[]>([])
const project = ref('')
const requesting = ref(false)

async function load() {
  try {
    imports.value = (await requestJson<{ data: ImportRow[] }>('GET', `${base.value}/imports`)).data
    exports.value = (await requestJson<{ data: ExportRow[] }>('GET', `${base.value}/exports`)).data
  } catch {
    toast({ variant: 'error', title: t('importExport.loadFailed') })
  }
}
onMounted(() => {
  void load()
  project.value = shell.value?.projects?.[0]?.id ?? ''
})

const when = (iso: string) => new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso))
const days = (iso: string | null) => (iso ? Math.max(0, Math.ceil((new Date(iso).getTime() - Date.now()) / 86_400_000)) : 0)
const size = (bytes: number | null) => new Intl.NumberFormat(locale.value, { style: 'unit', unit: (bytes ?? 0) > 1_048_576 ? 'megabyte' : 'kilobyte', maximumFractionDigits: 1 }).format((bytes ?? 0) / ((bytes ?? 0) > 1_048_576 ? 1_048_576 : 1024))
function sourceOf(run: ImportRow): string {
  const monday = run.files.some((f) => f.format?.startsWith('monday_'))
  if (run.source === 'api') return t(monday ? 'importExport.sources.mondayApi' : 'importExport.sources.api')
  if (monday) return t('importExport.sources.mondayFile')
  return run.files.some((f) => f.format === 'generic_csv') ? t('importExport.sources.generic') : t('importExport.sources.file')
}
function summary(run: ImportRow): string {
  const files = run.report?.files ?? []
  if (files.length === 0) return t('importExport.files', { count: run.files.length })
  return t('importExport.summary', { projects: files.length, tasks: files.reduce((n, f) => n + f.created + f.updated + f.unchanged + f.linked, 0) })
}
const tone = (status: string) => (status === 'done' ? 'success' : status === 'failed' ? 'danger' : status === 'running' || status === 'queued' ? 'info' : 'neutral')

const projectOptions = computed(() => (shell.value?.projects ?? []).map((p) => ({ value: p.id, label: p.name })))
function exportProject(format: 'csv' | 'json') {
  if (project.value) window.location.assign(`${base.value}/projects/${project.value}/export?format=${format}`)
}
const latest = computed(() => exports.value[0] ?? null)
async function requestExport() {
  requesting.value = true
  try {
    await requestJson('POST', `${base.value}/exports`, {}, { 'Idempotency-Key': crypto.randomUUID() })
    toast({ variant: 'success', title: t('importExport.workspace.requested') })
    await load()
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'files_unavailable' ? t('files.refused.files_unavailable') : t('importExport.workspace.failed') })
  } finally {
    requesting.value = false
  }
}
async function download(run: ExportRow) {
  try {
    window.location.assign((await requestJson<{ data: { url: string } }>('GET', `${base.value}/exports/${run.id}/download`)).data.url)
  } catch {
    toast({ variant: 'error', title: t('importExport.workspace.downloadFailed') })
  }
}
</script>

<template>
  <Head :title="t('importExport.title')" />
  <AppShell :workspace="workspace" :title="t('importExport.title')" active="settings">
    <div class="st">
      <SettingsNav :workspace="workspace" active="importExport" />
      <section class="st__main">
        <header class="head">
          <div>
            <h2 class="title">{{ t('importExport.title') }}</h2>
            <p class="muted">{{ t('importExport.subtitle') }}</p>
          </div>
          <VtButton icon="download" @click="router.visit(`/w/${workspace.slug}/import`)">{{ t('importExport.newImport') }}</VtButton>
        </header>

        <section class="card" aria-labelledby="ie-history">
          <h3 id="ie-history" class="card__title">{{ t('importExport.history') }}</h3>
          <p v-if="imports && imports.length === 0" class="muted">{{ t('importExport.none') }}</p>
          <div v-else class="scroll">
            <table class="tbl">
              <thead>
                <tr>
                  <th scope="col">{{ t('importExport.when') }}</th>
                  <th scope="col">{{ t('importExport.source') }}</th>
                  <th scope="col">{{ t('importExport.result') }}</th>
                  <th scope="col">{{ t('importExport.by') }}</th>
                  <th scope="col"><span class="sr">{{ t('importExport.open') }}</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="run in imports ?? []" :key="run.id">
                  <td><span class="strong">{{ when(run.created_at) }}</span><span class="muted">{{ summary(run) }}</span></td>
                  <td>{{ sourceOf(run) }}</td>
                  <td><VtBadge :tone="tone(run.status)">{{ t(`importExport.status.${run.status}`) }}</VtBadge></td>
                  <td>{{ run.created_by_name }}</td>
                  <td class="end">
                    <Link :href="`/w/${workspace.slug}/import/${run.id}`">{{ run.undo_until && run.status !== 'undone' && days(run.undo_until) > 0 ? t('importExport.undoLeft', { days: days(run.undo_until) }) : t('importExport.open') }}</Link>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <div class="pair">
          <section class="card" aria-labelledby="ie-project">
            <h3 id="ie-project" class="card__title">{{ t('importExport.project.title') }}</h3>
            <p class="muted">{{ t('importExport.project.hint') }}</p>
            <p v-if="projectOptions.length === 0" class="muted">{{ t('importExport.project.none') }}</p>
            <div v-else class="row">
              <label class="field">
                <span class="muted">{{ t('importExport.project.label') }}</span>
                <VtSelect v-model="project" :options="projectOptions" />
              </label>
              <VtButton variant="secondary" icon="download" @click="exportProject('csv')">{{ t('importExport.project.csv') }}</VtButton>
              <VtButton variant="secondary" icon="download" @click="exportProject('json')">{{ t('importExport.project.json') }}</VtButton>
            </div>
          </section>
          <section class="card" aria-labelledby="ie-workspace">
            <h3 id="ie-workspace" class="card__title">{{ t('importExport.workspace.title') }}</h3>
            <p class="muted">{{ t('importExport.workspace.hint') }}</p>
            <div class="row">
              <VtButton variant="secondary" :disabled="requesting || latest?.status === 'queued' || latest?.status === 'running'" @click="requestExport">{{ t('importExport.workspace.request') }}</VtButton>
              <template v-if="latest">
                <span v-if="latest.status === 'queued' || latest.status === 'running'" class="muted">{{ t('importExport.workspace.preparing') }}</span>
                <span v-else-if="latest.status === 'failed'" class="muted">{{ t('importExport.workspace.failedRun') }}</span>
                <template v-else>
                  <span class="muted">{{ t('importExport.workspace.last', { date: when(latest.created_at), size: size(latest.bytes) }) }}</span>
                  <VtButton v-if="latest.status === 'done'" variant="ghost" icon="download" @click="download(latest)">{{ t('importExport.workspace.download') }}</VtButton>
                  <span v-else class="muted">{{ t('importExport.workspace.expired') }}</span>
                </template>
              </template>
            </div>
          </section>
        </div>
      </section>
    </div>
  </AppShell>
</template>

<style scoped>
.st {
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 3.5) minmax(0, 1fr);
  gap: var(--vt-space-6);
}
@media (max-width: 900px) {
  .st {
    grid-template-columns: minmax(0, 1fr);
  }
}
.st__main {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-4);
  min-width: 0;
}
.head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--vt-space-4);
}
.title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.muted {
  display: block;
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.strong {
  display: block;
  font: var(--vt-type-body-s-medium);
}
.card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.card__title {
  margin: 0;
  font: var(--vt-type-body-m-medium);
}
.pair {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 6), 1fr));
  gap: var(--vt-space-4);
}
.row {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--vt-space-2);
}
.field {
  display: grid;
  flex: 1;
  gap: var(--vt-space-1);
  min-width: calc(var(--vt-space-14) * 3);
}
.scroll {
  position: relative;
  max-width: 100%;
  overflow-x: auto;
}
.tbl {
  width: 100%;
  border-collapse: collapse;
  font: var(--vt-type-body-s);
}
.tbl th {
  padding: var(--vt-space-2) var(--vt-space-3);
  border-bottom: 1px solid var(--vt-border-subtle);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-align: start;
  text-transform: uppercase;
  white-space: nowrap;
}
.tbl td {
  padding: var(--vt-space-2) var(--vt-space-3);
  border-bottom: 1px solid var(--vt-border-subtle);
  white-space: nowrap;
}
.end {
  text-align: end;
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
</style>
