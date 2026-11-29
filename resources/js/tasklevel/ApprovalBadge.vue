<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from '@/i18n'
import { approvalKey, approvalTone, type Typed } from './kinds'

/** Figma 138:18615 dev note 3: Waiting for you (info) · Changes requested (warning) · Approved (success) · Rejected (danger). */
const props = defineProps<{ task: Typed; me: string }>()
const { t } = useI18n()
const key = computed(() => approvalKey(props.task, props.me))
const tone = computed(() => (props.task.approval_status ? approvalTone(props.task.approval_status) : 'info'))
</script>

<template>
  <span v-if="key" class="badge" :data-tone="tone"><span class="badge__dot" aria-hidden="true" />{{ t(key) }}</span>
</template>

<style scoped>
.badge {
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: var(--vt-space-1);
  padding: calc(var(--vt-space-1) * 0.75) var(--vt-space-2) calc(var(--vt-space-1) * 0.75) calc(var(--vt-space-2) - var(--vt-space-1) / 4);
  border-radius: var(--vt-radius-full);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.badge__dot {
  width: calc(var(--vt-space-1) * 1.5);
  height: calc(var(--vt-space-1) * 1.5);
  border-radius: var(--vt-radius-full);
  background: currentColor;
}
.badge[data-tone='info'] { background: var(--vt-status-info-soft); color: var(--vt-status-info); }
.badge[data-tone='warning'] { background: var(--vt-status-warning-soft); color: var(--vt-status-warning); }
.badge[data-tone='success'] { background: var(--vt-status-success-soft); color: var(--vt-status-success); }
.badge[data-tone='danger'] { background: var(--vt-status-danger-soft); color: var(--vt-status-danger); }
</style>
