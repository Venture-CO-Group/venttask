<script setup lang="ts">
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { STATUS_TONE } from './api'
import type { ProjectStatus } from '@/project/types'

/**
 * M6.3 N6 (Figma 140:21614): the status pill beside the project's title — opens "Post a status
 * update" (or, for one who only reads, the history). No status yet: "Set status" for an editor.
 */
defineProps<{ status: ProjectStatus | null | undefined }>()
defineEmits<{ open: [] }>()
const { t } = useI18n()
</script>

<template>
  <button
    type="button"
    class="pill"
    :class="status ? `is-${status}` : 'is-empty'"
    :style="status ? { '--tone': STATUS_TONE[status] } : undefined"
    aria-haspopup="dialog"
    :aria-label="status ? t('status.pillLabel', { status: t(`status.value.${status}`) }) : t('status.set')"
    data-testid="status-pill"
    @click="$emit('open')"
  >
    <span v-if="status" class="pill__dot" aria-hidden="true" />
    <span class="pill__text">{{ status ? t(`status.value.${status}`) : t('status.set') }}</span>
    <VtIcon name="chevron-down" :size="12" />
  </button>
</template>

<style scoped>
.pill {
  all: unset;
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  padding: var(--vt-space-1) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--tone, var(--vt-border-strong));
  border-radius: var(--vt-radius-full);
  background: color-mix(in srgb, var(--tone, transparent) 12%, transparent);
  /* AA in both themes: the hue is the border, the dot and the tint; the text keeps a text token. */
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.pill.is-empty {
  color: var(--vt-text-secondary);
  border-style: dashed;
}
.pill:hover {
  background: color-mix(in srgb, var(--tone, var(--vt-text-primary)) 18%, transparent);
}
.pill:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.pill__dot {
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--tone);
}
</style>
