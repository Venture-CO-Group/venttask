<script setup lang="ts">
import { VtSkeleton } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/** M5.5 (Figma 121:10592): while a list loads, its shape — not a word — shows; a screen reader hears "Loading". */
withDefaults(defineProps<{ rows?: number }>(), { rows: 6 })
const { t } = useI18n()
</script>

<template>
  <div class="sk" role="status" :aria-label="t('project.loading')">
    <div v-for="i in rows" :key="i" class="sk__row">
      <VtSkeleton shape="circle" width="var(--vt-space-4)" height="var(--vt-space-4)" />
      <VtSkeleton shape="text" :width="`${55 + ((i * 17) % 35)}%`" />
      <VtSkeleton shape="text" width="calc(var(--vt-space-14) * 1.2)" />
    </div>
  </div>
</template>

<style scoped>
.sk {
  display: grid;
  gap: var(--vt-space-1);
  padding: var(--vt-space-2) 0;
}
.sk__row {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-bottom: 1px solid var(--vt-border-subtle);
}
</style>
