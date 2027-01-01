<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtIcon, VtModal, VtSelect, VtStepper, VtTabs, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import { BOARD_ROLES, COLUMN_ROLES, MAX_BYTES, MAX_FILES, acceptable, importApi, putFile, type FieldChoice, type ImportFile, type ImportOptions, type ImportPlan, type ImportRun, type PersonChoice } from '@/import/api'
import AsanaTokenCard from '@/import/AsanaTokenCard.vue'
import MondayTokenCard from '@/import/MondayTokenCard.vue'
import MapStep from '@/import/MapStep.vue'
import OptionsStep from '@/import/OptionsStep.vue'
import RunStep from '@/import/RunStep.vue'
import { onChanges } from '@/realtime/channels'
import type { ShellProps, WorkspaceItem } from '@/shell'

/**
 * Import from Asana or monday.com (spec 11.2, ADR-0028, Figma 118:7908 Source, 118:8270 Detect). Files go straight to the
 * storage, each one is recognised on the server; the draft is kept under its own URL, so the
 * wizard can be left and picked up again (uiux 5.10). Steps 3–6 arrive with M4.2.
 */
const props = defineProps<{ workspace: WorkspaceItem; runId: string | null; asanaAvailable?: boolean; mondayAvailable?: boolean }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const api = computed(() => importApi(props.workspace.slug))

/** A file in the list: from the server, or one still on its way (or refused before upload). */
interface Row {
  key: string
  name: string
  status: 'uploading' | 'ready' | 'unreadable' | 'refused'
  file: ImportFile | null
  reason: string | null
}

const run = ref<ImportRun | null>(null)
const pending = ref<Row[]>([])
const step = ref(0)
const tab = ref('')
const dragging = ref(false)
const confirmDiscard = ref(false)
const picker = ref<HTMLInputElement | null>(null)

const steps = computed(() => ['source', 'detect', 'map', 'options', 'run', 'report'].map((id) => ({ id, label: t(`import.steps.${id}`) })))
const rows = computed<Row[]>(() => [
  ...(run.value?.files ?? []).map((f): Row => ({ key: f.id, name: f.name, status: f.status, file: f, reason: f.error_code })),
  ...pending.value,
])
const ready = computed(() => (run.value?.files ?? []).filter((f) => f.status === 'ready'))
const busy = computed(() => rows.value.some((r) => r.status === 'uploading'))
const current = computed(() => ready.value.find((f) => f.id === tab.value) ?? ready.value[0] ?? null)
const totals = computed(() => ready.value.reduce((sum, f) => ({ tasks: sum.tasks + (f.counts?.tasks ?? 0), subtasks: sum.subtasks + (f.counts?.subtasks ?? 0) }), { tasks: 0, subtasks: 0 }))

onMounted(async () => {
  if (!props.runId) return
  try {
    run.value = await api.value.get(props.runId)
    // A run that left the draft opens where it stands: running (5) or its report (6).
    if (run.value.status !== 'draft') step.value = run.value.status === 'queued' || run.value.status === 'running' ? 4 : 5
    if (step.value >= 4) follow()
  } catch {
    toast({ variant: 'error', title: t('import.loadFailed') })
  }
})

// Projects chosen through the token are read in the background: their rows wait as "uploading".
let fetching: ReturnType<typeof setInterval> | null = null
async function watchFetching() {
  if (!run.value) return
  run.value = await api.value.get(run.value.id)
  if (fetching) clearInterval(fetching)
  fetching = setInterval(async () => {
    if (!run.value) return
    try {
      run.value = await api.value.get(run.value.id)
    } catch {
      return
    }
    if (!run.value.files.some((f) => f.status === 'uploading') && fetching) {
      clearInterval(fetching)
      fetching = null
    }
  }, 2500)
}
onBeforeUnmount(() => fetching && clearInterval(fetching))

// Steps 3–4: the plan of the run, the choices made on it.
const page = usePage()
const shell = computed(() => (page?.props?.shell ?? null) as ShellProps | null)
const plan = ref<ImportPlan | null>(null)
const people = ref<Record<string, PersonChoice>>({})
const fieldChoices = ref<Record<string, Record<string, FieldChoice>>>({})
const options = ref<ImportOptions>({ completed: 'all', visibility: 'workspace', keep_dates: true, milestones: true, email_report: true, targets: {} })
const projects = computed(() => (shell.value?.projects ?? []).map((p) => ({ id: p.id, name: p.name })))
const working = ref(false)

async function goMap() {
  if (!run.value) return
  working.value = true
  try {
    plan.value = await api.value.plan(run.value.id)
    // Matched by e-mail where it is a member; nobody is invited or guessed (spec 11.2).
    people.value = Object.fromEntries(plan.value.people.map((p) => [p.key, plan.value?.mapping?.people[p.key] ?? (p.suggested ? { action: 'member', sub: p.suggested } : { action: 'none' })]))
    fieldChoices.value = plan.value.mapping?.fields ?? {}
    if (plan.value.options) options.value = plan.value.options
    step.value = 2
  } catch {
    toast({ variant: 'error', title: t('import.map.loadFailed') })
  } finally {
    working.value = false
  }
}
async function goOptions() {
  if (!run.value) return
  working.value = true
  try {
    await api.value.map(run.value.id, people.value, fieldChoices.value)
    step.value = 3
  } catch {
    toast({ variant: 'error', title: t('import.map.saveFailed') })
  } finally {
    working.value = false
  }
}
async function startImport() {
  if (!run.value) return
  working.value = true
  try {
    await api.value.configure(run.value.id, options.value)
    run.value = await api.value.start(run.value.id)
    step.value = 4
    follow()
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.status === 422 ? t('import.options.invalid') : t('import.options.startFailed') })
  } finally {
    working.value = false
  }
}

// Steps 5–6: the run reports on my own channel; a slow poll covers a missed message.
let stopChannel: (() => void) | null = null
let poll: ReturnType<typeof setInterval> | null = null
const changedSince = ref(0)
async function refresh() {
  if (!run.value) return
  try {
    run.value = await api.value.get(run.value.id)
    if (run.value.status !== 'queued' && run.value.status !== 'running') {
      step.value = 5
      stopFollowing()
    }
  } catch {
    // the next message or poll tries again
  }
}
function follow() {
  stopFollowing()
  const sub = shell.value?.user.sub
  if (sub) stopChannel = onChanges(`user.${sub}`, (change) => change.type === 'import' && change.id === run.value?.id && void refresh())
  poll = setInterval(() => void refresh(), 3000)
}
function stopFollowing() {
  stopChannel?.()
  stopChannel = null
  if (poll) clearInterval(poll)
  poll = null
}
onBeforeUnmount(stopFollowing)

async function cancelRun() {
  if (!run.value) return
  try {
    run.value = await api.value.cancel(run.value.id)
    if (run.value.status === 'cancelled') step.value = 5
  } catch {
    toast({ variant: 'error', title: t('import.run.cancelFailed') })
  }
}
const confirmUndo = ref(false)
async function askUndo() {
  if (!run.value) return
  try {
    changedSince.value = (await api.value.plan(run.value.id)).changed_since
  } catch {
    changedSince.value = 0
  }
  confirmUndo.value = true
}
async function undo() {
  confirmUndo.value = false
  if (!run.value) return
  try {
    run.value = await api.value.undo(run.value.id)
    toast({ variant: 'success', title: t('import.report.undoneToast') })
  } catch {
    toast({ variant: 'error', title: t('import.report.undoFailed') })
  }
}
async function downloadLog() {
  if (!run.value) return
  try {
    window.location.assign((await api.value.log(run.value.id)).url)
  } catch {
    toast({ variant: 'error', title: t('import.report.logFailed') })
  }
}
function importMore() {
  window.location.assign(`/w/${props.workspace.slug}/import`)
}
const pageHeading = computed(() => {
  const key = ['source', 'detect', 'map', 'options', 'run', 'report'][step.value] ?? 'source'
  if (step.value === 5 && run.value?.status === 'failed') return { title: t('import.run.failedTitle'), sub: '' }
  return { title: t(`import.${key}.title`), sub: t(`import.${key}.subtitle`) }
})

async function ensureRun(): Promise<ImportRun> {
  if (run.value) return run.value
  run.value = await api.value.create()
  // The draft has its own address from now on (uiux 5.10: it can be left and found again).
  window.history.replaceState(window.history.state, '', `/w/${props.workspace.slug}/import/${run.value.id}`)
  return run.value
}

async function add(files: FileList | File[]) {
  for (const file of Array.from(files)) {
    if (rows.value.length >= MAX_FILES) {
      toast({ variant: 'error', title: t('import.source.tooMany', { max: MAX_FILES }) })
      break
    }
    const row: Row = { key: crypto.randomUUID(), name: file.name, status: 'uploading', file: null, reason: null }
    if (!acceptable(file.name) || file.size === 0 || file.size > MAX_BYTES) {
      pending.value.push({ ...row, status: 'refused', reason: file.size > MAX_BYTES ? 'import_too_large' : 'import_unreadable' })
      continue
    }
    pending.value.push(row)
    try {
      const draft = await ensureRun()
      const started = await api.value.addFile(draft.id, file)
      await putFile(started.upload, file)
      run.value = await api.value.uploaded(draft.id, started.id)
      pending.value = pending.value.filter((p) => p.key !== row.key)
    } catch (error) {
      const code = error instanceof HttpError ? error.code : null
      pending.value = pending.value.map((p) => (p.key === row.key ? { ...p, status: 'refused', reason: code ?? 'import_upload_failed' } : p))
      toast({ variant: 'error', title: code === 'files_unavailable' ? t('files.refused.files_unavailable') : t('import.source.uploadFailed', { name: file.name }) })
    }
  }
}

function onPick(event: Event) {
  const input = event.target as HTMLInputElement
  if (input.files) void add(input.files)
  input.value = ''
}
function onDrop(event: DragEvent) {
  dragging.value = false
  if (event.dataTransfer?.files) void add(event.dataTransfer.files)
}

async function remove(row: Row) {
  if (!row.file || !run.value) {
    pending.value = pending.value.filter((p) => p.key !== row.key)
    return
  }
  const before = run.value
  run.value = { ...before, files: before.files.filter((f) => f.id !== row.key) }
  try {
    run.value = await api.value.removeFile(before.id, row.key)
  } catch {
    run.value = before
    toast({ variant: 'error', title: t('import.source.removeFailed') })
  }
}

async function discard() {
  confirmDiscard.value = false
  if (!run.value) return
  try {
    await api.value.discard(run.value.id)
    run.value = null
    pending.value = []
    step.value = 0
    window.history.replaceState(window.history.state, '', `/w/${props.workspace.slug}/import`)
    toast({ variant: 'success', title: t('import.discarded') })
  } catch {
    toast({ variant: 'error', title: t('import.discardFailed') })
  }
}

function describe(row: Row): string {
  const f = row.file
  if (row.status === 'uploading') return t('import.source.uploading')
  if (row.status !== 'ready' || !f) return t(`import.errors.${row.reason ?? 'import_unreadable'}`)
  const kind = t(`import.format.${f.format}`)
  return f.counts
    ? t('import.source.holds', { kind, tasks: f.counts.tasks, subtasks: f.counts.subtasks })
    : t('import.source.rows', { kind, rows: f.detection?.rows ?? 0 })
}
function statusTone(row: Row): 'success' | 'danger' | 'neutral' {
  return row.status === 'ready' ? 'success' : row.status === 'uploading' ? 'neutral' : 'danger'
}

function goDetect() {
  tab.value = ready.value[0]?.id ?? ''
  step.value = 1
}

// Step 2: the facts of the chosen file and its first rows.
const fileTabs = computed(() => ready.value.map((f) => ({ id: f.id, label: f.name })))
const number = (n: number) => new Intl.NumberFormat(locale.value).format(n)
const facts = computed(() => {
  const f = current.value
  if (!f?.detection) return []
  const d = f.detection
  return [
    { key: 'format', value: t(`import.format.${d.format}`) },
    { key: 'encoding', value: t(`import.encoding.${d.encoding}`) },
    { key: 'delimiter', value: d.delimiter === null ? t('import.detect.none') : t(`import.delimiter.${{ ',': 'comma', ';': 'semicolon', '\t': 'tab', '|': 'pipe' }[d.delimiter] ?? 'comma'}`) },
    { key: 'rows', value: f.counts ? t('import.detect.rowsValue', { tasks: number(f.counts.tasks + f.counts.subtasks), sections: number(f.counts.sections) }) : number(d.rows) },
    { key: 'subtasks', value: number(f.counts?.subtasks ?? 0) },
    { key: 'fields', value: number(f.counts?.fields ?? 0) },
  ]
})
const SHOWN = 5
const preview = computed(() => current.value?.detection?.preview ?? { columns: [], rows: [] })
const previewColumns = computed(() => preview.value.columns.slice(0, 8))
// An Asana JSON preview has field keys, not headers: they are named here, in the reader's language.
const JSON_COLUMNS = ['name', 'section', 'assignee', 'due_on', 'completed']
// Read from the service's own data: our column names, and nothing is missing from it.
const isJson = computed(() => current.value?.format === 'asana_json' || current.value?.format === 'monday_api')
const isBoard = computed(() => current.value?.format === 'monday_xlsx')
const heading = (column: string) => (column === '#section' ? t('import.preview.group') : isJson.value && JSON_COLUMNS.includes(column) ? t(`import.preview.${column}`) : column)
const cell = (column: string, value: string | undefined) => {
  if (!value) return '—'
  return isJson.value && column === 'completed' ? t('import.preview.done') : value
}

// A generic CSV or a monday.com board: which column is what.
const roleOptions = computed(() => [{ value: '', label: t('import.columns.none') }, ...(current.value?.detection?.columns ?? []).map((c) => ({ value: c, label: c }))])
// The board's done label: one of its status column's; not chosen, it is told by its name.
const doneOptions = computed(() => [{ value: '', label: t('import.columns.doneAuto') }, ...(current.value?.detection?.labels?.[current.value.columns?.status ?? ''] ?? []).map((l) => ({ value: l, label: l }))])
async function setRole(role: string, column: string) {
  const f = current.value
  if (!f || !run.value) return
  const columns = { ...(f.columns ?? {}) }
  delete columns.skip
  if (column === '') delete columns[role]
  else columns[role] = column
  if (role === 'status') delete columns.done // another column has other labels
  const skip = (f.columns?.skip ?? '').split(',').filter(Boolean)
  const before = run.value
  run.value = { ...before, files: before.files.map((x) => (x.id === f.id ? { ...x, columns } : x)) }
  try {
    run.value = await api.value.columns(before.id, f.id, columns, skip)
  } catch {
    run.value = before
    toast({ variant: 'error', title: t('import.columns.failed') })
  }
}
</script>

<template>
  <Head :title="t('import.title')" />
  <AppShell :workspace="workspace" :title="t('import.title')" active="import">
    <div class="im">
      <header class="im__head">
        <p class="im__eyebrow">{{ t('import.eyebrow', { workspace: workspace.name }) }}</p>
        <h1 class="im__title">{{ pageHeading.title }}</h1>
        <p v-if="pageHeading.sub" class="im__sub">{{ pageHeading.sub }}</p>
      </header>
      <div class="im__steps"><VtStepper :steps="steps" :current="step" :label="t('import.steps.label')" :status-labels="{ complete: t('import.steps.complete'), current: t('import.steps.current'), upcoming: t('import.steps.upcoming') }" /></div>

      <!-- 1 · Source: export files, or an Asana token (spec 11.1 A / B) -->
      <div v-if="step === 0" class="sources">
      <section class="card" :aria-labelledby="'im-upload'">
        <div class="card__head">
          <h2 id="im-upload" class="card__title"><VtIcon name="file" :size="18" />{{ t('import.source.files') }}</h2>
          <VtBadge tone="accent">{{ t('import.source.quickest') }}</VtBadge>
        </div>
        <p class="muted">{{ t('import.source.howTo') }}</p>
        <p class="muted">{{ t('import.source.howToMonday') }}</p>
        <label class="drop" :class="{ 'is-over': dragging }" @dragover.prevent="dragging = true" @dragleave="dragging = false" @drop.prevent="onDrop">
          <VtIcon name="upload" :size="20" />
          <span class="drop__main">{{ t('import.source.drop') }}</span>
          <span class="muted">{{ t('import.source.limits', { files: MAX_FILES, mb: MAX_BYTES / 1024 / 1024 }) }}</span>
          <input ref="picker" class="drop__input" type="file" multiple accept=".json,.csv,.tsv,.txt,.xlsx" @change="onPick" />
        </label>
        <ul v-if="rows.length > 0" class="files" :aria-label="t('import.source.list')">
          <li v-for="row in rows" :key="row.key" class="files__row">
            <VtIcon name="file" :size="16" />
            <span class="files__text">
              <span class="files__name">{{ row.name }}</span>
              <span class="muted">{{ describe(row) }}</span>
            </span>
            <VtBadge :tone="statusTone(row)">{{ t(`import.status.${row.status}`) }}</VtBadge>
            <button type="button" class="files__x" :aria-label="t('import.source.remove', { name: row.name })" :disabled="row.status === 'uploading'" @click="remove(row)"><VtIcon name="x" :size="14" /></button>
          </li>
        </ul>
        <p class="muted">{{ t('import.source.brings') }}</p>
      </section>
      <div class="sources__tokens">
        <AsanaTokenCard :available="asanaAvailable === true" :api="api" :ensure-run="ensureRun" :on-chosen="watchFetching" />
        <MondayTokenCard v-if="mondayAvailable === true" :api="api" :ensure-run="ensureRun" :on-chosen="watchFetching" />
      </div>
      </div>

      <!-- 2 · Detect -->
      <template v-else-if="step === 1 && current">
        <div v-if="fileTabs.length > 1" class="im__tabs"><VtTabs v-model="tab" :tabs="fileTabs" :label="t('import.detect.files')" /></div>
        <dl class="facts">
          <div v-for="fact in facts" :key="fact.key" class="fact">
            <dt class="muted">{{ t(`import.detect.${fact.key}`) }}</dt>
            <dd class="fact__value">{{ fact.value }}</dd>
          </div>
        </dl>
        <section v-if="current.format === 'generic_csv'" class="card" aria-labelledby="im-columns">
          <h2 id="im-columns" class="card__title">{{ t('import.columns.title') }}</h2>
          <p class="muted">{{ t('import.columns.subtitle') }}</p>
          <div class="roles">
            <label v-for="role in COLUMN_ROLES" :key="role" class="roles__item">
              <span class="muted">{{ t(`import.columns.roles.${role}`) }}</span>
              <VtSelect :model-value="current.columns?.[role] ?? ''" :options="roleOptions" @update:model-value="(v: string | number) => setRole(role, String(v))" />
            </label>
          </div>
          <p v-if="!current.counts" class="im__warn" role="alert">{{ t('import.columns.needTitle') }}</p>
        </section>
        <section v-else-if="isBoard" class="card" aria-labelledby="im-columns">
          <h2 id="im-columns" class="card__title">{{ t('import.columns.boardTitle') }}</h2>
          <p class="muted">{{ t('import.columns.boardSubtitle') }}</p>
          <div class="roles">
            <label v-for="role in BOARD_ROLES" :key="role" class="roles__item">
              <span class="muted">{{ t(`import.columns.roles.${role}`) }}</span>
              <VtSelect :model-value="current.columns?.[role] ?? ''" :options="role === 'done' ? doneOptions : roleOptions" :disabled="role === 'done' && !current.columns?.status" @update:model-value="(v: string | number) => setRole(role, String(v))" />
            </label>
          </div>
        </section>
        <div class="scroll">
          <table class="tbl">
            <thead>
              <tr><th v-for="column in previewColumns" :key="column" scope="col">{{ heading(column) }}</th></tr>
            </thead>
            <tbody>
              <tr v-for="(row, i) in preview.rows.slice(0, SHOWN)" :key="i">
                <td v-for="column in previewColumns" :key="column">{{ cell(column, row[column]) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p class="note" role="note">
          <VtIcon name="info" :size="16" />
          <span>{{ t('import.detect.showing', { shown: Math.min(SHOWN, current.detection?.rows ?? 0), total: current.detection?.rows ?? 0 }) }}
            <template v-if="!isJson"> {{ t(isBoard ? 'import.detect.xlsxLacks' : 'import.detect.csvLacks') }}</template></span>
        </p>
      </template>

      <MapStep v-else-if="step === 2 && plan" :plan="plan" :people="people" :fields="fieldChoices"
        :on-person="(key: string, choice: PersonChoice) => (people = { ...people, [key]: choice })"
        :on-field="(file: string, key: string, choice: FieldChoice) => (fieldChoices = { ...fieldChoices, [file]: { ...(fieldChoices[file] ?? {}), [key]: choice } })" />
      <OptionsStep v-else-if="step === 3 && plan" :plan="plan" :options="options" :people="people" :projects="projects" :on-change="(o: ImportOptions) => (options = o)" />
      <RunStep v-else-if="step >= 4 && run" :run="run" :slug="workspace.slug" :changed-since="changedSince" :on-cancel="cancelRun" :on-undo="askUndo" :on-log="downloadLog" :on-more="importMore" />

      <footer v-if="step < 4" class="im__foot">
        <span class="muted">
          <template v-if="step === 0 && run">{{ t('import.source.otherSources') }}</template>
          <template v-else-if="step === 1">{{ t('import.detect.totals', { files: ready.length, tasks: number(totals.tasks), subtasks: number(totals.subtasks) }) }}</template>
          <template v-else-if="step === 2">{{ t('import.map.footer', { invited: Object.values(people).filter((p) => p.action === 'invite').length, fields: plan?.files.reduce((n, f) => n + f.fields.filter((x) => fieldChoices[f.id]?.[x.key]?.action !== 'skip').length, 0) ?? 0 }) }}</template>
          <template v-else-if="step === 3">{{ t('import.options.footer') }}</template>
        </span>
        <span class="im__actions">
          <VtButton v-if="run" variant="ghost" @click="confirmDiscard = true">{{ t('import.discard') }}</VtButton>
          <VtButton v-if="step > 0" variant="ghost" @click="step = step - 1">{{ t('import.back') }}</VtButton>
          <VtButton v-if="step === 0" :disabled="ready.length === 0 || busy" @click="goDetect">{{ t('import.source.continue', { count: ready.length }) }}</VtButton>
          <VtButton v-else-if="step === 1" :disabled="working || ready.some((f) => !f.counts)" @click="goMap">{{ t('import.detect.continue') }}</VtButton>
          <VtButton v-else-if="step === 2" :disabled="working" @click="goOptions">{{ t('import.map.continue') }}</VtButton>
          <VtButton v-else :disabled="working" @click="startImport">{{ t('import.options.start') }}</VtButton>
        </span>
      </footer>
    </div>

    <VtModal :open="confirmUndo" :title="t('import.confirmUndo.title')" @close="confirmUndo = false">
      <p>{{ t('import.confirmUndo.body') }}</p>
      <p v-if="changedSince > 0" class="im__warn">{{ t('import.confirmUndo.changed', { count: changedSince }) }}</p>
      <template #footer>
        <VtButton variant="ghost" @click="confirmUndo = false">{{ t('import.confirmUndo.cancel') }}</VtButton>
        <VtButton variant="danger" @click="undo">{{ t('import.confirmUndo.confirm') }}</VtButton>
      </template>
    </VtModal>
    <VtModal :open="confirmDiscard" :title="t('import.confirmDiscard.title')" @close="confirmDiscard = false">
      <p>{{ t('import.confirmDiscard.body') }}</p>
      <template #footer>
        <VtButton variant="ghost" @click="confirmDiscard = false">{{ t('import.confirmDiscard.cancel') }}</VtButton>
        <VtButton variant="danger" @click="discard">{{ t('import.confirmDiscard.confirm') }}</VtButton>
      </template>
    </VtModal>
  </AppShell>
</template>

<style scoped>
.im {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-5);
  max-width: calc(var(--vt-space-14) * 20);
  min-width: 0;
}
.im__eyebrow {
  margin: 0 0 var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.im__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.im__sub,
.muted {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.im__steps,
.im__tabs,
.scroll {
  max-width: 100%;
  overflow-x: auto;
}
.sources {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: start;
}
.sources__tokens {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-4);
}
@media (max-width: 900px) {
  .sources {
    grid-template-columns: minmax(0, 1fr);
  }
}
.card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-3);
  padding: var(--vt-space-5);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.card__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
}
.card__title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  font: var(--vt-type-heading-h3-size) / 1.3 var(--vt-font-display);
}
.drop {
  position: relative;
  display: grid;
  justify-items: center;
  gap: var(--vt-space-1);
  padding: var(--vt-space-8) var(--vt-space-4);
  border: 1px dashed var(--vt-border-strong);
  border-radius: var(--vt-radius-md);
  text-align: center;
  cursor: pointer;
}
.drop.is-over,
.drop:focus-within {
  border-color: var(--vt-accent);
  background: var(--vt-surface-2);
}
.drop__main {
  font: var(--vt-type-body-s-medium);
}
.drop__input {
  position: absolute;
  inset: 0;
  opacity: 0;
  cursor: pointer;
}
.files {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.files__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.files__text {
  display: grid;
  flex: 1;
  min-width: 0;
}
.files__name {
  overflow: hidden;
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.files__x {
  display: inline-grid;
  place-items: center;
  padding: var(--vt-space-1);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.files__x:hover,
.files__x:focus-visible {
  color: var(--vt-text-primary);
}
.facts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 2), 1fr));
  gap: var(--vt-space-3);
  margin: 0;
}
.fact {
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.fact__value {
  margin: var(--vt-space-1) 0 0;
  font: var(--vt-type-body-s-medium);
}
.roles {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(calc(var(--vt-space-14) * 3), 1fr));
  gap: var(--vt-space-3);
}
.roles__item {
  display: grid;
  gap: var(--vt-space-1);
}
.tbl {
  width: 100%;
  border-collapse: collapse;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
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
  max-width: calc(var(--vt-space-14) * 4);
  overflow: hidden;
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tbl tr:last-child td {
  border-bottom: 0;
}
.note {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  margin: 0;
  padding: var(--vt-space-3) var(--vt-space-4);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-md);
  font: var(--vt-type-body-s);
}
.im__warn {
  margin: 0;
  color: var(--vt-status-warning);
  font: var(--vt-type-body-s);
}
.im__foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
}
.im__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
</style>
