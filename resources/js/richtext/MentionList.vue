<script setup lang="ts">
import { ref, watch } from 'vue'
import { VtAvatar } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/** The @ list (Figma 114:4199): people of the workspace, keyboard first. */
export interface MentionCandidate {
  id: string
  label: string
}
const props = defineProps<{ items: MentionCandidate[]; command: (item: MentionCandidate) => void }>()
const { t } = useI18n()
const active = ref(0)
watch(() => props.items, () => (active.value = 0))

function onKeyDown(event: KeyboardEvent): boolean {
  // ⌘/Ctrl+Enter is "send", never "pick".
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
  <div class="mentions" role="listbox" :aria-label="t('collab.mention.label')">
    <p class="mentions__head">{{ t('collab.mention.people') }}</p>
    <p v-if="items.length === 0" class="mentions__empty">{{ t('collab.mention.none') }}</p>
    <button
      v-for="(item, i) in items"
      :key="item.id"
      type="button"
      role="option"
      class="mentions__item"
      :aria-selected="i === active"
      @mousedown.prevent="command(item)"
      @mouseenter="active = i"
    >
      <VtAvatar :name="item.label" size="xs" alt="" />{{ item.label }}
    </button>
  </div>
</template>

<style scoped>
.mentions {
  display: grid;
  min-width: calc(var(--vt-space-14) * 4);
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  box-shadow: var(--vt-elevation-popover);
}
.mentions__head,
.mentions__empty {
  margin: 0;
  padding: var(--vt-space-1) var(--vt-space-2);
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-overline-size);
  text-transform: uppercase;
}
.mentions__empty {
  text-transform: none;
}
.mentions__item {
  all: unset;
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
  padding: var(--vt-space-1) var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  cursor: pointer;
}
.mentions__item[aria-selected='true'] {
  background: var(--vt-surface-hover);
}
</style>
