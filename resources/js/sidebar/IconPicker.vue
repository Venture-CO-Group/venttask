<script setup lang="ts">
import { useI18n } from '@/i18n'
import { PROJECT_ICONS } from './api'

/**
 * A project's icon (M6.1 U6): one emoji from the offered set, or none (the colour dot then). Used in
 * the new-project dialog and the project settings; the sidebar menu offers the same set. A radio group:
 * ← → move, the choice follows focus.
 */
const model = defineModel<string | null>({ default: null })
const props = defineProps<{ label: string }>()
const { t } = useI18n()
const choices: (string | null)[] = [null, ...PROJECT_ICONS]

function onKey(event: KeyboardEvent, index: number) {
  const step = event.key === 'ArrowRight' || event.key === 'ArrowDown' ? 1 : event.key === 'ArrowLeft' || event.key === 'ArrowUp' ? -1 : 0
  if (step === 0) return
  event.preventDefault()
  const next = (index + step + choices.length) % choices.length
  model.value = choices[next]
  const group = (event.currentTarget as HTMLElement).parentElement
  ;(group?.children[next] as HTMLElement | undefined)?.focus()
}
</script>

<template>
  <div class="ip" role="radiogroup" :aria-label="props.label" data-testid="icon-picker">
    <button
      v-for="(icon, i) in choices"
      :key="icon ?? 'none'"
      type="button"
      role="radio"
      class="ip__choice"
      :aria-checked="model === icon"
      :tabindex="model === icon || (model === null && i === 0) ? 0 : -1"
      :aria-label="icon ?? t('sidebar.menu.noIcon')"
      :title="icon ?? t('sidebar.menu.noIcon')"
      :data-icon="icon ?? ''"
      @click="model = icon"
      @keydown="onKey($event, i)"
    >
      <span v-if="icon" aria-hidden="true">{{ icon }}</span>
      <span v-else class="ip__none" aria-hidden="true" />
    </button>
  </div>
</template>

<style scoped>
.ip {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
}
.ip__choice {
  all: unset;
  box-sizing: border-box;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  font: var(--vt-type-body-m);
  cursor: pointer;
}
.ip__choice:hover {
  background: var(--vt-surface-hover);
}
.ip__choice[aria-checked='true'] {
  border-color: var(--vt-accent);
  background: var(--vt-accent-soft);
}
.ip__choice:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.ip__none {
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-app-task);
}
</style>
