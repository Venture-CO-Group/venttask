<script setup lang="ts">
import { computed } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { typeOf, type Typed } from './kinds'

/**
 * The leading control of a task row / card (Figma 138:18615 dev note 1): a circle for a task, an
 * 18 px diamond for a milestone (filled when done), a rounded square with a user-check for an
 * approval — clicking an approval opens its decision (the panel), it never completes it.
 */
const props = defineProps<{ task: Typed & { title: string; completed: boolean }; disabled?: boolean; size?: 'md' | 'lg' }>()
const emit = defineEmits<{ toggle: []; decide: [] }>()
const { t } = useI18n()
const kind = computed(() => typeOf(props.task))
</script>

<template>
  <button
    v-if="kind === 'approval'"
    type="button"
    class="lead lead--approval"
    :class="[`is-${size ?? 'md'}`, { 'is-done': task.completed }]"
    :aria-label="t('tasklevel.approval.open', { title: task.title })"
    @click="emit('decide')"
  >
    <VtIcon :name="task.completed ? 'check' : 'user-check'" :size="12" />
  </button>
  <button
    v-else
    type="button"
    class="lead"
    :class="[`lead--${kind}`, `is-${size ?? 'md'}`, { 'is-done': task.completed }]"
    role="checkbox"
    :aria-checked="task.completed"
    :aria-label="t(kind === 'milestone' ? 'tasklevel.milestone.complete' : 'project.complete', { title: task.title })"
    :disabled="disabled"
    @click="emit('toggle')"
  >
    <span v-if="kind === 'milestone'" class="lead__diamond" aria-hidden="true" />
    <VtIcon v-else-if="task.completed" name="check" :size="12" />
  </button>
</template>

<style scoped>
.lead {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1.5px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-on-accent);
  cursor: pointer;
}
.lead.is-lg {
  width: calc(var(--vt-space-5) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-5) + var(--vt-space-1) / 2);
}
.lead--task.is-done {
  border-color: var(--vt-status-success);
  background: var(--vt-status-success);
}
.lead--milestone {
  border: 0;
  border-radius: 0;
}
/* A 13 px square turned 45°: the 18 px diamond of Figma 138:18615. */
.lead__diamond {
  width: 72%;
  height: 72%;
  box-sizing: border-box;
  border: 1.5px solid var(--vt-status-warning);
  border-radius: calc(var(--vt-radius-sm) / 4);
  transform: rotate(45deg);
}
.lead--milestone.is-done .lead__diamond {
  background: var(--vt-status-warning);
}
.lead--approval {
  border-color: var(--vt-status-info);
  border-radius: calc(var(--vt-radius-sm) - var(--vt-space-1) * 0.75);
  color: var(--vt-status-info);
}
.lead--approval.is-done {
  border-color: var(--vt-status-success);
  background: var(--vt-status-success);
  color: var(--vt-text-on-accent);
}
.lead:disabled {
  cursor: default;
}
.lead:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
</style>
