<script setup lang="ts">
import { computed } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { glyphName, hueVar, isEmojiIcon } from './marks'

/**
 * A project's mark (M6.1 U6, M6.10 — Figma 152:25740): its emoji, or its Venture glyph in the project
 * colour, or — no icon — the colour dot. Decorative: the project's name is always next to it.
 */
const props = withDefaults(defineProps<{ icon?: string | null; color?: string | null; size?: number }>(), { icon: null, color: null, size: 16 })
const glyph = computed(() => glyphName(props.icon))
</script>

<template>
  <span v-if="isEmojiIcon(icon)" class="pm pm--emoji" aria-hidden="true" data-mark="emoji">{{ icon }}</span>
  <VtIcon v-else-if="glyph" :name="glyph" :size="size" class="pm pm--glyph" :style="{ color: hueVar(color) }" aria-hidden="true" data-mark="glyph" />
  <span v-else class="pm pm--dot" :style="{ background: hueVar(color) }" aria-hidden="true" data-mark="dot" />
</template>

<style scoped>
.pm {
  flex: none;
}
.pm--emoji {
  display: inline-grid;
  place-items: center;
  line-height: 1;
}
.pm--dot {
  display: inline-block;
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
}
</style>
