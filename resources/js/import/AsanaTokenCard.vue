<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtBadge, VtButton, VtCheckbox, VtIcon, VtSelect, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import type { importApi } from './api'

/**
 * Spec 11.1 B (Figma 118:7908, right card): connect with an Asana personal access token, pick the
 * projects. The token goes to the server once, is never shown again, and is gone when the run ends.
 */
const props = defineProps<{
  available: boolean
  api: ReturnType<typeof importApi>
  ensureRun: () => Promise<{ id: string }>
  onChosen: () => void
}>()
const { t } = useI18n()
const { toast } = useToast()

const token = ref('')
const connected = ref<{ name: string; workspaces: { gid: string; name: string }[] } | null>(null)
const workspace = ref('')
const projects = ref<{ gid: string; name: string; archived: boolean; team: string | null }[]>([])
const chosen = ref<Set<string>>(new Set())
const busy = ref(false)
const runId = ref('')

async function connect() {
  busy.value = true
  try {
    const run = await props.ensureRun()
    runId.value = run.id
    connected.value = await props.api.asanaConnect(run.id, token.value)
    token.value = '' // the browser does not keep it either
    workspace.value = connected.value.workspaces[0]?.gid ?? ''
    if (workspace.value) await loadProjects()
  } catch (error) {
    const code = error instanceof HttpError ? error.code : null
    toast({ variant: 'error', title: code === 'files_unavailable' ? t('files.refused.files_unavailable') : t(`import.api.errors.${code === 'import_token_rejected' || code === 'import_asana_unreachable' || code === 'import_api_unavailable' ? code : 'failed'}`) })
  } finally {
    busy.value = false
  }
}
async function loadProjects() {
  try {
    projects.value = await props.api.asanaProjects(runId.value, workspace.value)
    chosen.value = new Set(projects.value.filter((p) => !p.archived).map((p) => p.gid))
  } catch {
    toast({ variant: 'error', title: t('import.api.errors.failed') })
  }
}
function toggle(gid: string, on: boolean) {
  const next = new Set(chosen.value)
  if (on) next.add(gid)
  else next.delete(gid)
  chosen.value = next
}
async function choose() {
  busy.value = true
  try {
    await props.api.asanaChoose(runId.value, workspace.value, projects.value.filter((p) => chosen.value.has(p.gid)).map((p) => ({ gid: p.gid, name: p.name })))
    props.onChosen()
  } catch {
    toast({ variant: 'error', title: t('import.api.errors.failed') })
  } finally {
    busy.value = false
  }
}
const workspaces = computed(() => (connected.value?.workspaces ?? []).map((w) => ({ value: w.gid, label: w.name })))
</script>

<template>
  <section class="card" aria-labelledby="im-token">
    <div class="card__head">
      <h2 id="im-token" class="card__title"><VtIcon name="key" :size="18" />{{ t('import.api.title') }}</h2>
      <VtBadge tone="success">{{ t('import.api.complete') }}</VtBadge>
    </div>
    <p class="muted">{{ t('import.api.brings') }}</p>
    <p v-if="!available" class="muted" role="note">{{ t('import.api.unavailable') }}</p>
    <template v-else-if="!connected">
      <label class="field">
        <span class="muted">{{ t('import.api.token') }}</span>
        <span class="row">
          <input v-model="token" class="input" type="password" autocomplete="off" spellcheck="false" :placeholder="t('import.api.placeholder')" />
          <VtButton :disabled="busy || token.trim().length < 10" @click="connect">{{ t('import.api.connect') }}</VtButton>
        </span>
      </label>
    </template>
    <template v-else>
      <p class="ok"><VtIcon name="check" :size="16" />{{ t('import.api.connected', { name: connected.name }) }}</p>
      <label v-if="workspaces.length > 1" class="field">
        <span class="muted">{{ t('import.api.workspace') }}</span>
        <VtSelect :model-value="workspace" :options="workspaces" @update:model-value="(v: string | number) => ((workspace = String(v)), loadProjects())" />
      </label>
      <ul class="list" :aria-label="t('import.api.projects')">
        <li v-for="project in projects" :key="project.gid" class="list__row">
          <VtCheckbox :model-value="chosen.has(project.gid)" @update:model-value="(v: boolean) => toggle(project.gid, v)">{{ project.archived ? t('import.api.archived', { name: project.name }) : project.name }}</VtCheckbox>
          <span v-if="project.team" class="muted">{{ project.team }}</span>
        </li>
      </ul>
      <VtButton :disabled="busy || chosen.size === 0" @click="choose">{{ t('import.api.choose', { count: chosen.size }) }}</VtButton>
    </template>
    <p class="muted"><VtIcon name="shield" :size="14" />{{ t('import.api.safety') }}</p>
  </section>
</template>

<style scoped>
.card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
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
.muted {
  display: flex;
  align-items: center;
  gap: var(--vt-space-1);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.field {
  display: grid;
  gap: var(--vt-space-1);
}
.row {
  display: flex;
  gap: var(--vt-space-2);
}
.input {
  flex: 1;
  min-width: 0;
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.ok {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-success);
  font: var(--vt-type-body-s-medium);
}
.list {
  display: grid;
  gap: var(--vt-space-1);
  max-height: calc(var(--vt-space-14) * 5);
  margin: 0;
  padding: var(--vt-space-2);
  overflow-y: auto;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  list-style: none;
}
.list__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
}
</style>
