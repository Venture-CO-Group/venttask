<script setup lang="ts">
import { defineAsyncComponent, ref } from 'vue'
import { VtIcon, VtPopover } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import ProjectMark from './ProjectMark.vue'

/**
 * The project's mark as a button that opens the icon & colour popover (M6.10, Figma 152:25740) — in
 * New project and the project settings. Each choice is emitted at once (the host saves or keeps it).
 */
defineProps<{ icon: string | null; color: string | null }>()
const emit = defineEmits<{ 'update:icon': [icon: string | null]; 'update:color': [color: string] }>()
const { t } = useI18n()
const open = ref(false)
// The picker (its emoji set and names) loads when first opened — New project sits in every page's shell.
const IconColourPicker = defineAsyncComponent(() => import('./IconColourPicker.vue'))
</script>

<template>
  <VtPopover v-model:open="open" :label="t('projectSettings.general.icon')" placement="bottom-start">
    <template #trigger>
      <span class="icb" data-testid="icon-colour-button">
        <span class="icb__mark"><ProjectMark :icon="icon" :color="color" :size="16" /></span>
        <span class="icb__label">{{ t('projectSettings.general.icon') }}</span>
        <VtIcon name="chevron-down" :size="14" class="icb__chevron" />
      </span>
    </template>
    <IconColourPicker v-if="open" :icon="icon" :color="color" @update:icon="(v) => emit('update:icon', v)" @update:color="(v) => emit('update:color', v)" />
  </VtPopover>
</template>

<style scoped>
.icb {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  height: var(--vt-space-10);
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.icb__mark {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-5);
  height: var(--vt-space-5);
}
.icb__chevron {
  color: var(--vt-text-secondary);
}
</style>
