<script setup lang="ts">
import { defineAsyncComponent, onMounted, ref } from 'vue'
import { VtButton, VtCheckbox, VtChip, VtIcon, VtModal, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { templatesApi } from '@/templates/api'

const TimeExportDialog = defineAsyncComponent(() => import('@/time/TimeExportDialog.vue'))

/**
 * M6.10 extra 4 — "Export…" (Figma 156:26226, dev note 3 of 156:26360; dev note 2 of 155:26242):
 * Format CSV / JSON / Printable (PDF — the browser prints the page or saves it as PDF); Completed
 * tasks, Subtasks as rows, Comments. A small project downloads at once (an attachment); a large one
 * is prepared in the background and arrives in the Inbox with a 24 h link. The time entries' CSV is
 * one more link here.
 */
const props = defineProps<{ slug: string; project: { id: string; name: string }; today: string; workspaceAdmin: boolean }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const ready = ref(false)
onMounted(() => Promise.all([loadNamespace('projectops'), loadNamespace('timetrack')]).catch(() => undefined).then(() => (ready.value = true)))

type Format = 'csv' | 'json' | 'print'
const format = ref<Format>('csv')
const options = ref({ completed: true, subtasks: true, comments: false })
const busy = ref(false)
const timeOpen = ref(false)
const link = ref<HTMLAnchorElement>()
const href = ref('')

async function submit() {
  if (busy.value) return
  const q = { ...options.value }
  if (format.value === 'print') {
    window.open(`/w/${props.slug}/p/${props.project.id}/print?completed=${q.completed ? 1 : 0}&subtasks=${q.subtasks ? 1 : 0}&comments=${q.comments ? 1 : 0}`, '_blank', 'noopener')
    emit('close')
    return
  }
  busy.value = true
  const fmt = format.value
  try {
    const { data } = await templatesApi(props.slug).exportProject(props.project.id, { format: fmt, ...q })
    if (data.mode === 'direct') {
      href.value = templatesApi(props.slug).exportUrl(props.project.id, { format: fmt, ...q })
      await Promise.resolve()
      link.value?.setAttribute('href', href.value)
      link.value?.click()
    } else {
      toast({ variant: 'info', title: t('projectops.export.queued') })
    }
    emit('close')
  } catch {
    toast({ variant: 'error', title: t('projectops.export.failed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <VtModal v-if="ready && !timeOpen" :open="true" :title="t('projectops.export.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <form class="ep" data-testid="export-project" @submit.prevent="submit">
      <div class="ep__group" role="group" :aria-label="t('projectops.export.format')">
        <span class="ep__label">{{ t('projectops.export.format') }}</span>
        <div class="ep__chips">
          <VtChip v-for="f in (['csv', 'json', 'print'] as const)" :key="f" :selected="format === f" :data-testid="`export-format-${f}`" @update:selected="(on: boolean) => on && (format = f)">{{ t(`projectops.export.${f}`) }}</VtChip>
        </div>
      </div>
      <div class="ep__options">
        <VtCheckbox v-model="options.completed" data-testid="export-completed">{{ t('projectops.export.completed') }}</VtCheckbox>
        <VtCheckbox v-model="options.subtasks" data-testid="export-subtasks">{{ t('projectops.export.subtasks') }}</VtCheckbox>
        <VtCheckbox v-model="options.comments" data-testid="export-comments">{{ t('projectops.export.comments') }}</VtCheckbox>
      </div>
      <p class="ep__note">{{ t('projectops.export.note') }}</p>
      <button type="button" class="ep__time" data-testid="export-time" @click="timeOpen = true"><VtIcon name="timer" :size="14" />{{ t('projectops.export.time') }}</button>
      <a ref="link" class="ep__hidden" download tabindex="-1" aria-hidden="true" />
      <button type="submit" hidden />
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
      <VtButton icon="download" :loading="busy" data-testid="export-submit" @click="submit">{{ t('projectops.export.submit') }}</VtButton>
    </template>
  </VtModal>
  <TimeExportDialog v-if="timeOpen" :open="timeOpen" :slug="slug" :project-id="project.id" :workspace-admin="workspaceAdmin" :today="today" initial-scope="project" @close="emit('close')" />
</template>

<style scoped>
.ep {
  display: grid;
  gap: var(--vt-space-4);
}
.ep__group {
  display: grid;
  gap: var(--vt-space-2);
}
.ep__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ep__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.ep__options {
  display: grid;
  gap: var(--vt-space-3);
}
.ep__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ep__time {
  all: unset;
  display: inline-flex;
  align-items: center;
  justify-self: start;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-6);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.ep__time:hover {
  color: var(--vt-text-primary);
}
.ep__time:focus-visible {
  border-radius: var(--vt-radius-sm);
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.ep__hidden {
  display: none;
}
</style>
