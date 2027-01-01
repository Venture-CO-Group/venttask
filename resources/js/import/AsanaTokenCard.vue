<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtSelect, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { MAX_FILES, type importApi } from './api'
import TokenCard, { type TokenChoice } from './TokenCard.vue'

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

const connected = ref<{ name: string; workspaces: { gid: string; name: string }[] } | null>(null)
const workspace = ref('')
const projects = ref<{ gid: string; name: string; archived: boolean; team: string | null }[]>([])
const chosen = ref<Set<string>>(new Set())
const busy = ref(false)
const runId = ref('')

const API = ['import_token_rejected', 'import_asana_unreachable', 'import_api_unavailable']
const IMPORT = ['import_one_service', 'import_service_busy', 'import_too_many_files', 'import_token_gone']
function refused(error: unknown) {
  const code = error instanceof HttpError ? (error.code ?? '') : ''
  if (code === 'import_token_gone') connected.value = null // back to the token field: nothing here works without it
  toast({
    variant: 'error',
    title: code === 'files_unavailable' ? t('files.refused.files_unavailable') : IMPORT.includes(code) ? t(`import.errors.${code}`) : t(`import.api.errors.${API.includes(code) ? code : 'failed'}`),
  })
}

async function connect(token: string) {
  busy.value = true
  try {
    const run = await props.ensureRun()
    runId.value = run.id
    connected.value = await props.api.asanaConnect(run.id, token)
    workspace.value = connected.value.workspaces[0]?.gid ?? ''
    if (workspace.value) await loadProjects()
  } catch (error) {
    refused(error)
  } finally {
    busy.value = false
  }
}
async function loadProjects() {
  try {
    projects.value = await props.api.asanaProjects(runId.value, workspace.value)
    chosen.value = new Set(projects.value.filter((p) => !p.archived).map((p) => p.gid))
  } catch (error) {
    refused(error)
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
  } catch (error) {
    refused(error)
  } finally {
    busy.value = false
  }
}
const items = computed<TokenChoice[]>(() => projects.value.map((p) => ({ id: p.gid, name: p.archived ? t('import.api.archived', { name: p.name }) : p.name, note: p.team })))
const workspaces = computed(() => (connected.value?.workspaces ?? []).map((w) => ({ value: w.gid, label: w.name })))
</script>

<template>
  <TokenCard service="asana" :title="t('import.api.title')" :brings="t('import.api.brings')" :placeholder="t('import.api.placeholder')" :available="available"
    :connected="connected?.name ?? null" :list="t('import.api.projects')" :items="items" :chosen="chosen" :max="MAX_FILES"
    :choose-label="t('import.api.choose', { count: chosen.size })" :busy="busy" @connect="connect" @toggle="toggle" @choose="choose">
    <label v-if="workspaces.length > 1" class="field">
      <span class="muted">{{ t('import.api.workspace') }}</span>
      <VtSelect :model-value="workspace" :options="workspaces" @update:model-value="(v: string | number) => ((workspace = String(v)), loadProjects())" />
    </label>
  </TokenCard>
</template>

<style scoped>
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
</style>
