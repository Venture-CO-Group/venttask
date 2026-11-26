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
  height: var(--vt-space-1);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  overflow: hidden;
}

/* The momentum glow is the one place a raw glow follows the GlowLine pattern (UI/UX plan §2). */
.momentum__done {
  position: absolute;
  inset: 0;
  transform-origin: left center;
  border-radius: inherit;
  background: var(--vt-app-task);
  box-shadow: 0 0 var(--vt-space-3) var(--vt-app-task);
  transition: transform var(--vt-motion-slow-duration) var(--vt-motion-slow-easing);
}
</style>
