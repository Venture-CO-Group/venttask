<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { VtButton, VtCheckbox, VtIcon, VtModal, VtSelect, useToast, type VtSelectOption } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import type { WorkspaceItem } from '@/shell'
import { COPY_OPTIONS, copyWorkspaceApi, type CopyAnswer, type CopyBody, type CopyDestination, type CopyOption } from './copyWorkspace'

/**
 * M7.13 (ADR-0026; Figma 167:26646 + dev notes 1–5): "Copy to another workspace". The target is one
 * of my other workspaces (the server's list); its projects come from it (editor and up may add — the
 * others are listed "View only" and blocked inline), then a section. What to copy: all on by default.
 * The info box is fixed copy. Copy task posts once (Idempotency-Key; Retry resends the same attempt):
 * success → "Copied to …" with Open; skipped fields → an info toast naming them; failure → a danger
 * toast with Retry, nothing created. The copy's Undo lives in the target (its trash); nothing of this
 * workspace is named there.
 */
const props = defineProps<{
  slug: string
  task: { id: string; title: string }
  subtasks: number
  /** Every workspace of mine (the shell's list); the current one is shown, not chosen. */
  workspaces: WorkspaceItem[]
}>()
const emit = defineEmits<{ close: [] }>()
const { t, locale } = useI18n()
const { toast } = useToast()

const ready = ref(false)
onMounted(() => void loadNamespace('projectops').catch(() => undefined).then(() => (ready.value = true)))

const current = computed(() => props.workspaces.find((w) => w.slug === props.slug) ?? null)
const others = computed(() => props.workspaces.filter((w) => w.slug !== props.slug))
const targetId = ref<string>(others.value[0]?.id ?? '')
const target = computed(() => others.value.find((w) => w.id === targetId.value) ?? null)
const workspaceOptions = computed<VtSelectOption[]>(() => [
  ...others.value.map((w) => ({ label: w.name, value: w.id })),
  ...(current.value ? [{ label: t('projectops.copyWorkspace.currentWorkspace', { name: current.value.name }), value: current.value.id, disabled: true }] : []),
])

// The target's projects and sections, read from the target (its own scope).
const projects = ref<CopyDestination[]>([])
const loading = ref(false)
const loadFailed = ref(false)
const projectId = ref<string>('')
const sectionId = ref<string>('')
async function loadDestinations(): Promise<void> {
  const ws = target.value
  projects.value = []
  projectId.value = ''
  sectionId.value = ''
  loadFailed.value = false
  if (!ws) return
  loading.value = true
  try {
    const { projects: list } = await copyWorkspaceApi.destinations(ws.slug)
    if (target.value?.id !== ws.id) return // another workspace was picked meanwhile
    projects.value = list
    projectId.value = list.find((p) => p.can_add)?.id ?? ''
  } catch {
    loadFailed.value = true
    toast({ variant: 'error', title: t('projectops.copyWorkspace.loadFailed') })
  } finally {
    loading.value = false
  }
}
watch(targetId, () => void loadDestinations(), { immediate: true })

const project = computed(() => projects.value.find((p) => p.id === projectId.value) ?? null)
watch(project, (p) => (sectionId.value = p?.sections[0]?.id ?? ''))
const projectOptions = computed<VtSelectOption[]>(() => [
  ...projects.value.map((p) => ({ label: p.can_add ? p.name : t('projectops.copyWorkspace.viewOnlyOption', { name: p.name }), value: p.id })),
  { label: t('projectops.copyWorkspace.noProject'), value: '' },
])
const sectionOptions = computed<VtSelectOption[]>(() => (project.value?.sections ?? []).map((s) => ({ label: s.name, value: s.id })))
// Dev note 1: a "View only" project stays pickable but blocks with an inline error.
const readOnly = computed(() => project.value !== null && !project.value.can_add)

const include = ref<Record<CopyOption, boolean>>({ subtasks: true, description: true, labels: true, custom_fields: true, due_dates: true })
const rows = computed<{ key: CopyOption; label: string }[]>(() => [
  { key: 'subtasks', label: props.subtasks > 0 ? t('projectops.copyWorkspace.subtasksCount', { count: props.subtasks }) : t('projectops.copyWorkspace.subtasks') },
  { key: 'description', label: t('projectops.copyWorkspace.description') },
  { key: 'labels', label: t('projectops.copyWorkspace.labels') },
  { key: 'custom_fields', label: t('projectops.copyWorkspace.customFields') },
  { key: 'due_dates', label: t('projectops.copyWorkspace.dueDates') },
])

const busy = ref(false)
const canCopy = computed(() => target.value !== null && !loading.value && !loadFailed.value && !readOnly.value && !busy.value)
const quoted = (names: string[]) => new Intl.ListFormat(locale.value, { type: 'conjunction' }).format(names.map((name) => t('projectops.copyWorkspace.quoted', { name })))

function openCopy(answer: CopyAnswer): void {
  window.location.assign(`/w/${encodeURIComponent(answer.data.workspace.slug)}?task=${encodeURIComponent(answer.data.id)}`)
}

function done(answer: CopyAnswer): void {
  const where = answer.data.project
    ? (answer.data.section ? t('projectops.copyWorkspace.doneWhere', { project: answer.data.project.name, section: answer.data.section.name }) : t('projectops.copyWorkspace.doneProject', { project: answer.data.project.name }))
    : t('projectops.copyWorkspace.donePrivate')
  toast({ variant: 'success', title: t('projectops.copyWorkspace.done', { workspace: answer.data.workspace.name }), description: where, action: { label: t('projectops.copyWorkspace.open'), onAction: () => openCopy(answer) } })
  if (answer.skipped.fields.length > 0) {
    toast({ variant: 'info', title: t('projectops.copyWorkspace.fieldsSkipped', { count: answer.skipped.fields.length }), description: t('projectops.copyWorkspace.fieldsSkippedWhy', { names: quoted(answer.skipped.fields) }) })
  }
  // ADR-0026: the requester learns what was left out, with counts — the assignees too.
  if (answer.skipped.assignees > 0) {
    toast({ variant: 'info', title: t('projectops.copyWorkspace.assigneesSkipped', { count: answer.skipped.assignees }), description: t('projectops.copyWorkspace.assigneesSkippedWhy') })
  }
  if (answer.skipped.labels.length > 0) {
    toast({ variant: 'info', title: t('projectops.copyWorkspace.labelsSkipped', { count: answer.skipped.labels.length }), description: t('projectops.copyWorkspace.labelsSkippedWhy', { names: quoted(answer.skipped.labels) }) })
  }
}

/** One attempt: its body and key are kept, so Retry cannot make a second copy. */
async function attempt(body: CopyBody, key: string): Promise<void> {
  busy.value = true
  try {
    const answer = await copyWorkspaceApi.copy(props.slug, props.task.id, body, key)
    emit('close')
    done(answer)
  } catch (error) {
    // Dev note 1: the project became read-only meanwhile — said in the dialog, which stays open.
    if (error instanceof HttpError && error.code === 'copy_project_read_only') {
      const p = projects.value.find((x) => x.id === body.project_id)
      if (p) p.can_add = false
      return
    }
    // Rule 6: never silent — nothing was created; Retry sends the same attempt again.
    toast({ variant: 'error', title: t('projectops.copyWorkspace.failed'), description: t('projectops.copyWorkspace.failedWhy'), action: { label: t('actions.retry'), onAction: () => void attempt(body, key) } })
  } finally {
    busy.value = false
  }
}

function submit(): void {
  if (!canCopy.value || !target.value) return
  const body: CopyBody = {
    workspace_id: target.value.id,
    project_id: project.value?.id ?? null,
    section_id: project.value && sectionId.value ? sectionId.value : null,
    options: Object.fromEntries(COPY_OPTIONS.map((o) => [o, include.value[o]])) as Record<CopyOption, boolean>,
  }
  void attempt(body, crypto.randomUUID())
}
</script>

<template>
  <VtModal v-if="ready" :open="true" :title="t('projectops.copyWorkspace.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <p v-if="busy" class="cw__progress" role="status" data-testid="copy-workspace-progress">{{ t('projectops.copyWorkspace.copying', { count: include.subtasks ? subtasks : 0 }) }}</p>
    <form v-else class="cw" data-testid="copy-workspace-dialog" @submit.prevent="submit">
      <div class="cw__task">
        <VtIcon name="check" :size="14" />
        <span class="cw__title">{{ task.title }}</span>
        <span class="cw__note">{{ t('projectops.copyWorkspace.originalStays') }}</span>
      </div>

      <label class="cw__field">
        <span class="cw__label">{{ t('projectops.copyWorkspace.workspace') }}</span>
        <VtSelect :model-value="targetId" @update:model-value="(v) => (targetId = String(v))" icon="building" :options="workspaceOptions" data-testid="copy-workspace-target" />
        <span class="cw__hint">{{ t('projectops.copyWorkspace.workspaceHint') }}</span>
      </label>

      <div class="cw__row">
        <label class="cw__field">
          <span class="cw__label">{{ t('projectops.copyWorkspace.project') }}</span>
          <VtSelect :model-value="projectId" @update:model-value="(v) => (projectId = String(v))" icon="folder" :options="projectOptions" :disabled="loading" :invalid="readOnly" data-testid="copy-workspace-project" />
        </label>
        <label v-if="project && sectionOptions.length > 0" class="cw__field">
          <span class="cw__label">{{ t('projectops.copyWorkspace.section') }}</span>
          <VtSelect :model-value="sectionId" @update:model-value="(v) => (sectionId = String(v))" :options="sectionOptions" data-testid="copy-workspace-section" />
        </label>
      </div>
      <p v-if="readOnly && project" class="cw__error" role="alert" data-testid="copy-workspace-readonly">
        <VtIcon name="alert" :size="12" />{{ t('projectops.copyWorkspace.readOnly', { project: project.name }) }}
      </p>

      <fieldset class="cw__options">
        <legend class="cw__label">{{ t('projectops.copyWorkspace.include') }}</legend>
        <div class="cw__box">
          <VtCheckbox v-for="row in rows" :key="row.key" v-model="include[row.key]" :data-testid="`copy-workspace-${row.key}`">{{ row.label }}</VtCheckbox>
        </div>
      </fieldset>

      <section class="cw__info" :aria-label="t('projectops.copyWorkspace.goodToKnow')">
        <p class="cw__info-head"><VtIcon name="info" :size="14" />{{ t('projectops.copyWorkspace.goodToKnow') }}</p>
        <ul class="cw__list">
          <li>{{ t('projectops.copyWorkspace.infoMentions') }}</li>
          <li>{{ t('projectops.copyWorkspace.infoNotCopied') }}</li>
          <li>{{ t('projectops.copyWorkspace.infoAssignee') }}</li>
          <li>{{ t('projectops.copyWorkspace.infoFields') }}</li>
        </ul>
      </section>
      <button type="submit" hidden />
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
      <VtButton :icon="busy ? 'refresh' : 'copy'" :loading="busy" :disabled="!canCopy" data-testid="copy-workspace-submit" @click="submit">
        {{ busy ? t('projectops.copyWorkspace.copyingButton') : t('projectops.copyWorkspace.submit') }}
      </VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.cw {
  display: grid;
  gap: var(--vt-space-3);
}
.cw__progress {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.cw__task {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
}
.cw__title {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.cw__note {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cw__field {
  display: grid;
  flex: 1;
  gap: var(--vt-space-2);
  min-width: 0;
}
.cw__label {
  padding: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cw__hint {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cw__row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.cw__row > .cw__field {
  flex: 1 1 calc(var(--vt-space-10) * 4);
}
.cw__error {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.cw__options {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  border: 0;
}
.cw__box {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.cw__info {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-status-info-soft);
}
.cw__info-head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-info);
  font: var(--vt-type-body-s-medium);
}
.cw__list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding-left: var(--vt-space-4);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
