<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from '@/i18n'

const props = defineProps<{ done: number; total: number }>()
const { t } = useI18n()

const ratio = computed(() => (props.total > 0 ? Math.min(1, Math.max(0, props.done / props.total)) : 0))
const label = computed(() => t('myDay.momentum', { done: props.done, total: props.total }))
</script>

<template>
  <div
    class="momentum"
    role="progressbar"
    :aria-valuenow="done"
    :aria-valuemin="0"
    :aria-valuemax="total"
    :aria-label="label"
  >
    <div class="momentum__done" :style="{ transform: `scaleX(${ratio})` }" data-testid="momentum-done" />
  </div>
</template>

<style scoped>
.momentum {
  position: relative;
  height: 4px;
  border-radius: 999px;
  background: var(--vt-surface-3, rgba(255, 255, 255, 0.08));
  overflow: hidden;
}

.momentum__done {
  position: absolute;
  inset: 0;
  transform-origin: left center;
  border-radius: inherit;
  background: var(--vt-app-task, #ffe14d);
  box-shadow: 0 0 10px var(--vt-app-task, #ffe14d);
  transition: transform var(--vt-motion-slow, 320ms) cubic-bezier(0.4, 0, 0.2, 1);
}
</style>
