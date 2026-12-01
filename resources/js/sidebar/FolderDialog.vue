<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { VtButton, VtField, VtInput, VtModal, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { sidebarApi } from './api'

/**
 * New folder / Rename folder (M6.10, Figma 152:25801 + dev note 3 of 152:25876): the name (1–60
 * characters, unique in the workspace — the server's refusal "A folder with this name exists" shows
 * under the field), "Visible to everyone; private projects inside stay private." It saves itself and
 * stays open until the server agrees; any other failure is an error toast (rule 6). Loaded on first
 * use, with its texts (the folders namespace).
 */
const FOLDER_NAME_MAX = 60 // Figma 152:25876 dev note 3 (the API takes up to 80, ManageFolders::NAME_MAX)
const props = defineProps<{ slug: string; mode: 'create' | 'rename'; folderId?: string | null; initial?: string }>()
const emit = defineEmits<{ saved: [folder: { id: string; name: string }]; close: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const name = ref(props.initial ?? '')
const busy = ref(false)
const taken = ref(false)
const ready = ref(false)
onMounted(() => loadNamespace('folders').catch(() => undefined).then(() => (ready.value = true)))

async function submit() {
  const value = name.value.trim()
  if (value === '' || busy.value) return
  if (props.mode === 'rename' && value === (props.initial ?? '').trim()) return emit('close')
  busy.value = true
  taken.value = false
  try {
    const api = sidebarApi(props.slug)
    const { data } = props.mode === 'rename' && props.folderId ? await api.renameFolder(props.folderId, value) : await api.createFolder(value)
    emit('saved', { id: data.id ?? props.folderId ?? '', name: data.name ?? value })
  } catch (error) {
    if (error instanceof HttpError && error.status === 422 && JSON.stringify(error.body?.errors ?? {}).includes('folder_name_taken')) taken.value = true
    else toast({ variant: 'error', title: t('toast.saveFailed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <VtModal :open="ready" :title="mode === 'create' ? t('folders.new') : t('folders.rename')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <form class="fd" data-testid="folder-dialog" @submit.prevent="submit">
      <VtField :label="t('folders.name')" :hint="t('folders.helper')" :error="taken ? t('folders.nameTaken') : undefined" required>
        <VtInput v-model="name" icon="folder" :maxlength="FOLDER_NAME_MAX" autofocus data-testid="folder-name" @update:model-value="taken = false" />
      </VtField>
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
      <VtButton :loading="busy" :disabled="name.trim() === ''" data-testid="folder-save" @click="submit">{{ mode === 'create' ? t('folders.create') : t('folders.save') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.fd {
  display: grid;
  gap: var(--vt-space-3);
}
</style>
