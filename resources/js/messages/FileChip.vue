<script setup lang="ts">
import { computed } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * One file chip of a post (Figma 157:26224): an image or file glyph, the name and the size; while
 * it uploads, a turning arrow and "uploading 64%…". A chip opens the file only when the server
 * allows it (clean, rule 9) — otherwise it says why (scanning / infected). The × removes it (the
 * uploader or a project admin; in the composer: before posting).
 */
const props = defineProps<{
  name: string
  bytes: number
  mime: string
  locale: string
  /** 0–1 while uploading; null once it arrived. */
  progress?: number | null
  status?: 'pending' | 'clean' | 'infected' | 'unscanned' | null
  canOpen?: boolean
  canRemove?: boolean
  failed?: boolean
}>()
const emit = defineEmits<{ open: []; remove: [] }>()
const { t } = useI18n()

const size = computed(() =>
  new Intl.NumberFormat(props.locale, { style: 'unit', unit: props.bytes >= 1048576 ? 'megabyte' : 'kilobyte', maximumFractionDigits: 1 }).format(
    props.bytes >= 1048576 ? props.bytes / 1048576 : Math.max(1, props.bytes / 1024),
  ),
)
const percent = computed(() => new Intl.NumberFormat(props.locale, { style: 'percent', maximumFractionDigits: 0 }).format(props.progress ?? 0))
const uploading = computed(() => props.progress !== null && props.progress !== undefined)
const meta = computed(() => {
  if (props.failed) return t('msgdocs.files.failed')
  if (props.status === 'infected') return t('files.status.infected')
  if (props.status === 'pending') return t('msgdocs.files.checking', { size: size.value })
  // Rule 9: a post's file opens only once clean — an unscanned one says so.
  if (props.status === 'unscanned') return t('msgdocs.files.notScanned', { size: size.value })
  return size.value
})
</script>

<template>
  <span class="chip" :class="{ 'is-uploading': uploading, 'is-infected': status === 'infected' || failed }" data-testid="post-file">
    <template v-if="uploading">
      <VtIcon name="refresh" :size="16" class="chip__spin" />
      <span class="chip__meta" role="status">{{ t('msgdocs.files.uploading', { percent }) }}</span>
      <span class="sr">{{ name }}</span>
    </template>
    <button v-else type="button" class="chip__open" :disabled="!canOpen" :title="canOpen ? t('msgdocs.files.download', { name }) : meta" @click="emit('open')">
      <VtIcon :name="mime.startsWith('image/') ? 'image' : 'file'" :size="16" />
      <span class="chip__text">
        <span class="chip__name">{{ name }}</span>
        <span class="chip__meta">{{ meta }}</span>
      </span>
    </button>
    <button v-if="canRemove && !uploading" type="button" class="chip__x" :aria-label="t('files.remove', { name })" :title="t('files.remove', { name })" data-testid="post-file-remove" @click="emit('remove')">
      <VtIcon name="x" :size="12" />
    </button>
  </span>
</template>

<style scoped>
.chip {
  display: inline-flex;
  gap: var(--vt-space-1);
  align-items: center;
  max-width: 100%;
  min-width: 0;
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
}
.chip.is-uploading {
  gap: var(--vt-space-2);
}
.chip.is-infected {
  border-color: var(--vt-status-danger);
}
.chip__open {
  all: unset;
  display: inline-flex;
  gap: var(--vt-space-2);
  align-items: center;
  min-width: 0;
  cursor: pointer;
}
.chip__open:disabled {
  cursor: default;
}
.chip__open:focus-visible,
.chip__x:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.chip__text {
  display: grid;
  min-width: 0;
  font: var(--vt-type-caption);
}
.chip__name {
  overflow: hidden;
  color: var(--vt-text-primary);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.chip__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.chip__x {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-5);
  height: var(--vt-space-5);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.chip__x:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.chip__spin {
  animation: chip-spin var(--vt-motion-pulse-duration) linear infinite;
}
@media (prefers-reduced-motion: reduce) {
  .chip__spin {
    animation: none;
  }
}
@keyframes chip-spin {
  to {
    transform: rotate(360deg);
  }
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
