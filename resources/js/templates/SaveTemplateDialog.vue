<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtCheckbox, VtChip, VtIcon, VtInput, VtModal, VtTextarea, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import type { WorkspaceItem } from '@/shell'
import { templatesApi, type IncludeKey, type TemplateSummary } from './api'
import { saveTemplateDialog, templatesChanged } from './dialogs'

/**
 * M6.5 T6 — "Save as template" (Figma 143:22557 + dev notes): name, description, what goes in
 * (sections and tasks, subtasks, dates as day offsets, fields / labels / types, card appearance and
 * default view, descriptions), what never does (assignees, comments, attachments, time), and who it
 * is for — everyone in the workspace (owners and admins, and only from something everyone could see)
 * or only me. A task template is the task with its subtasks, description, fields and type.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const { toast } = useToast()
const api = computed(() => templatesApi(props.workspace.slug))

const name = ref('')
const description = ref('')
const scope = ref<'workspace' | 'personal'>('personal')
const include = ref<Record<IncludeKey, boolean>>({ tasks: true, subtasks: true, dates: true, fields: true, card: true, descriptions: true })
const summary = ref<TemplateSummary | null>(null)
const busy = ref(false)
const isAdmin = computed(() => props.workspace.role === 'owner' || props.workspace.role === 'admin')
const isProject = computed(() => saveTemplateDialog.kind === 'project')
// A private project's content is never offered to the whole workspace (rule 2; PHASE M6.5).
const canShare = computed(() => (isProject.value ? summary.value?.can_share === true : isAdmin.value))
const privateSource = computed(() => isProject.value && summary.value?.private === true)

watch(
  () => saveTemplateDialog.open,
  async (open) => {
    if (!open) return
    name.value = saveTemplateDialog.name
    description.value = ''
    include.value = { tasks: true, subtasks: true, dates: true, fields: true, card: true, descriptions: true }
    summary.value = null
    scope.value = isAdmin.value && !isProject.value ? 'workspace' : 'personal'
    if (!isProject.value) return
    try {
      summary.value = (await api.value.summary(saveTemplateDialog.id)).data
      if (summary.value.can_share) scope.value = 'workspace'
    } catch {
      toast({ variant: 'error', title: t('templates.gallery.loadFailed') })
    }
  },
  { immediate: true },
)

const rows = computed<{ key: IncludeKey; label: string; value?: string }[]>(() => [
  { key: 'tasks', label: t('templates.save.tasks'), value: summary.value ? t('templates.save.tasksCount', { sections: summary.value.sections, tasks: summary.value.tasks }) : undefined },
  { key: 'subtasks', label: t('templates.save.subtasks'), value: summary.value ? String(summary.value.subtasks) : undefined },
  { key: 'dates', label: t('templates.save.dates'), value: summary.value?.last_day != null ? t('templates.save.datesRange', { last: summary.value.last_day }) : undefined },
  { key: 'fields', label: t('templates.save.fields') },
  { key: 'card', label: t('templates.save.card') },
  { key: 'descriptions', label: t('templates.save.descriptions') },
])

function close() {
  saveTemplateDialog.open = false
}

async function submit() {
  const value = name.value.trim()
  if (value === '' || busy.value) return
  busy.value = true
  const body = { name: value, description: description.value.trim() || null, scope: scope.value }
  try {
    if (isProject.value) await api.value.saveProject(saveTemplateDialog.id, { ...body, include: { ...include.value } })
    else await api.value.saveTask(saveTemplateDialog.id, body)
    close()
    templatesChanged()
    toast({ variant: 'success', title: t('templates.save.saved', { name: value }) })
  } catch (error) {
    const code = error instanceof HttpError ? error.code : null
    toast({ variant: 'error', title: code === 'template_too_large' ? t('templates.save.tooLarge') : code === 'template_private_source' ? t('templates.save.privateNote') : t('templates.save.failed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <VtModal
    :open="saveTemplateDialog.open"
    :title="isProject ? t('templates.save.title', { name: saveTemplateDialog.name }) : t('templates.save.taskTitle', { name: saveTemplateDialog.name })"
    :close-label="t('shell.dismiss')"
    @update:open="(v: boolean) => !v && close()"
  >
    <form class="st" data-testid="save-template" @submit.prevent="submit">
      <label class="st__field"
        ><span>{{ t('templates.save.name') }}</span>
        <VtInput v-model="name" maxlength="120" autofocus data-testid="save-template-name" />
      </label>
      <label class="st__field"
        ><span>{{ t('templates.save.description') }}</span>
        <VtTextarea v-model="description" :rows="2" maxlength="500" data-testid="save-template-description" />
      </label>
      <fieldset v-if="isProject" class="st__options">
        <legend class="st__overline">{{ t('templates.save.include') }}</legend>
        <div v-for="row in rows" :key="row.key" class="st__option">
          <VtCheckbox v-model="include[row.key]" :disabled="row.key === 'subtasks' && !include.tasks" :data-testid="`save-template-${row.key}`">{{ row.label }}</VtCheckbox>
          <span v-if="row.value" class="st__value">{{ row.value }}</span>
        </div>
        <!-- Never part of a template: shown as information, not as a choice. -->
        <div class="st__option" data-testid="save-template-assignees">
          <span class="st__box" aria-hidden="true" />
          <span class="st__text">{{ t('templates.save.assignees') }}</span>
          <span class="st__value">{{ t('templates.save.assigneesNote') }}</span>
        </div>
        <div class="st__option">
          <span class="st__box" aria-hidden="true" />
          <span class="st__text">{{ t('templates.save.never') }}</span>
          <span class="st__value">{{ t('templates.save.neverNote') }}</span>
        </div>
      </fieldset>
      <p v-else class="st__note">{{ t('templates.save.taskIncludes') }}</p>
      <div class="st__scope" role="group" :aria-label="t('templates.save.availableTo')">
        <span class="st__label">{{ t('templates.save.availableTo') }}</span>
        <VtChip :selected="scope === 'workspace'" :disabled="!canShare" data-testid="save-template-workspace" @update:selected="(on: boolean) => on && (scope = 'workspace')">{{ t('templates.save.everyone', { workspace: workspace.name }) }}</VtChip>
        <VtChip :selected="scope === 'personal'" data-testid="save-template-personal" @update:selected="(on: boolean) => on && (scope = 'personal')">{{ t('templates.save.onlyMe') }}</VtChip>
      </div>
      <p v-if="privateSource" class="st__note" data-testid="save-template-private">{{ t('templates.save.privateNote') }}</p>
      <p v-else-if="!isAdmin" class="st__note">{{ t('templates.save.adminNote') }}</p>
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="close">{{ t('actions.cancel') }}</VtButton>
      <VtButton :loading="busy" :disabled="name.trim() === ''" data-testid="save-template-submit" @click="submit"><VtIcon name="layers" :size="20" />{{ t('templates.save.submit') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.st {
  display: grid;
  gap: var(--vt-space-4);
}
.st__field {
  display: grid;
  gap: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
}
.st__options {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  margin: 0;
  padding: 0;
  border: 0;
}
.st__overline {
  margin-bottom: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.st__option {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.st__box {
  flex: none;
  box-sizing: border-box;
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-sm);
}
.st__value {
  margin-left: auto;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.st__scope {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.st__label {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.st__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
</style>
