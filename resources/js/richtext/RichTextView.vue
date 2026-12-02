<script setup lang="ts">
import { h, type VNode } from 'vue'
import type { RichNode } from './types'
import { safeHref } from './types'
import TaskRefChip from './TaskRefChip.vue'
import TaskCard from './TaskCard.vue'
import DocImage from './DocImage.vue'
import DocAttachment from './DocAttachment.vue'

/**
 * Draws allowlisted Tiptap JSON node by node as Vue elements — never as HTML (CLAUDE.md: raw HTML
 * is not stored and not rendered). A node or mark it does not know is not drawn.
 */
const props = defineProps<{ doc: RichNode | null | undefined }>()

function marks(node: RichNode): VNode | string {
  let out: VNode | string = node.text ?? ''
  for (const mark of node.marks ?? []) {
    if (mark.type === 'bold') out = h('strong', out)
    else if (mark.type === 'italic') out = h('em', out)
    else if (mark.type === 'strike') out = h('s', out)
    else if (mark.type === 'code') out = h('code', { class: 'rt__code' }, out)
    else if (mark.type === 'link') {
      const href = safeHref(mark.attrs?.href)
      if (href) out = h('a', { href, target: '_blank', rel: 'noopener noreferrer nofollow ugc', class: 'rt__link' }, out)
    }
  }
  return out
}

function draw(node: RichNode, key: number): VNode | string | null {
  const kids = () => (node.content ?? []).map(draw).filter((x): x is VNode | string => x !== null)
  switch (node.type) {
    case 'text':
      return marks(node)
    case 'hardBreak':
      return h('br', { key })
    case 'paragraph':
      return h('p', { key, class: 'rt__p' }, kids())
    case 'bulletList':
      return h('ul', { key, class: 'rt__list' }, kids())
    case 'orderedList':
      return h('ol', { key, class: 'rt__list', start: node.attrs?.start ?? 1 }, kids())
    case 'listItem':
      return h('li', { key }, kids())
    case 'taskList':
      return h('ul', { key, class: 'rt__tasks' }, kids())
    case 'taskItem':
      return h('li', { key, class: 'rt__task', 'data-checked': node.attrs?.checked ? 'true' : 'false' }, [
        h('input', { type: 'checkbox', checked: !!node.attrs?.checked, disabled: true, 'aria-hidden': 'true', tabindex: -1 }),
        h('div', kids()),
      ])
    case 'codeBlock':
      return h('pre', { key, class: 'rt__pre' }, [h('code', kids())])
    case 'blockquote':
      return h('blockquote', { key, class: 'rt__quote' }, kids())
    case 'mention':
      return h('span', { key, class: 'rt__mention', 'data-sub': node.attrs?.id }, `@${node.attrs?.label ?? ''}`)
    // M6.6 E2 (project docs): headings 2–3 and a task embedded as a live card.
    case 'heading':
      return h(node.attrs?.level === 3 ? 'h4' : 'h3', { key, class: `rt__h rt__h--${node.attrs?.level === 3 ? 3 : 2}` }, kids())
    case 'taskCard':
      return typeof node.attrs?.id === 'string' && typeof node.attrs?.workspace === 'string' ? h(TaskCard, { key, id: node.attrs.id, workspace: node.attrs.workspace }) : null
    // M7.2 (c): an image or an attachment on a project doc — by file id; its state comes from the page's files.
    case 'image':
      return typeof node.attrs?.file === 'string' ? h(DocImage, { key, file: node.attrs.file, alt: node.attrs.alt ?? '' }) : null
    case 'fileAttachment':
      return typeof node.attrs?.file === 'string' ? h(DocAttachment, { key, file: node.attrs.file }) : null
    case 'taskRef':
      // M6.2 T9: a live chip, resolved for this viewer (restricted when they may not see it).
      return typeof node.attrs?.id === 'string' && typeof node.attrs?.workspace === 'string' ? h(TaskRefChip, { key, id: node.attrs.id, workspace: node.attrs.workspace }) : null
    default:
      return null
  }
}

const render = () => h('div', { class: 'rt' }, props.doc?.type === 'doc' ? (props.doc.content ?? []).map(draw).filter((x) => x !== null) : [])
</script>

<template>
  <render />
</template>

<style scoped>
.rt {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m-size) / var(--vt-type-body-m-line-height) var(--vt-font-body);
  overflow-wrap: anywhere;
}
.rt :deep(.rt__p) {
  margin: 0 0 var(--vt-space-2);
}
.rt :deep(.rt__p:last-child) {
  margin-bottom: 0;
}
.rt :deep(.rt__list),
.rt :deep(.rt__tasks) {
  margin: 0 0 var(--vt-space-2);
  padding-left: var(--vt-space-5);
}
.rt :deep(.rt__tasks) {
  padding-left: 0;
  list-style: none;
}
.rt :deep(.rt__task) {
  display: flex;
  gap: var(--vt-space-2);
  align-items: baseline;
}
.rt :deep(.rt__task[data-checked='true'] > div) {
  color: var(--vt-text-secondary);
  text-decoration: line-through;
}
.rt :deep(.rt__code),
.rt :deep(.rt__pre) {
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  font-family: var(--vt-font-mono);
}
.rt :deep(.rt__code) {
  padding: 0 var(--vt-space-1);
}
.rt :deep(.rt__pre) {
  margin: 0 0 var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  overflow-x: auto;
}
.rt :deep(.rt__quote) {
  margin: 0 0 var(--vt-space-2);
  padding-left: var(--vt-space-3);
  border-left: 2px solid var(--vt-border);
  color: var(--vt-text-secondary);
}
.rt :deep(.rt__link) {
  color: var(--vt-accent);
  text-decoration: underline;
}
.rt :deep(.rt__h) {
  margin: var(--vt-space-3) 0 var(--vt-space-2);
  color: var(--vt-text-primary);
  font-family: var(--vt-font-display);
  font-weight: var(--vt-weight-medium);
}
.rt :deep(.rt__h--2) {
  font-size: var(--vt-type-heading-h2-size);
  line-height: var(--vt-type-heading-h2-line-height);
}
.rt :deep(.rt__h--3) {
  font-size: var(--vt-type-heading-h3-size);
  line-height: var(--vt-type-heading-h3-line-height);
}
.rt :deep(.rt__mention) {
  color: var(--vt-accent);
  font-weight: var(--vt-weight-medium);
}
</style>
