<script setup lang="ts">
import { NodeViewWrapper, nodeViewProps } from '@tiptap/vue-3'
import TaskCard from './TaskCard.vue'

/** M6.6 E2: the taskCard node inside the editor — the same live card, not a link while editing. */
defineProps(nodeViewProps)
</script>

<template>
  <NodeViewWrapper class="tcard-node" contenteditable="false" data-drag-handle>
    <TaskCard :id="String(node.attrs.id ?? '')" :workspace="String(node.attrs.workspace ?? '')" static />
  </NodeViewWrapper>
</template>
