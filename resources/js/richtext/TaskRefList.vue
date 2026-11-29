<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { useI18n } from '@/i18n'
import type { TaskRefCard } from './taskRefs'

/**
 * "Link a task" (M6.2 T9, Figma 139:21107): after # or [[ — tasks of this workspace that match,
 * from the search index, on the shared menu surface. ↑ ↓ move, Enter / Tab insert, Esc closes.
 * Each row: the status mark by type, the title, then "Project · Section".
 */
const props = defineProps<{ items: TaskRefCard[]; query: string; loading?: boolean; command: (item: TaskRefCard) => void }>()
const { t } = useI18n()
const active = ref(0)
const root = ref<HTMLElement>()
watch(() => props.items, () => (active.value = 0))
watch(active, async (i) => {
  await nextTick()
  root.value?.querySelectorAll<HTMLElement>('[role="option"]')[i]?.scrollIntoView?.({ block: 'nearest' })
})

const where = (item: TaskRefCard) => [item.project_name, item.completed ? t('richtext.taskRef.done') : item.section_name].filter(Boolean).join(' · ')

function onKeyDown(event: KeyboardEvent): boolean {
  if (props.items.length === 0 || event.metaKey || event.ctrlKey) return false
  if (event.key === 'ArrowDown') active.value = (active.value + 1) % props.items.length
  else if (event.key === 'ArrowUp') active.value = (active.value - 1 + props.items.length) % props.items.length
  else if (event.key === 'Enter' || event.key === 'Tab') props.command(props.items[active.value]!)
  else return false
  return true
}
defineExpose({ onKeyDown })
</script>

<template>
  <div ref="root" class="trefs menu-surface" role="listbox" :aria-label="t('richtext.taskRef.listLabel')" data-testid="task-ref-list">
    <p class="menu-surface__heading">{{ query ? t('richtext.taskRef.heading', { query }) : t('richtext.taskRef.headingEmpty') }}</p>
    <p v-if="items.length === 0" class="trefs__empty">{{ loading ? t('richtext.taskRef.searching') : t('richtext.taskRef.none') }}</p>
    <div class="trefs__rows">
      <button
        v-for="(item, i) in items"
        :key="item.id"
        type="button"
        role="option"
        class="menu-surface__item trefs__row"
        :aria-selected="i === active"
        @mousedown.prevent="command(item)"
        @mouseenter="active = i"
      >
        <span class="trefs__mark" :class="[`trefs__mark--${item.type ?? 'task'}`, { 'is-done': item.completed }]" aria-hidden="true" />
        <span class="trefs__text">
          <span class="trefs__title">{{ item.title }}</span>
          <span v-if="where(item)" class="trefs__where">{{ where(item) }}</span>
        </span>
      </button>
    </div>
  </div>
</template>

<style scoped>
.trefs {
  width: calc(var(--vt-space-14) * 6);
  max-width: calc(100vw - 2 * var(--vt-space-2));
}
.trefs__rows {
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-1) / 2);
  max-height: calc((var(--vt-space-10) + var(--vt-space-1)) * 6);
  overflow-y: auto;
}
.trefs__row {
  min-height: calc(var(--vt-space-10) + var(--vt-space-1));
}
.trefs__text {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  text-align: start;
}
.trefs__title,
.trefs__where {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.trefs__title {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  font-weight: var(--vt-weight-medium);
}
.trefs__where {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.trefs__mark {
  flex: none;
  width: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1.5px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
}
.trefs__mark.is-done {
  border-color: var(--vt-status-success);
  background: var(--vt-status-success);
}
.trefs__mark--milestone {
  border-color: var(--vt-status-warning);
  border-radius: 1px;
  transform: rotate(45deg) scale(0.8);
}
.trefs__mark--approval {
  border-color: var(--vt-status-info);
  border-radius: calc(var(--vt-radius-sm) / 2);
}
.trefs__empty {
  margin: 0;
  padding: var(--vt-space-2) var(--vt-space-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
</style>
