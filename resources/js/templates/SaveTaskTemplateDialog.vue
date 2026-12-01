<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { VtButton, VtCheckbox, VtChip, VtInput, VtModal, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import type { WorkspaceItem } from '@/shell'
import { templatesApi, type TaskIncludeKey } from './api'
import { openTemplateManager, saveTemplateDialog, templatesChanged } from './dialogs'

/**
 * M6.10 — "Save as template" for a task (Figma 156:26272, 156:26299, 156:26355; dev note 4 of
 * 156:26360): Template name; Available in — this project (whoever may make tasks there) or the whole
 * workspace (owners and admins); what goes in — description & checklist, subtasks, custom field
 * values, the assignee, the due date as "+N days" from today. Saved: "Template saved · in New task ▾"
 * with Open (the template manager, on it). Opened from a task's ··· menu or its right-click menu.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const { toast } = useToast()
const api = computed(() => templatesApi(props.workspace.slug))
const ready = ref(false)
onMounted(() => void loadNamespace('projectops').catch(() => undefined).then(() => (ready.value = true)))

const isAdmin = computed(() => props.workspace.role === 'owner' || props.workspace.role === 'admin')
const projectId = saveTemplateDialog.projectId
const name = ref(saveTemplateDialog.name)
const scope = ref<'project' | 'workspace' | 'personal'>(projectId ? 'project' : 'personal')
const include = ref<Record<TaskIncludeKey, boolean>>({ description: true, subtasks: true, values: true, assignee: false, due: true })
const page = usePage()
const today = new Intl.DateTimeFormat('en-CA', { timeZone: (page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone }).format(new Date())
const days = computed(() => {
  const due = saveTemplateDialog.due
  if (!due) return null
  return Math.round((Date.parse(`${due.slice(0, 10)}T00:00:00Z`) - Date.parse(`${today}T00:00:00Z`)) / 86_400_000)
})
const rows = computed<{ key: TaskIncludeKey; label: string }[]>(() => [
  { key: 'description', label: t('projectops.save.description') },
  { key: 'subtasks', label: t('projectops.save.subtasks') },
  { key: 'values', label: t('projectops.save.values') },
  { key: 'assignee', label: t('projectops.save.assignee') },
  { key: 'due', label: days.value === null ? t('projectops.save.due') : t('projectops.save.dueDays', { days: days.value }) },
])

const busy = ref(false)
function close() {
  saveTemplateDialog.open = false
}
async function submit() {
  const value = name.value.trim()
  if (value === '' || busy.value) return
  busy.value = true
  try {
    const { data } = await api.value.saveTask(saveTemplateDialog.id, { name: value, scope: scope.value, ...(scope.value === 'project' && projectId ? { project_id: projectId } : {}), include: { ...include.value } })
    const project = { id: saveTemplateDialog.projectId, name: saveTemplateDialog.projectName ?? '' }
    close()
    templatesChanged()
    toast({ variant: 'success', title: t('projectops.save.saved'), action: { label: t('projectops.save.open'), onAction: () => openTemplateManager(project.id, project.name, 'task', data.id) } })
  } catch (error) {
    const code = error instanceof HttpError ? error.code : null
    toast({ variant: 'error', title: code === 'template_too_large' ? t('templates.save.tooLarge') : code === 'template_private_source' ? t('templates.save.privateNote') : t('templates.save.failed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <VtModal v-if="ready" :open="saveTemplateDialog.open" :title="t('projectops.save.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && close()">
    <form class="stt" data-testid="save-task-template" @submit.prevent="submit">
      <label class="stt__field">
        <span class="stt__label">{{ t('projectops.save.name') }}</span>
        <VtInput v-model="name" maxlength="120" autofocus data-testid="save-template-name" />
      </label>
      <div class="stt__scope" role="group" :aria-label="t('projectops.save.availableIn')">
        <span class="stt__label">{{ t('projectops.save.availableIn') }}</span>
        <div class="stt__chips">
          <VtChip v-if="projectId" :selected="scope === 'project'" data-testid="save-template-project" @update:selected="(on: boolean) => on && (scope = 'project')">{{ t('projectops.save.thisProject') }}</VtChip>
          <VtChip v-else :selected="scope === 'personal'" data-testid="save-template-personal" @update:selected="(on: boolean) => on && (scope = 'personal')">{{ t('projectops.save.onlyMe') }}</VtChip>
          <VtChip :selected="scope === 'workspace'" :disabled="!isAdmin" data-testid="save-template-workspace" @update:selected="(on: boolean) => on && (scope = 'workspace')">{{ t('projectops.save.workspace') }}</VtChip>
        </div>
      </div>
      <div class="stt__options">
        <VtCheckbox v-for="row in rows" :key="row.key" v-model="include[row.key]" :data-testid="`save-template-${row.key}`">{{ row.label }}</VtCheckbox>
      </div>
      <button type="submit" hidden />
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="close">{{ t('actions.cancel') }}</VtButton>
      <VtButton :loading="busy" :disabled="name.trim() === ''" data-testid="save-template-submit" @click="submit">{{ t('projectops.save.submit') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.stt {
  display: grid;
  gap: var(--vt-space-4);
}
.stt__field,
.stt__scope {
  display: grid;
  gap: var(--vt-space-2);
}
.stt__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.stt__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.stt__options {
  display: grid;
  gap: var(--vt-space-3);
}
</style>
