<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtIcon, VtMenu, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { DocNode } from './api'

/**
 * M6.6 E2 (Figma 144:23628 pin 1 + dev note 1): the page tree, two levels. A page opens on click;
 * its menu adds a subpage, moves it up / down, into the page above or back out, and deletes it —
 * the keyboard twin of dragging (a page dropped on another goes before it, at that page's level).
 */
const props = defineProps<{ nodes: DocNode[]; active: string | null; canEdit: boolean }>()
const emit = defineEmits<{
  open: [id: string]
  create: [parentId: string | null]
  move: [id: string, parentId: string | null, position: number]
  remove: [id: string]
}>()
const { t } = useI18n()

const tops = computed(() => props.nodes.filter((n) => n.parent_id === null))
const childrenOf = (id: string) => props.nodes.filter((n) => n.parent_id === id)
const siblingsOf = (n: DocNode) => (n.parent_id === null ? tops.value : childrenOf(n.parent_id))

function menu(n: DocNode): VtMenuItem[] {
  const siblings = siblingsOf(n)
  const at = siblings.findIndex((s) => s.id === n.id)
  const above = n.parent_id === null ? tops.value[at - 1] : undefined
  return [
    ...(n.parent_id === null ? [{ key: 'sub', label: t('docs.tree.addSub') }] : []),
    ...(at > 0 ? [{ key: 'up', label: t('docs.tree.up') }] : []),
    ...(at < siblings.length - 1 ? [{ key: 'down', label: t('docs.tree.down') }] : []),
    // Two levels: only a page without subpages goes under the one above it.
    ...(above && childrenOf(n.id).length === 0 ? [{ key: 'in', label: t('docs.tree.indent') }] : []),
    ...(n.parent_id !== null ? [{ key: 'out', label: t('docs.tree.outdent') }] : []),
    { key: 'delete', label: t('docs.tree.delete'), danger: true },
  ]
}
function onMenu(n: DocNode, key: string) {
  const siblings = siblingsOf(n)
  const at = siblings.findIndex((s) => s.id === n.id)
  if (key === 'sub') emit('create', n.id)
  else if (key === 'up') emit('move', n.id, n.parent_id, at - 1)
  else if (key === 'down') emit('move', n.id, n.parent_id, at + 1)
  else if (key === 'in') {
    const above = tops.value[at - 1]
    if (above) emit('move', n.id, above.id, childrenOf(above.id).length)
  } else if (key === 'out') {
    const parentAt = tops.value.findIndex((p) => p.id === n.parent_id)
    emit('move', n.id, null, parentAt + 1)
  } else if (key === 'delete') emit('remove', n.id)
}

// ---- drag to reorder (dev note 1) -----------------------------------------------------------------
const dragging = ref<string | null>(null)
const over = ref<string | null>(null)
function drop(target: DocNode) {
  const id = dragging.value
  dragging.value = null
  over.value = null
  if (!id || id === target.id) return
  const moving = props.nodes.find((n) => n.id === id)
  if (!moving) return
  // A page with subpages stays on the top level.
  if (target.parent_id !== null && childrenOf(id).length > 0) return
  const siblings = siblingsOf(target).filter((s) => s.id !== id)
  emit('move', id, target.parent_id, siblings.findIndex((s) => s.id === target.id))
}
</script>

<template>
  <nav class="tree" :aria-label="t('docs.tree.label')" data-testid="doc-tree">
    <div class="tree__head">
      <span class="tree__title">{{ t('docs.tree.title') }}</span>
      <button v-if="canEdit" type="button" class="icon" :aria-label="t('docs.tree.add')" :title="t('docs.tree.add')" data-testid="doc-add" @click="emit('create', null)"><VtIcon name="plus" :size="14" /></button>
    </div>
    <p v-if="nodes.length === 0" class="tree__empty">{{ t('docs.tree.empty') }}</p>
    <ul class="tree__list">
      <li
        v-for="n in nodes"
        :key="n.id"
        class="tree__item"
        :class="{ 'is-child': n.parent_id !== null, 'is-active': n.id === active, 'is-over': over === n.id }"
        :draggable="canEdit"
        @dragstart="dragging = n.id"
        @dragend="dragging = null; over = null"
        @dragover.prevent="over = n.id"
        @dragleave="over = over === n.id ? null : over"
        @drop.prevent="drop(n)"
      >
        <button type="button" class="tree__open" :aria-current="n.id === active ? 'page' : undefined" data-testid="doc-node" @click="emit('open', n.id)">
          <VtIcon name="file" :size="14" />
          <span class="tree__name">{{ n.title }}</span>
        </button>
        <VtMenu v-if="canEdit" :items="menu(n)" :label="t('docs.tree.actions', { title: n.title })" align="end" @select="(m) => onMenu(n, m.key)">
          <template #trigger="slot"><button type="button" class="icon tree__more" v-bind="slot" :aria-label="t('docs.tree.actions', { title: n.title })"><VtIcon name="more" :size="14" /></button></template>
        </VtMenu>
      </li>
    </ul>
  </nav>
</template>

<style scoped>
.tree {
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
  align-content: start;
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.tree__head {
  display: flex;
  align-items: center;
  padding: var(--vt-space-1) var(--vt-space-2);
}
.tree__title {
  flex: 1;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}
.tree__empty {
  margin: 0;
  padding: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.tree__list {
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.tree__item {
  display: flex;
  align-items: center;
  border-radius: var(--vt-radius-sm);
}
.tree__item.is-child {
  padding-left: var(--vt-space-4);
}
.tree__item.is-active,
.tree__item:hover {
  background: var(--vt-surface-hover);
}
.tree__item.is-over {
  box-shadow: inset 0 2px 0 var(--vt-accent);
}
.tree__open {
  all: unset;
  display: flex;
  flex: 1;
  gap: var(--vt-space-2);
  align-items: center;
  min-width: 0;
  height: var(--vt-space-8);
  padding: 0 var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.tree__item.is-active .tree__open {
  color: var(--vt-text-primary);
}
.tree__open:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.tree__name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.icon {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.icon:hover,
.icon:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
</style>
