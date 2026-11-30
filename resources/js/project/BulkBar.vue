<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtDatePicker, VtIcon, VtMenu, VtPopover, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { Member, Priority, Section } from './types'

/**
 * The bulk bar (Figma 113:2009): floats at the bottom centre while tasks are selected. Every
 * action is one request, one toast, one Undo; delete needs no confirmation (rule 4: Undo instead).
 * Labels come with M3.4.
 */
const props = defineProps<{
  count: number
  members: Member[]
  sections: Section[]
  today: string
  locale: string
  weekStart: number
  /** M6.2: the actions this place can run (My Day: no assign or move across workspaces). All when absent. */
  only?: ('assign' | 'due' | 'move' | 'priority' | 'complete' | 'delete')[]
}>()
const has = (action: 'assign' | 'due' | 'move' | 'priority' | 'complete' | 'delete') => !props.only || props.only.includes(action)
const emit = defineEmits<{ action: [action: string, value?: Record<string, unknown>]; clear: [] }>()
const { t } = useI18n()
const dueOpen = ref(false)

const assignItems = computed<VtMenuItem[]>(() => [
  { key: '', label: t('project.assignee.none') },
  ...props.members.map((m) => ({ key: m.sub, label: m.name })),
])
const moveItems = computed<VtMenuItem[]>(() => props.sections.map((s) => ({ key: s.id, label: s.name })))
const priorityItems = computed<VtMenuItem[]>(() => (['urgent', 'high', 'medium', 'low', 'none'] as Priority[]).map((p) => ({ key: p, label: t(`project.priority.${p}`) })))

function due(iso: string | null) {
  dueOpen.value = false
  emit('action', 'due', { due_on: iso })
}
</script>

<template>
  <div class="bulk" role="toolbar" :aria-label="t('project.bulk.label')">
    <span class="bulk__count">{{ t('project.bulk.selected', { count }) }}</span>
    <VtMenu v-if="has('assign')" :items="assignItems" :label="t('project.bulk.assign')" @select="(item) => emit('action', 'assign', { assignee_sub: item.key || null })">
      <template #trigger="slot"><button type="button" class="bulk__btn" v-bind="slot"><VtIcon name="user" :size="16" />{{ t('project.bulk.assign') }}</button></template>
    </VtMenu>
    <VtPopover v-if="has('due')" v-model:open="dueOpen" :label="t('project.bulk.due')" placement="top-start">
      <template #trigger><span class="bulk__btn"><VtIcon name="calendar" :size="16" />{{ t('project.bulk.due') }}</span></template>
      <VtDatePicker :model-value="null" :today="today" :locale="locale" :first-day-of-week="weekStart" @update:model-value="due" />
      <button type="button" class="bulk__btn" @click="due(null)">{{ t('project.due.clear') }}</button>
    </VtPopover>
    <VtMenu v-if="has('move')" :items="moveItems" :label="t('project.bulk.move')" @select="(item) => emit('action', 'move', { section_id: item.key })">
      <template #trigger="slot"><button type="button" class="bulk__btn" v-bind="slot"><VtIcon name="columns" :size="16" />{{ t('project.bulk.move') }}</button></template>
    </VtMenu>
    <VtMenu v-if="has('priority')" :items="priorityItems" :label="t('project.bulk.priority')" @select="(item) => emit('action', 'priority', { priority: item.key })">
      <template #trigger="slot"><button type="button" class="bulk__btn" v-bind="slot"><VtIcon name="flag" :size="16" />{{ t('project.bulk.priority') }}</button></template>
    </VtMenu>
    <button v-if="has('complete')" type="button" class="bulk__btn" @click="emit('action', 'complete', { completed: true })"><VtIcon name="check" :size="16" />{{ t('project.bulk.complete') }}</button>
    <button v-if="has('delete')" type="button" class="bulk__btn bulk__btn--danger" @click="emit('action', 'delete')"><VtIcon name="trash" :size="16" />{{ t('project.bulk.delete') }}</button>
    <button type="button" class="bulk__btn" :aria-label="t('project.bulk.clear')" @click="emit('clear')"><VtIcon name="x" :size="16" /></button>
  </div>
</template>

<style scoped>
.bulk {
  position: fixed;
  z-index: var(--vt-z-sticky);
  /* Above the phone tab bar (AppShell sets the inset; 0 elsewhere). */
  bottom: calc(var(--vt-space-6) + var(--shell-bottom-inset, 0px));
  left: 50%;
  display: flex;
  align-items: center;
  gap: var(--vt-space-1);
  max-width: calc(100vw - var(--vt-space-8));
  padding: var(--vt-space-2);
  overflow-x: auto;
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-2);
  box-shadow: var(--vt-elevation-popover);
  transform: translateX(-50%);
}
.bulk__count {
  margin-right: var(--vt-space-2);
  padding: 2px var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.bulk__btn {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  white-space: nowrap;
  cursor: pointer;
}
.bulk__btn:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.bulk__btn:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.bulk__btn--danger {
  background: var(--vt-status-danger-soft);
  color: var(--vt-status-danger);
}
</style>
