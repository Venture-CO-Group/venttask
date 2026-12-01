<script setup lang="ts">
import { VtButton, VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * M6.10 (Figma 154:26077): a numbers view (Workload, Dashboard) that could not load. Never blocks
 * the app: the tasks are fine, only this view failed — with a Retry.
 */
defineEmits<{ retry: [] }>()
const { t } = useI18n()
</script>

<template>
  <div class="view-error" role="alert" data-testid="view-load-error">
    <VtIcon name="alert" :size="24" class="view-error__icon" />
    <p class="view-error__title">{{ t('views.loadError.title') }}</p>
    <p class="view-error__body">{{ t('views.loadError.body') }}</p>
    <VtButton variant="secondary" size="sm" icon="refresh" @click="$emit('retry')">{{ t('actions.retry') }}</VtButton>
  </div>
</template>

<style scoped>
.view-error {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--vt-space-2);
  padding: calc(var(--vt-space-4) + var(--vt-space-1));
  border-radius: var(--vt-radius-md);
  background: var(--vt-status-danger-soft);
  text-align: center;
}
.view-error__icon {
  color: var(--vt-status-danger);
}
.view-error__title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
  color: var(--vt-text-primary);
}
.view-error__body {
  margin: 0;
  font: var(--vt-type-caption);
  color: var(--vt-text-secondary);
}
</style>
