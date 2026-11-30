<script setup lang="ts">
import { computed } from 'vue'
import { VtSelect } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { SidebarProject } from '@/shell'

/** M6.3 N8, N9: the workspace-level Workload / Dashboard narrowed to one project (or all of them). */
const props = defineProps<{ projects: SidebarProject[]; modelValue: string | null }>()
const emit = defineEmits<{ 'update:modelValue': [value: string | null] }>()
const { t } = useI18n()
const options = computed(() => [{ value: '', label: t('workload.allProjects') }, ...props.projects.map((p) => ({ value: p.id, label: p.name }))])
</script>

<template>
  <label class="pf">
    <span class="pf__label">{{ t('workload.projectFilter') }}</span>
    <VtSelect :model-value="modelValue ?? ''" :options="options" size="sm" data-testid="project-filter" @update:model-value="(v) => emit('update:modelValue', String(v) || null)" />
  </label>
</template>

<style scoped>
.pf {
  display: inline-flex;
  gap: var(--vt-space-2);
  align-items: center;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
