<script setup lang="ts">
import { ref, watch } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { Block } from './blocks'

/**
 * M6.10 (Figma 157:26298): the "/" menu of a doc — the same blocks as the toolbar, on the shared
 * menu surface. ↑ ↓ move, Enter / Tab pick, Esc closes (the editor).
 */
const props = defineProps<{ items: Block[]; command: (item: Block) => void }>()
const { t } = useI18n()
const active = ref(0)
watch(() => props.items, () => (active.value = 0))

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
  <div class="blocks menu-surface" role="listbox" :aria-label="t('msgdocs.blocks.label')" data-testid="doc-slash-menu">
    <p class="menu-surface__heading">{{ t('msgdocs.blocks.label') }}</p>
    <p v-if="items.length === 0" class="blocks__empty">{{ t('msgdocs.blocks.none') }}</p>
    <button
      v-for="(item, i) in items"
      :key="item.key"
      type="button"
      role="option"
      class="blocks__row"
      :aria-selected="i === active"
      @mousedown.prevent
      @mouseenter="active = i"
      @click="command(item)"
    >
      <VtIcon :name="item.icon" :size="16" />
      <span>{{ t(`msgdocs.blocks.${item.key}`) }}</span>
    </button>
  </div>
</template>

<style scoped>
.blocks {
  display: grid;
  min-width: calc(var(--vt-space-14) * 3);
  max-height: calc(var(--vt-space-14) * 5);
  overflow-y: auto;
}
.blocks__row {
  all: unset;
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.blocks__row[aria-selected='true'] {
  background: var(--vt-surface-hover);
}
.blocks__empty {
  margin: 0;
  padding: var(--vt-space-2) var(--vt-space-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
