<script setup lang="ts">
import { defineAsyncComponent, onMounted, ref } from 'vue'
import { VtButton, VtIcon, VtInput, VtModal, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { RichDoc } from '@/richtext/types'
import type { WorkspaceItem } from '@/shell'
import { templatesApi, type TemplateCard } from './api'

const RichTextEditor = defineAsyncComponent(() => import('@/richtext/RichTextEditor.vue'))

/**
 * M6.10 extra 5 — "Edit content" (Figma 156:26037, dev note 1 of 156:26360): a task template opened
 * as a draft task — its title, description (the allowlisted rich text, no mentions: people are never
 * part of a template), subtasks (add, rename, remove) and the due day counted from the day it is
 * used. Nothing is created; Save writes the template (its manager may: author, project or workspace admin).
 */
const props = defineProps<{ workspace: WorkspaceItem; template: TemplateCard }>()
const emit = defineEmits<{ close: []; saved: [card: TemplateCard] }>()
const { t } = useI18n()
const { toast } = useToast()
const api = templatesApi(props.workspace.slug)

const loaded = ref(false)
const title = ref('')
const description = ref<RichDoc | null>(null)
const subtasks = ref<{ key: number; title: string }[]>([])
const due = ref<string>('')
let next = 0
onMounted(async () => {
  try {
    const { data } = await api.content(props.template.id)
    title.value = data.title
    description.value = (data.description as RichDoc | null) ?? null
    subtasks.value = data.subtasks.map((s) => ({ key: next++, title: s.title }))
    due.value = data.due === null ? '' : String(data.due)
    loaded.value = true
  } catch {
    toast({ variant: 'error', title: t('projectops.manager.loadFailed') })
    emit('close')
  }
})
function addSubtask() {
  subtasks.value.push({ key: next++, title: '' })
}
function removeSubtask(key: number) {
  subtasks.value = subtasks.value.filter((s) => s.key !== key)
}
const busy = ref(false)
async function save() {
  if (title.value.trim() === '' || busy.value) return
  busy.value = true
  const days = due.value.trim() === '' ? null : Math.round(Number(due.value))
  try {
    const { data } = await api.saveContent(props.template.id, {
      title: title.value.trim(),
      description: (description.value as Record<string, unknown> | null) ?? null,
      subtasks: subtasks.value.map((s) => ({ title: s.title.trim() })).filter((s) => s.title !== ''),
      due: Number.isFinite(days) ? days : null,
    })
    toast({ variant: 'success', title: t('projectops.content.saved') })
    emit('saved', data)
  } catch {
    toast({ variant: 'error', title: t('projectops.manager.failed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <VtModal :open="loaded" :title="t('projectops.content.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <form class="tc" data-testid="template-content" @submit.prevent="save">
      <p class="tc__draft"><VtIcon name="clipboard" :size="14" />{{ t('projectops.content.draft') }}</p>
      <label class="tc__field">
        <span class="tc__label">{{ t('projectops.content.taskTitle') }}</span>
        <VtInput v-model="title" maxlength="500" data-testid="template-content-title" />
      </label>
      <div class="tc__field">
        <span class="tc__label">{{ t('projectops.content.description') }}</span>
        <RichTextEditor v-model="description" :people="[]" :placeholder="t('projectops.content.description')" :label="t('projectops.content.description')" compact />
      </div>
      <fieldset class="tc__subs">
        <legend class="tc__label">{{ t('projectops.content.subtasks') }}</legend>
        <div v-for="(sub, i) in subtasks" :key="sub.key" class="tc__sub">
          <VtInput v-model="sub.title" maxlength="500" :aria-label="t('projectops.content.subtaskLabel', { number: i + 1 })" data-testid="template-content-subtask" />
          <button type="button" class="tc__remove" :aria-label="t('projectops.content.removeSubtask', { title: sub.title })" @click="removeSubtask(sub.key)"><VtIcon name="x" :size="14" /></button>
        </div>
        <VtButton variant="ghost" size="sm" icon="plus" data-testid="template-content-add" @click="addSubtask">{{ t('projectops.content.addSubtask') }}</VtButton>
      </fieldset>
      <label class="tc__field tc__due">
        <span class="tc__label">{{ t('projectops.content.due') }}</span>
        <VtInput v-model="due" type="number" min="-3660" max="3660" :placeholder="t('projectops.content.noDue')" data-testid="template-content-due" />
      </label>
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
      <VtButton :loading="busy" :disabled="title.trim() === ''" data-testid="template-content-save" @click="save">{{ t('projectops.manager.save') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.tc {
  display: grid;
  gap: var(--vt-space-3);
}
.tc__draft {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tc__field {
  display: grid;
  gap: var(--vt-space-1);
}
.tc__label {
  padding: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tc__subs {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  border: 0;
}
.tc__sub {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.tc__remove {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.tc__remove:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.tc__remove:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.tc__due {
  max-width: calc(var(--vt-space-14) * 3);
}
</style>
