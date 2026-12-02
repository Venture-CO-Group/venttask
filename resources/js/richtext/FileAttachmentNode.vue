<script setup lang="ts">
import { NodeViewWrapper, nodeViewProps } from '@tiptap/vue-3'
import DocAttachment from './DocAttachment.vue'

/** M7.2 (c): the attachment chip inside the editor (Figma 167:26654 dev note 4). */
defineProps(nodeViewProps)
</script>

<template>
  <NodeViewWrapper class="dchip-node" contenteditable="false" data-drag-handle>
    <DocAttachment :file="String(node.attrs.file ?? '')" />
  </NodeViewWrapper>
</template>
