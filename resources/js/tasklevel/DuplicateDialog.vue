<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { VtButton, VtCheckbox, VtIcon, VtInput, VtModal, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { loadChoices, saveChoices, type DuplicateOption } from './duplicateChoices'

/**
 * Figma 139:19635 "Duplicate task": the name (default "… (copy)") and what comes along — the
 * choices are remembered for this person on the account (M6.13, H51 (2)) — every device. Attachments are not offered: the Files
 * module keeps a file on exactly one task (PHASE M6.2 deviation, H51).
 */
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ title: string; where: string | null; subtasks: number; assignee: string | null; projects: number; busy?: boolean }>()
const emit = defineEmits<{ duplicate: [title: string, include: Record<DuplicateOption, boolean>] }>()
const { t } = useI18n()
const { toast } = useToast()
// Outside an Inertia page (the panel mounted on its own, unit tests) there is no shared prop: this browser's copy.
const page = (() => {
  try {
    return usePage()
  } catch {
    return null
  }
})()
const name = ref('')
const include = ref<Record<DuplicateOption, boolean>>(loadChoices(page))
watch(open, (isOpen) => {
  if (!isOpen) return
  name.value = t('tasklevel.duplicate.copyName', { title: props.title })
  include.value = loadChoices(page)
})

const rows = computed<{ key: DuplicateOption; label: string; value?: string }[]>(() => [
  { key: 'description', label: t('tasklevel.duplicate.option.description') },
  { key: 'subtasks', label: t('tasklevel.duplicate.option.subtasks'), value: props.subtasks > 0 ? String(props.subtasks) : undefined },
  { key: 'assignee', label: t('tasklevel.duplicate.option.assignee'), value: props.assignee ?? undefined },
  { key: 'dates', label: t('tasklevel.duplicate.option.dates') },
  { key: 'labels', label: t('tasklevel.duplicate.option.labels') },
  { key: 'followers', label: t('tasklevel.duplicate.option.followers') },
  ...(props.projects > 1 ? [{ key: 'projects' as const, label: t('tasklevel.duplicate.option.projects'), value: String(props.projects) }] : []),
])

function submit() {
  const value = name.value.trim()
  if (value === '' || props.busy) return
  // The ticks are saved for the person beside the duplicate; refused — said, not silent (rule 6).
  saveChoices({ ...include.value }, page).catch(() => toast({ variant: 'error', title: t('tasklevel.duplicate.choicesFailed') }))
  emit('duplicate', value, { ...include.value })
}
</script>

<template>
  <VtModal :open="open" :title="t('tasklevel.duplicate.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (open = v)">
    <form class="dlg" data-testid="duplicate-dialog" @submit.prevent="submit">
      <p class="dlg__sub">{{ where ? t('tasklevel.duplicate.subtitleIn', { title, where }) : t('tasklevel.duplicate.subtitle', { title }) }}</p>
      <label class="dlg__field"><span>{{ t('tasklevel.duplicate.name') }}</span><VtInput v-model="name" maxlength="500" autofocus data-testid="duplicate-name" /></label>
      <fieldset class="dlg__options">
        <legend class="dlg__overline">{{ t('tasklevel.duplicate.include') }}</legend>
        <div v-for="row in rows" :key="row.key" class="dlg__option">
          <VtCheckbox v-model="include[row.key]" :data-testid="`duplicate-${row.key}`">{{ row.label }}</VtCheckbox>
          <span v-if="row.value" class="dlg__value">{{ row.value }}</span>
        </div>
      </fieldset>
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="open = false">{{ t('actions.cancel') }}</VtButton>
      <VtButton :loading="busy" :disabled="name.trim() === ''" data-testid="duplicate-submit" @click="submit"><VtIcon name="copy" :size="20" />{{ t('tasklevel.duplicate.submit') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.dlg {
  display: grid;
  gap: var(--vt-space-4);
}
.dlg__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.dlg__field {
  display: grid;
  gap: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
}
.dlg__options {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  margin: 0;
  padding: 0;
  border: 0;
}
.dlg__overline {
  margin-bottom: var(--vt-space-2);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.dlg__option {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.dlg__value {
  margin-left: auto;
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
</style>
