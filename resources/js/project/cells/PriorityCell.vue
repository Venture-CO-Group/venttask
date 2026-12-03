<script setup lang="ts">
import { computed } from 'vue'
import { VtIcon, VtMenu, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { Priority } from '../types'

/** Priority: a flag and its name (colour is never the only signal — UI/UX 9). */
const props = defineProps<{ priority: Priority; disabled?: boolean; taskTitle: string }>()
const emit = defineEmits<{ change: [priority: Priority] }>()
const { t } = useI18n()

const levels: Priority[] = ['urgent', 'high', 'medium', 'low', 'none']
const items = computed<VtMenuItem[]>(() => levels.map((p) => ({ key: p, label: t(`project.priority.${p}`) })))
</script>

<template>
  <span v-if="disabled" class="prio" :data-priority="priority" :title="t(`project.priority.${priority}`)">
    <VtIcon v-if="priority !== 'none'" name="flag" :size="14" />
    <span class="sr">{{ t(`project.priority.${priority}`) }}</span>
  </span>
  <VtMenu v-else :items="items" :label="t('project.priority.pick', { title: taskTitle })" align="end" @select="(item) => emit('change', item.key as Priority)">
    <template #trigger="slot">
      <button type="button" class="prio" :data-priority="priority" v-bind="slot" :title="t(`project.priority.${priority}`)">
        <VtIcon v-if="priority !== 'none'" name="flag" :size="14" />
        <span class="sr">{{ t(`project.priority.${priority}`) }}</span>
      </button>
    </template>
  </VtMenu>
</template>

<style scoped>
.prio {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-5);
  height: var(--vt-space-5);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
/* Phone: a 24 px target (WCAG 2.5.8) — the wider list keeps the title right next to it. */
@media (max-width: 640px) {
  .prio {
    width: var(--vt-space-6);
    height: var(--vt-space-6);
  }
}
.prio:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.prio[data-priority='high'],
.prio[data-priority='medium'] {
  color: var(--vt-status-warning);
}
.prio[data-priority='urgent'] {
  color: var(--vt-status-danger);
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
