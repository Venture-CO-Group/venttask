<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtButton, VtDatePicker, VtIcon, VtPopover } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { shortDate } from '../dates'
import { rangeLabel } from '@/tasklevel/kinds'
import { dueDate, dueState } from '../view'
import type { BoardTask } from '../types'

/** Due date: "Today" / "Nov 28"; overdue in red, today in amber (Figma 113:1488); picker on click. */
const props = defineProps<{ task: BoardTask; today: string; locale: string; disabled?: boolean; weekStart: number; timeZone?: string; compact?: boolean }>()
const emit = defineEmits<{ change: [dueOn: string | null] }>()
const { t } = useI18n()
const open = ref(false)

const due = computed(() => dueDate(props.task, props.timeZone))
const state = computed(() => dueState(props.task, props.today, props.timeZone))
// M6.2 T4 (Figma 138:18615): a range reads "Dec 1 → Dec 5" (a card: "Dec 1 → 5"); the colour follows the due date.
const label = computed(() => {
  if (due.value === null) return ''
  if (props.task.start_on && props.task.start_on < due.value) return rangeLabel(props.task.start_on, due.value, props.locale, props.compact)
  return state.value === 'today' ? t('project.due.today') : shortDate(due.value, props.locale)
})
const isRange = computed(() => !!props.task.start_on && due.value !== null && props.task.start_on < due.value)

function choose(iso: string | null) {
  open.value = false
  emit('change', iso)
}
</script>

<template>
  <span v-if="disabled" class="due" :data-state="state"><VtIcon v-if="isRange" name="calendar" :size="12" class="due__icon" />{{ label }}</span>
  <VtPopover v-else v-model:open="open" :label="t('project.due.pick', { title: task.title })" placement="bottom-end">
    <template #trigger>
      <span class="due" :data-state="state">
        <VtIcon v-if="isRange" name="calendar" :size="12" class="due__icon" />{{ label }}<span v-if="!label" class="sr">{{ t('project.due.none') }}</span>
      </span>
    </template>
    <VtDatePicker :model-value="due" :today="today" :locale="locale" :first-day-of-week="weekStart" @update:model-value="choose" />
    <VtButton v-if="due" variant="ghost" size="sm" @click="choose(null)">{{ t('project.due.clear') }}</VtButton>
  </VtPopover>
</template>

<style scoped>
.due {
  display: inline-block;
  min-width: var(--vt-space-10);
  white-space: nowrap;
  min-height: var(--vt-space-5);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.due__icon {
  margin-right: calc(var(--vt-space-1) * 1.5);
  vertical-align: -1px;
}
.due[data-state='today'] {
  color: var(--vt-status-warning);
}
.due[data-state='overdue'] {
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
