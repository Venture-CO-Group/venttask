<script setup lang="ts">
import { NodeViewWrapper, nodeViewProps } from '@tiptap/vue-3'
import TaskRefChip from './TaskRefChip.vue'

/** The taskRef node inside the editor: the same live chip, not a link while editing. */
defineProps(nodeViewProps)
</script>

<template>
  <NodeViewWrapper as="span" class="tref-node" contenteditable="false">
    <TaskRefChip :id="String(node.attrs.id ?? '')" :workspace="String(node.attrs.workspace ?? '')" static />
  </NodeViewWrapper>
</template>
