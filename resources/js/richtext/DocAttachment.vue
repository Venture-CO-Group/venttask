<script setup lang="ts">
import { computed, onMounted, watch } from 'vue'
import { VtBadge, VtIcon, VtProgressBar, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useDocFiles } from './docFiles'

/**
 * M7.2 (c), Figma 167:26654 (attachment chip, dev note 4): a file attached on a project doc — its
 * name, type and size, and a download that is always an attachment (rule 9, only when clean).
 * Scanning and infected as for images (an infected one never opens); removed / not available say so.
 */
const props = defineProps<{ file: string }>()
const { t } = useI18n()
const files = useDocFiles()

const state = computed(() => (files ? files.state(props.file) : { id: props.file, state: 'unavailable' as const }))
const progress = computed(() => files?.progress(props.file) ?? null)
const name = computed(() => state.value?.name ?? '')
const locale = computed(() => files?.locale ?? 'en')

onMounted(() => files?.want(props.file))
watch(() => props.file, (id) => files?.want(id))

function size(bytes: number): string {
  return new Intl.NumberFormat(locale.value, { style: 'unit', unit: bytes >= 1048576 ? 'megabyte' : 'kilobyte', maximumFractionDigits: 1 }).format(bytes >= 1048576 ? bytes / 1048576 : Math.max(1, bytes / 1024))
}
function type(mime: string, file: string): string {
  const ext = file.includes('.') ? file.slice(file.lastIndexOf('.') + 1) : ''
  return (ext || mime.split('/')[1] || '').toUpperCase().slice(0, 8)
}

const view = computed<{ kind: string; icon: VtIconName; title: string; meta: string }>(() => {
  const s = state.value
  const meta = s?.bytes !== undefined ? t('msgdocs.docfiles.meta', { type: type(s.mime ?? '', name.value), size: size(s.bytes) }) : ''
  switch (progress.value !== null ? 'uploading' : s?.state) {
    case 'uploading':
      return { kind: 'uploading', icon: 'upload', title: name.value, meta: t('msgdocs.docfiles.uploading', { name: size(s?.bytes ?? 0), percent: new Intl.NumberFormat(locale.value, { style: 'percent', maximumFractionDigits: 0 }).format(progress.value ?? 0) }) }
    case 'clean':
      return { kind: 'clean', icon: 'paperclip', title: name.value, meta }
    case 'infected':
      return { kind: 'infected', icon: 'shield', title: name.value, meta: t('msgdocs.docfiles.chipBlocked') }
    case 'removed':
      return { kind: 'removed', icon: 'trash', title: t('msgdocs.docfiles.removed'), meta: '' }
    case 'unavailable':
      return { kind: 'unavailable', icon: 'lock', title: t('msgdocs.docfiles.unavailable'), meta: t('msgdocs.docfiles.unavailableHint') }
    default:
      return { kind: 'scanning', icon: 'scan', title: name.value, meta: t('msgdocs.docfiles.scanning') }
  }
})
</script>

<template>
  <div class="dchip" :data-state="view.kind" data-testid="doc-attachment" :data-file="file">
    <VtIcon :name="view.icon" :size="16" class="dchip__icon" />
    <span class="dchip__text">
      <span class="dchip__name">{{ view.title }}</span>
      <span v-if="view.meta" class="dchip__meta">{{ view.meta }}</span>
      <VtProgressBar v-if="view.kind === 'uploading'" :value="Math.round((progress ?? 0) * 100)" :label="t('msgdocs.docfiles.uploadingLabel', { name })" />
    </span>
    <button
      v-if="view.kind === 'clean'"
      type="button"
      class="dchip__download"
      :aria-label="t('msgdocs.docfiles.download', { name })"
      :title="t('msgdocs.docfiles.download', { name })"
      contenteditable="false"
      data-testid="doc-attachment-download"
      @mousedown.prevent
      @click="files?.download(file)"
    >
      <VtIcon name="download" :size="14" />
    </button>
    <VtBadge v-else-if="view.kind === 'infected'" tone="danger" dot>{{ t('msgdocs.docfiles.infected') }}</VtBadge>
    <slot />
  </div>
</template>

<style scoped>
.dchip {
  display: flex;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  align-items: center;
  box-sizing: border-box;
  max-width: 100%;
  margin: var(--vt-space-2) 0;
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-surface-2);
}
.dchip__icon {
  flex: none;
  color: var(--vt-text-secondary);
}
.dchip[data-state='scanning'] .dchip__icon {
  color: var(--vt-status-info);
}
.dchip[data-state='infected'] .dchip__icon {
  color: var(--vt-status-danger);
}
.dchip__text {
  display: grid;
  flex: 1;
  min-width: 0;
}
.dchip__name {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.dchip__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.dchip__download {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.dchip__download:hover,
.dchip__download:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.dchip__download:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 1px;
}
</style>
