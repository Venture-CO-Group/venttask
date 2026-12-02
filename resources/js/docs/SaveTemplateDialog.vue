<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtButton, VtIcon, VtInput, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import type { DocsApi } from './api'

/**
 * M7.2 (b), Figma 167:26654 (Save as template · dialog, permission / validation; dev note 2): the
 * page tree's ··· → "Save as template…". Name 1–60; Available in: This project (the project admin)
 * or Whole workspace (workspace owners and admins only — otherwise disabled with the lock note; never
 * from a private project). Images and attachments are not saved (the info line).
 */
const props = defineProps<{ api: DocsApi; docId: string; title: string; canProject: boolean; canWorkspace: boolean; projectPrivate: boolean }>()
const emit = defineEmits<{ saved: []; close: [] }>()
const { t } = useI18n()
const { toast } = useToast()

const NAME_MAX = 60
const name = ref(props.title.slice(0, NAME_MAX))
const scope = ref<'project' | 'workspace'>(props.canProject ? 'project' : 'workspace')
const tried = ref(false)
const saving = ref(false)
const serverError = ref<string | null>(null)
const workspaceAllowed = computed(() => props.canWorkspace && !props.projectPrivate)
const nameValid = computed(() => name.value.trim().length >= 1 && name.value.trim().length <= NAME_MAX)

async function save(): Promise<void> {
  tried.value = true
  serverError.value = null
  if (!nameValid.value || saving.value) return
  saving.value = true
  try {
    await props.api.saveTemplate(props.docId, name.value.trim(), scope.value)
    toast({ variant: 'success', title: t('msgdocs.templates.saved') })
    emit('saved')
  } catch (error) {
    if (error instanceof HttpError && error.code === 'template_private_source') serverError.value = t('msgdocs.templates.privateLocked')
    else if (error instanceof HttpError && error.status === 422) tried.value = true
    else toast({ variant: 'error', title: t('toast.saveFailed') })
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form class="st" data-testid="doc-save-template" novalidate @submit.prevent="save">
    <label class="st__label" for="doc-template-name">{{ t('msgdocs.templates.nameLabel') }}</label>
    <VtInput id="doc-template-name" v-model="name" :invalid="tried && !nameValid" maxlength="60" data-testid="doc-save-template-name" />
    <p v-if="tried && !nameValid" class="st__error" role="alert"><VtIcon name="alert" :size="12" />{{ t('msgdocs.templates.nameError') }}</p>
    <fieldset class="st__scope">
      <legend class="st__label">{{ t('msgdocs.templates.availableIn') }}</legend>
      <div class="st__chips" role="radiogroup">
        <button
          type="button"
          role="radio"
          class="st__chip"
          :aria-checked="scope === 'project'"
          :disabled="!canProject"
          data-testid="doc-save-template-project"
          @click="scope = 'project'"
        >{{ t('msgdocs.templates.scopeProject') }}</button>
        <button
          type="button"
          role="radio"
          class="st__chip"
          :aria-checked="scope === 'workspace'"
          :disabled="!workspaceAllowed"
          data-testid="doc-save-template-workspace"
          @click="scope = 'workspace'"
        >{{ t('msgdocs.templates.scopeWorkspace') }}</button>
      </div>
    </fieldset>
    <p v-if="!canWorkspace" class="st__lock" data-testid="doc-save-template-locked"><VtIcon name="lock" :size="12" />{{ t('msgdocs.templates.workspaceLocked') }}</p>
    <p v-else-if="projectPrivate" class="st__lock"><VtIcon name="lock" :size="12" />{{ t('msgdocs.templates.privateLocked') }}</p>
    <p v-if="serverError" class="st__error" role="alert"><VtIcon name="alert" :size="12" />{{ serverError }}</p>
    <p class="st__info"><VtIcon name="info" :size="12" />{{ t('msgdocs.templates.filesNote') }}</p>
    <div class="st__actions">
      <VtButton type="button" variant="ghost" size="sm" @click="emit('close')">{{ t('collab.comment.cancel') }}</VtButton>
      <VtButton type="submit" size="sm" icon="check" :disabled="saving" data-testid="doc-save-template-submit">{{ t('msgdocs.templates.saveButton') }}</VtButton>
    </div>
  </form>
</template>

<style scoped>
.st {
  display: grid;
  gap: var(--vt-space-3);
}
.st__label {
  padding: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.st__scope {
  display: grid;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  border: 0;
}
.st__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.st__chip {
  all: unset;
  box-sizing: border-box;
  min-height: var(--vt-space-8);
  padding: calc(var(--vt-space-1) * 1.5) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.st__chip[aria-checked='true'] {
  border-color: var(--vt-accent-line);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.st__chip:disabled {
  cursor: not-allowed;
  opacity: 0.4;
}
.st__chip:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.st__error,
.st__lock,
.st__info {
  display: flex;
  gap: calc(var(--vt-space-1) * 1.5);
  align-items: center;
  margin: 0;
  font: var(--vt-type-caption);
}
.st__error {
  color: var(--vt-status-danger);
}
.st__lock {
  color: var(--vt-text-secondary);
}
.st__info {
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-status-info-soft);
  color: var(--vt-status-info);
}
.st__error :deep(svg),
.st__lock :deep(svg),
.st__info :deep(svg) {
  flex: none;
}
.st__actions {
  display: flex;
  gap: var(--vt-space-2);
  justify-content: flex-end;
}
</style>
