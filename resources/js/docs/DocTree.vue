<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import type { DocNode } from './api'

/**
 * M6.6 E2 (Figma 144:23628 pin 1 + dev note 1): the page tree, two levels. A page opens on click.
 * M6.10 (Figma 157:26356 + dev note 4): its ··· menu — Add sub-page, Rename (in place), Duplicate,
 * Copy link, Move to…, Delete page. Dragging reorders (a page dropped on another goes before it, at
 * that page's level); Alt+↑ / Alt+↓ on a page is the keyboard twin, Move to… changes its level.
 * M7.2 (b), Figma 167:26654 (page tree ··· menu, dev notes 1–2): "New page ▾" → New page from
 * template; ··· → Save as template… (for whoever may save one: a project admin or a workspace admin).
 */
const props = defineProps<{ nodes: DocNode[]; active: string | null; canEdit: boolean; trashOpen?: boolean; canSaveTemplate?: boolean }>()
const emit = defineEmits<{
  trash: []
  open: [id: string]
  create: [parentId: string | null]
  move: [id: string, parentId: string | null, position: number]
  remove: [id: string]
  rename: [id: string, title: string]
  duplicate: [id: string]
  copyLink: [id: string]
  moveTo: [id: string]
  fromTemplate: []
  saveTemplate: [id: string]
}>()
const { t } = useI18n()
const menu = useContextMenu()

const tops = computed(() => props.nodes.filter((n) => n.parent_id === null))
const childrenOf = (id: string) => props.nodes.filter((n) => n.parent_id === id)
const siblingsOf = (n: DocNode) => (n.parent_id === null ? tops.value : childrenOf(n.parent_id))

function openMenu(event: MouseEvent, n: DocNode) {
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  const items: ContextMenuItem[] = [
    ...(n.parent_id === null ? [{ key: 'sub', label: t('msgdocs.tree.addSub'), icon: 'plus' as const, testid: 'doc-menu-sub' }] : []),
    { key: 'rename', label: t('msgdocs.tree.rename'), icon: 'edit', testid: 'doc-menu-rename' },
    { key: 'duplicate', label: t('msgdocs.tree.duplicate'), icon: 'copy', testid: 'doc-menu-duplicate' },
    ...(props.canSaveTemplate ? [{ key: 'template', label: t('msgdocs.templates.save'), icon: 'layout' as const, testid: 'doc-menu-template' }] : []),
    { key: 'link', label: t('msgdocs.menu.copyLink'), icon: 'link', testid: 'doc-menu-link' },
    { key: 'moveTo', label: t('msgdocs.tree.moveTo'), icon: 'folder', testid: 'doc-menu-move' },
    { key: 'delete', label: t('msgdocs.tree.delete'), icon: 'trash', danger: true, divider: true, testid: 'doc-menu-delete' },
  ]
  menu.openAt(box.right, box.bottom + 4, items, (item) => {
    if (item.key === 'sub') emit('create', n.id)
    else if (item.key === 'rename') void startRename(n)
    else if (item.key === 'duplicate') emit('duplicate', n.id)
    else if (item.key === 'template') emit('saveTemplate', n.id)
    else if (item.key === 'link') emit('copyLink', n.id)
    else if (item.key === 'moveTo') emit('moveTo', n.id)
    else if (item.key === 'delete') emit('remove', n.id)
  }, button, { align: 'end', label: t('docs.tree.actions', { title: n.title }) })
}

/** M7.2 (b): "New page ▾" — a blank page or one from a template. */
function openNewMenu(event: MouseEvent) {
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  menu.openAt(box.right, box.bottom + 4, [
    { key: 'blank', label: t('msgdocs.templates.newPage'), icon: 'plus', testid: 'doc-new-blank' },
    { key: 'template', label: t('msgdocs.templates.newFromTemplate'), icon: 'copy', testid: 'doc-new-template' },
  ], (item) => (item.key === 'template' ? emit('fromTemplate') : emit('create', null)), button, { align: 'end', label: t('msgdocs.templates.newMenu') })
}

// ---- rename in place ----------------------------------------------------------------------------------
const renaming = ref<string | null>(null)
const draftTitle = ref('')
const renameInput = ref<HTMLInputElement[]>()
async function startRename(n: DocNode) {
  renaming.value = n.id
  draftTitle.value = n.title
  await nextTick()
  renameInput.value?.[0]?.select()
}
function commitRename(n: DocNode) {
  if (renaming.value !== n.id) return
  renaming.value = null
  const title = draftTitle.value.trim()
  if (title !== '' && title !== n.title) emit('rename', n.id, title)
}

// ---- keyboard twin of dragging: Alt+↑ / Alt+↓ among its siblings ------------------------------------------
function nudge(n: DocNode, by: -1 | 1) {
  if (!props.canEdit) return
  const siblings = siblingsOf(n)
  const at = siblings.findIndex((s) => s.id === n.id)
  const to = at + by
  if (to < 0 || to >= siblings.length) return
  emit('move', n.id, n.parent_id, to)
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
      <span v-if="canEdit" class="tree__add">
        <button type="button" class="icon" :aria-label="t('docs.tree.add')" :title="t('docs.tree.add')" data-testid="doc-add" @click="emit('create', null)"><VtIcon name="plus" :size="14" /></button>
        <button type="button" class="icon" aria-haspopup="menu" :aria-label="t('msgdocs.templates.newMenu')" :title="t('msgdocs.templates.newMenu')" data-testid="doc-add-menu" @click="openNewMenu"><VtIcon name="chevron-down" :size="12" /></button>
      </span>
    </div>
    <p v-if="nodes.length === 0" class="tree__empty">{{ t('docs.tree.empty') }}</p>
    <ul class="tree__list">
      <li
        v-for="n in nodes"
        :key="n.id"
        class="tree__item"
        :class="{ 'is-child': n.parent_id !== null, 'is-active': n.id === active, 'is-over': over === n.id }"
        :draggable="canEdit && renaming !== n.id"
        @dragstart="dragging = n.id"
        @dragend="dragging = null; over = null"
        @dragover.prevent="over = n.id"
        @dragleave="over = over === n.id ? null : over"
        @drop.prevent="drop(n)"
      >
        <input
          v-if="renaming === n.id"
          ref="renameInput"
          v-model="draftTitle"
          class="tree__rename"
          maxlength="200"
          :aria-label="t('docs.page.titleLabel')"
          data-testid="doc-rename-input"
          @keydown.enter.prevent="commitRename(n)"
          @keydown.esc.prevent="renaming = null"
          @blur="commitRename(n)"
        />
        <button
          v-else
          type="button"
          class="tree__open"
          :aria-current="n.id === active ? 'page' : undefined"
          :aria-keyshortcuts="canEdit ? 'Alt+ArrowUp Alt+ArrowDown' : undefined"
          data-testid="doc-node"
          @click="emit('open', n.id)"
          @keydown.alt.up.prevent="nudge(n, -1)"
          @keydown.alt.down.prevent="nudge(n, 1)"
        >
          <VtIcon name="book" :size="14" />
          <span class="tree__name">{{ n.title }}</span>
        </button>
        <button v-if="canEdit && renaming !== n.id" type="button" class="icon tree__more" aria-haspopup="menu" :aria-label="t('docs.tree.actions', { title: n.title })" :title="t('docs.tree.actions', { title: n.title })" data-testid="doc-node-menu" @click="openMenu($event, n)"><VtIcon name="more" :size="14" /></button>
      </li>
    </ul>
    <!-- M6.13 (H57 7): deleted pages wait here 30 days — for whoever may delete them. -->
    <button v-if="canEdit" type="button" class="tree__open tree__trash" :class="{ 'is-active': trashOpen }" :aria-current="trashOpen ? 'page' : undefined" data-testid="doc-trash-open" @click="emit('trash')">
      <VtIcon name="trash" :size="14" />
      <span class="tree__name">{{ t('msgdocs.trash.open') }}</span>
    </button>
  </nav>
</template>

<style scoped>
.tree__add {
  display: inline-flex;
  gap: var(--vt-space-1);
}
.tree {
  display: grid;
  min-width: 0;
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
  grid-template-columns: minmax(0, 1fr);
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
.tree__trash {
  flex: none;
  margin-top: var(--vt-space-2);
  border-top: 1px solid var(--vt-border-subtle);
  border-radius: 0;
}
.tree__trash.is-active {
  color: var(--vt-text-primary);
}
.tree__rename {
  flex: 1;
  min-width: 0;
  height: var(--vt-space-7);
  margin: calc(var(--vt-space-1) / 2) var(--vt-space-1);
  padding: 0 var(--vt-space-2);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  outline: none;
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
