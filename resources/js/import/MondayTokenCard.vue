<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { MAX_FILES, type importApi } from './api'
import TokenCard, { type TokenChoice } from './TokenCard.vue'

/** M8.1.3 (ADR-0028): connect with a monday.com API token, pick the boards. Shown only once it is switched on. */
const props = defineProps<{
  api: ReturnType<typeof importApi>
  ensureRun: () => Promise<{ id: string }>
  onChosen: () => void
}>()
const { t } = useI18n()

const CODES = ['import_monday_token_rejected', 'import_monday_unreachable', 'import_monday_daily_limit', 'import_service_busy', 'import_too_many_files', 'import_one_service', 'import_token_gone']
const connected = ref<string | null>(null)
const boards = ref<{ id: string; name: string; workspace: string | null }[]>([])
const chosen = ref<Set<string>>(new Set())
const busy = ref(false)
const error = ref<string | null>(null)
const runId = ref('')

async function attempt(work: () => Promise<void>) {
  busy.value = true
  error.value = null
  try {
    await work()
  } catch (e) {
    const code = e instanceof HttpError ? (e.code ?? '') : ''
    if (code === 'import_token_gone') connected.value = null // back to the token field: nothing here works without it
    error.value = code === 'files_unavailable' ? t('files.refused.files_unavailable') : CODES.includes(code) ? t(`import.errors.${code}`) : t('import.monday.failed')
  } finally {
    busy.value = false
  }
}
const connect = (token: string) =>
  attempt(async () => {
    runId.value = (await props.ensureRun()).id
    const { name } = await props.api.mondayConnect(runId.value, token)
    boards.value = await props.api.mondayBoards(runId.value)
    connected.value = name
  })
const choose = () =>
  attempt(async () => {
    await props.api.mondayChoose(runId.value, boards.value.filter((b) => chosen.value.has(b.id)).map((b) => ({ id: b.id, name: b.name })))
    props.onChosen()
  })
function toggle(id: string, on: boolean) {
  const next = new Set(chosen.value)
  if (on) next.add(id)
  else next.delete(id)
  chosen.value = next
}
const items = computed<TokenChoice[]>(() => boards.value.map((b) => ({ id: b.id, name: b.name, note: b.workspace })))
</script>

<template>
  <TokenCard service="monday" :title="t('import.monday.title')" :brings="t('import.monday.brings')" :placeholder="t('import.monday.placeholder')" available
    :connected="connected" :list="t('import.monday.boards')" :items="items" :chosen="chosen" :max="MAX_FILES"
    :choose-label="t('import.monday.choose', { count: chosen.size })" :busy="busy" :error="error" @connect="connect" @toggle="toggle" @choose="choose" />
</template>
