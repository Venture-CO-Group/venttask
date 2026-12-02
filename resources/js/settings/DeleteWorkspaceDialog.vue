<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { VtButton, VtField, VtInput, VtModal, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { deletionApi, nameMatches } from './deletion'
import type { WorkspaceItem } from '@/shell'

/**
 * M6.12 — "Delete workspace…" (rule 4: one of the four confirmation dialogs). Says plainly what
 * happens and asks for the workspace's name; the button stays off until it matches. Not optimistic:
 * on success the owner lands on Deleted workspaces, on failure the dialog stays with an error toast.
 */
const props = defineProps<{ open: boolean; workspace: WorkspaceItem; days: number }>()
const emit = defineEmits<{ 'update:open': [value: boolean] }>()
const { t } = useI18n()
const { toast } = useToast()

const typed = ref('')
const busy = ref(false)
const mismatch = ref(false)
const ready = computed(() => nameMatches(typed.value, props.workspace.name))
watch(() => props.open, (open) => {
  if (open) {
    typed.value = ''
    mismatch.value = false
  }
})

async function submit() {
  if (!ready.value || busy.value) return
  busy.value = true
  try {
    const { data } = await deletionApi.remove(props.workspace.slug, typed.value)
    toast({ variant: 'success', title: t('workspaceGeneral.dialog.done', { name: props.workspace.name, days: props.days }) })
    router.visit(data.redirect)
  } catch (error) {
    busy.value = false
    if (error instanceof HttpError && error.code === 'workspace_name_mismatch') mismatch.value = true
    toast({ variant: 'error', title: t('workspaceGeneral.dialog.failed') })
  }
}
</script>

<template>
  <VtModal :open="open" :title="t('workspaceGeneral.dialog.title', { name: workspace.name })" :close-label="t('shell.dismiss')" @update:open="(v) => !busy && emit('update:open', v)">
    <form class="dwd" data-testid="delete-workspace-dialog" @submit.prevent="submit">
      <ul class="dwd__facts">
        <li>{{ t('workspaceGeneral.dialog.access') }}</li>
        <li>{{ t('workspaceGeneral.dialog.window', { days }) }}</li>
        <li class="dwd__erase">{{ t('workspaceGeneral.dialog.erase', { days }) }}</li>
      </ul>
      <VtField :label="t('workspaceGeneral.dialog.confirm', { name: workspace.name })" :error="mismatch ? t('workspaceGeneral.dialog.mismatch') : undefined">
        <VtInput v-model="typed" :aria-label="t('workspaceGeneral.dialog.input')" autocomplete="off" spellcheck="false" data-testid="delete-workspace-name" />
      </VtField>
      <div class="dwd__actions">
        <VtButton variant="ghost" :disabled="busy" @click="emit('update:open', false)">{{ t('actions.cancel') }}</VtButton>
        <VtButton type="submit" variant="danger" :disabled="!ready || busy" data-testid="delete-workspace-submit">{{ t('workspaceGeneral.dialog.submit') }}</VtButton>
      </div>
    </form>
  </VtModal>
</template>

<style scoped>
.dwd {
  display: grid;
  gap: var(--vt-space-4);
}
.dwd__facts {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding-left: var(--vt-space-5);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.dwd__erase {
  color: var(--vt-status-danger);
}
.dwd__actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--vt-space-2);
}
</style>
