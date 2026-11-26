<script setup lang="ts">
import { computed } from 'vue'
import { VtBanner, VtPopover } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { online, queued } from './queue'

/**
 * "You are offline" (Figma 121:9510): what is waiting on this device, and that it will go when
 * the connection is back. The list names each waiting change.
 */
const { t } = useI18n()
const count = computed(() => queued.value.length)
</script>

<template>
  <VtBanner
    v-if="!online"
    class="offline"
    tone="warning"
    role="status"
    :title="t('offline.title')"
    :description="t('offline.waiting', { count })"
  >
    <template v-if="count > 0" #action>
      <VtPopover :label="t('offline.listLabel')" placement="bottom-end">
        <template #trigger><span class="offline__count">{{ t('offline.toSync', { count }) }}</span></template>
        <ul class="offline__list">
          <li v-for="write in queued" :key="write.id">{{ t(write.label.key, write.label.params) }}</li>
        </ul>
      </VtPopover>
    </template>
  </VtBanner>
</template>

<style scoped>
.offline {
  margin-bottom: var(--vt-space-4);
}
.offline__count {
  font-weight: var(--vt-weight-medium);
  white-space: nowrap;
  cursor: pointer;
}
.offline__list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: var(--vt-space-3) var(--vt-space-4);
  list-style: none;
}
</style>
