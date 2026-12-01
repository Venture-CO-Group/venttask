<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtChip, VtIcon, VtInput, VtModal } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { timeApi, type ExportScope } from './api'

/**
 * M6.10 — "Export time as CSV" (Figma 155:26037, dev note 2 of 155:26242): Scope chips — this task,
 * this project, the workspace (owners and admins only) — and From / To. The columns are fixed on the
 * server; UTF-8 with a BOM, ";" between cells in Hungarian. The download is a plain link: the
 * server answers with Content-Disposition: attachment (rule 9). Also opened from the project
 * header's Export… dialog (scope: this project).
 */
const props = defineProps<{ open: boolean; slug: string; taskId?: string | null; projectId?: string | null; workspaceAdmin: boolean; today: string; initialScope?: ExportScope }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()

const scope = ref<ExportScope>('project')
const from = ref('')
const to = ref('')
watch(
  () => props.open,
  (open) => {
    if (!open) return
    scope.value = props.initialScope ?? (props.projectId ? 'project' : props.taskId ? 'task' : 'workspace')
    from.value = `${props.today.slice(0, 8)}01`
    to.value = props.today
  },
  { immediate: true },
)
const scopes = computed(() =>
  [
    { key: 'task' as const, label: t('timetrack.export.task'), on: !!props.taskId },
    { key: 'project' as const, label: t('timetrack.export.project'), on: !!props.projectId },
    { key: 'workspace' as const, label: t('timetrack.export.workspace'), on: props.workspaceAdmin },
  ].filter((s) => s.on),
)
const badRange = computed(() => !!from.value && !!to.value && to.value < from.value)
const href = computed(() => timeApi.exportUrl(props.slug, { scope: scope.value, task: props.taskId, project: props.projectId, from: from.value || null, to: to.value || null }))
const download = ref<HTMLAnchorElement>()
function submit() {
  if (badRange.value) return
  download.value?.click()
  emit('close')
}
</script>

<template>
  <VtModal :open="open" :title="t('timetrack.export.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <form class="tx" data-testid="time-export-dialog" @submit.prevent="submit">
      <fieldset class="tx__scope">
        <legend class="tx__label">{{ t('timetrack.export.scope') }}</legend>
        <div class="tx__chips">
          <VtChip v-for="s in scopes" :key="s.key" :selected="scope === s.key" :data-testid="`time-export-${s.key}`" @update:selected="(on: boolean) => on && (scope = s.key)">{{ s.label }}</VtChip>
        </div>
      </fieldset>
      <div class="tx__pair">
        <label class="tx__field">
          <span class="tx__label">{{ t('timetrack.export.from') }}</span>
          <VtInput v-model="from" type="date" icon="calendar" data-testid="time-export-from" />
        </label>
        <label class="tx__field">
          <span class="tx__label">{{ t('timetrack.export.to') }}</span>
          <VtInput v-model="to" type="date" icon="calendar" :invalid="badRange" data-testid="time-export-to" />
        </label>
      </div>
      <p v-if="badRange" class="tx__error" role="alert"><VtIcon name="alert" :size="14" />{{ t('timetrack.export.badRange') }}</p>
      <p class="tx__hint">{{ t('timetrack.export.columns') }}</p>
      <a ref="download" class="tx__link" :href="href" download tabindex="-1" aria-hidden="true" />
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('timetrack.form.cancel') }}</VtButton>
      <VtButton icon="download" :disabled="badRange" data-testid="time-export-download" @click="submit">{{ t('timetrack.export.download') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.tx {
  display: grid;
  gap: var(--vt-space-3);
}
.tx__scope {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  border: 0;
}
.tx__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.tx__pair {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--vt-space-3);
}
.tx__field {
  display: grid;
  gap: var(--vt-space-1);
  min-width: 0;
}
.tx__label {
  padding: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tx__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tx__error {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.tx__link {
  display: none;
}
</style>
