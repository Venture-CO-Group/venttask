<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from '@/i18n'
import type { RichDoc } from '@/richtext/types'
import { lineDiff, linesOf } from './diff'

/**
 * M6.10 (Figma 157:26481 + dev note 4): two versions side by side, line by line — the older one on
 * the left with its removed lines, the newer one on the right with its added lines. The actions
 * (Close / Restore, or the conflict's three choices) are the caller's slot. The line's text keeps
 * text/primary on the soft tone (the Figma's coloured text fails AA on the light theme); the sign
 * and the edge carry the colour.
 */
const props = defineProps<{ leftLabel: string; rightLabel: string; left: RichDoc | null; right: RichDoc | null; leftTitle?: string; rightTitle?: string }>()
const { t } = useI18n()

const diff = computed(() => {
  const before = [...(props.leftTitle !== undefined ? [props.leftTitle] : []), ...linesOf(props.left)]
  const after = [...(props.rightTitle !== undefined ? [props.rightTitle] : []), ...linesOf(props.right)]
  return lineDiff(before, after)
})
</script>

<template>
  <div class="cmp" data-testid="doc-compare-view">
    <div class="cmp__cols">
      <section class="cmp__side" :aria-label="leftLabel">
        <h3 class="cmp__label">{{ leftLabel }}</h3>
        <p v-for="(line, i) in diff.left" :key="i" class="cmp__line" :class="`is-${line.kind}`">
          <span class="cmp__sign" aria-hidden="true">{{ line.kind === 'removed' ? '−' : ' ' }}</span>
          <span v-if="line.kind === 'removed'" class="sr">{{ t('msgdocs.compare.removed') }}</span>
          <span class="cmp__text">{{ line.text }}</span>
        </p>
        <p v-if="diff.left.length === 0" class="cmp__none">{{ t('msgdocs.compare.empty') }}</p>
      </section>
      <section class="cmp__side" :aria-label="rightLabel">
        <h3 class="cmp__label">{{ rightLabel }}</h3>
        <p v-for="(line, i) in diff.right" :key="i" class="cmp__line" :class="`is-${line.kind}`">
          <span class="cmp__sign" aria-hidden="true">{{ line.kind === 'added' ? '+' : ' ' }}</span>
          <span v-if="line.kind === 'added'" class="sr">{{ t('msgdocs.compare.added') }}</span>
          <span class="cmp__text">{{ line.text }}</span>
        </p>
        <p v-if="diff.right.length === 0" class="cmp__none">{{ t('msgdocs.compare.empty') }}</p>
      </section>
    </div>
    <div class="cmp__actions">
      <slot />
    </div>
  </div>
</template>

<style scoped>
.cmp {
  display: grid;
  gap: var(--vt-space-4);
}
.cmp__cols {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--vt-space-4);
}
.cmp__side {
  display: grid;
  gap: var(--vt-space-2);
  align-content: start;
  min-width: 0;
  padding: var(--vt-space-3) var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.cmp__label {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cmp__line {
  display: flex;
  gap: var(--vt-space-2);
  margin: 0;
  padding: var(--vt-space-1) var(--vt-space-2);
  border-left: 2px solid transparent;
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-mono-s);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.cmp__line.is-removed {
  border-left-color: var(--vt-status-danger);
  background: var(--vt-status-danger-soft);
}
.cmp__line.is-added {
  border-left-color: var(--vt-status-success);
  background: var(--vt-status-success-soft);
}
.cmp__sign {
  flex: none;
  width: 1ch;
}
.cmp__none {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cmp__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  justify-content: flex-end;
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
@media (max-width: 900px) {
  .cmp__cols {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
