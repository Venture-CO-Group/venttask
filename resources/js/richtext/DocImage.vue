<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { VtIcon, VtProgressBar, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useDocFiles } from './docFiles'

/**
 * M7.2 (c), Figma 167:26654 (image node states): an image on a project doc. Its JSON holds only the
 * file id and alt text; what is shown comes from the reader's file states — Uploading (progress),
 * Scanning (ventSec), Clean (the short-lived preview), Infected (blocked, never opens), Removed,
 * Not available (another project or workspace, or no access). Without a doc around it (no file
 * context) it is "not available".
 */
const props = defineProps<{ file: string; alt?: string }>()
const { t } = useI18n()
const files = useDocFiles()

const state = computed(() => (files ? files.state(props.file) : { id: props.file, state: 'unavailable' as const }))
const progress = computed(() => files?.progress(props.file) ?? null)
const name = computed(() => state.value?.name ?? '')
const percent = computed(() => new Intl.NumberFormat(files?.locale ?? 'en', { style: 'percent', maximumFractionDigits: 0 }).format(progress.value ?? 0))
const src = ref<string | null>(null)

onMounted(() => files?.want(props.file))
watch(() => props.file, (id) => files?.want(id))
watch(
  () => [state.value?.state, state.value?.preview] as const,
  async ([s, preview]) => {
    src.value = s === 'clean' && preview && files ? await files.previewUrl(props.file) : null
  },
  { immediate: true },
)

const view = computed<{ kind: string; icon: VtIconName; title?: string; hint?: string }>(() => {
  switch (progress.value !== null ? 'uploading' : state.value?.state) {
    case 'uploading':
      return { kind: 'uploading', icon: 'upload', title: t('msgdocs.docfiles.uploading', { name: name.value, percent: percent.value }) }
    case 'clean':
      return { kind: 'clean', icon: 'image' }
    case 'infected':
      return { kind: 'infected', icon: 'shield', title: t('msgdocs.docfiles.blocked'), hint: t('msgdocs.docfiles.blockedHint') }
    case 'removed':
      return { kind: 'removed', icon: 'trash', title: t('msgdocs.docfiles.removed') }
    case 'unavailable':
      return { kind: 'unavailable', icon: 'lock', title: t('msgdocs.docfiles.unavailable'), hint: t('msgdocs.docfiles.unavailableHint') }
    default:
      return { kind: 'scanning', icon: 'scan', title: t('msgdocs.docfiles.scanning'), hint: t('msgdocs.docfiles.scanningHint') }
  }
})
</script>

<template>
  <figure class="dimg" :data-state="view.kind" data-testid="doc-image" :data-file="file">
    <img v-if="view.kind === 'clean' && src" :src="src" :alt="alt ?? ''" class="dimg__img" loading="lazy" referrerpolicy="no-referrer" />
    <div v-else class="dimg__tile" :class="`dimg__tile--${view.kind}`" :role="view.kind === 'clean' ? 'img' : 'status'" :aria-label="view.kind === 'clean' ? t('msgdocs.docfiles.imageLabel', { name: alt || name }) : undefined">
      <VtIcon :name="view.icon" :size="view.kind === 'clean' ? 24 : 18" class="dimg__icon" />
      <p v-if="view.title" class="dimg__title">{{ view.title }}</p>
      <p v-if="view.hint" class="dimg__hint">{{ view.hint }}</p>
      <VtProgressBar v-if="view.kind === 'uploading'" class="dimg__bar" :value="Math.round((progress ?? 0) * 100)" :label="t('msgdocs.docfiles.uploadingLabel', { name })" />
    </div>
    <slot />
  </figure>
</template>

<style scoped>
.dimg {
  display: grid;
  gap: calc(var(--vt-space-1) * 1.5);
  max-width: 100%;
  margin: var(--vt-space-2) 0;
}
.dimg__img {
  display: block;
  max-width: 100%;
  height: auto;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
}
/* Figma 167:26654: a 130 px tile per state; text wraps (DE / RU), nothing has a fixed text width. */
.dimg__tile {
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-1) * 1.5);
  align-items: center;
  justify-content: center;
  box-sizing: border-box;
  width: min(100%, calc(var(--vt-space-10) * 5));
  min-height: calc(var(--vt-space-8) * 4 + var(--vt-space-1));
  padding: var(--vt-space-3);
  border: 1px solid transparent;
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  text-align: center;
}
.dimg__tile--uploading {
  border: 1px dashed var(--vt-border);
}
.dimg__tile--clean {
  border-color: var(--vt-border-subtle);
  background: var(--vt-accent-soft);
  color: var(--vt-accent);
}
.dimg__tile--infected {
  border-color: var(--vt-status-danger);
  background: var(--vt-status-danger-soft);
}
.dimg__tile--infected .dimg__icon,
.dimg__tile--infected .dimg__title {
  color: var(--vt-status-danger);
}
.dimg__tile--infected .dimg__title {
  font: var(--vt-type-body-s-medium);
}
.dimg__title,
.dimg__hint {
  margin: 0;
  font: var(--vt-type-caption);
}
.dimg__hint {
  color: var(--vt-text-secondary);
}
.dimg__tile--infected .dimg__hint {
  color: var(--vt-text-secondary);
}
.dimg__bar {
  align-self: stretch;
}
</style>
