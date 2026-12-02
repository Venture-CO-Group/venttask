<script setup lang="ts">
import { NodeViewWrapper, nodeViewProps } from '@tiptap/vue-3'
import { useI18n } from '@/i18n'
import DocImage from './DocImage.vue'
import { ALT_MAX } from './docFiles'

/** M7.2 (c): the image node inside the editor — the same states as on the read view, plus its alt text. */
const props = defineProps(nodeViewProps)
const { t } = useI18n()

function setAlt(event: Event): void {
  props.updateAttributes({ alt: (event.target as HTMLInputElement).value.slice(0, ALT_MAX) })
}
</script>

<template>
  <NodeViewWrapper class="dimg-node" contenteditable="false" data-drag-handle>
    <DocImage :file="String(node.attrs.file ?? '')" :alt="String(node.attrs.alt ?? '')">
      <input
        v-if="editor.isEditable"
        class="dimg-node__alt"
        type="text"
        :value="String(node.attrs.alt ?? '')"
        :maxlength="ALT_MAX"
        :placeholder="t('msgdocs.docfiles.altPlaceholder')"
        :aria-label="t('msgdocs.docfiles.altLabel')"
        data-testid="doc-image-alt"
        @input="setAlt"
        @keydown.stop
      />
    </DocImage>
  </NodeViewWrapper>
</template>

<style scoped>
.dimg-node__alt {
  box-sizing: border-box;
  width: min(100%, calc(var(--vt-space-10) * 10));
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.dimg-node__alt:focus-visible {
  border-color: var(--vt-accent);
  outline: none;
}
</style>
