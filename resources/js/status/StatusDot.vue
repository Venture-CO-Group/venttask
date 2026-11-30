<script setup lang="ts">
import { useI18n } from '@/i18n'
import { STATUS_TONE } from './api'
import type { ProjectStatus } from '@/project/types'

/** M6.3 N6 (dev note 1): a project's status as a dot (sidebar, projects list); its name for the screen reader. */
defineProps<{ status: ProjectStatus }>()
const { t } = useI18n()
</script>

<template>
  <span class="dot" :style="{ '--tone': STATUS_TONE[status] }" :title="t(`status.value.${status}`)" :data-status="status">
    <span class="sr">{{ t('status.dotLabel', { status: t(`status.value.${status}`) }) }}</span>
  </span>
</template>

<style scoped>
.dot {
  display: inline-block;
  flex: none;
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--tone);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
