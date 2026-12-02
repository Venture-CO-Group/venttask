<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, ref, watch } from 'vue'
import { VtButton, VtIcon, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import { claudeLinkApi, refusedField, safeClaudeHref, type ClaudeLink, type ClaudeSubject } from './api'

/**
 * M7.14 (Figma 167:26650 + dev notes 1–4; owner decision: link only). The "Claude project · <label>"
 * chip of a project header or a task panel. Link only: no fetch of claude.ai, no preview, favicon or
 * status — the chip is a plain link that opens in a new tab (noopener noreferrer).
 *
 * - Editors and up: the chip opens its menu — Open in Claude, Copy ventTask link for Claude (the
 *   back-link for the Claude project's instructions), Edit link…, Unlink (at once, Undo in the toast:
 *   rule 4, no confirmation). With no link, the panel shows a ghost "Link Claude project" button; the
 *   project header offers it in its ··· menu (openDialog, exposed).
 * - Everyone else: the chip still opens the link; a lock note says why there is no menu.
 * - Saving is optimistic: the chip shows at once and steps back on failure (rule 6) — with Retry for a
 *   network or server error; a 403 / 404 (the right or the subject is gone) reloads the state and says
 *   so without Retry; a 422 reopens the dialog on the field the server named.
 * - The label is the members' text: isolated (<bdi>) so it cannot turn the chip's own words around.
 * - A failed read shows a small error with Retry (no silent failure, rule 6).
 */
const props = withDefaults(defineProps<{ slug: string; subjectType: ClaudeSubject; subjectId: string; backlink: string; variant?: 'header' | 'panel' }>(), { variant: 'panel' })
const emit = defineEmits<{ changed: [link: ClaudeLink | null] }>()
const LinkDialog = defineAsyncComponent(() => import('./ClaudeLinkDialog.vue'))

const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const menu = useContextMenu()

const ready = ref(false)
const link = ref<ClaudeLink | null>(null)
const canEdit = ref(false)
const dialog = ref<{ url: string; label: string | null; error: 'url' | 'label' | null } | null>(null)
const loadError = ref(false)
const chip = ref<HTMLElement | null>(null)
const api = computed(() => claudeLinkApi(props.slug, props.subjectType, props.subjectId))
const href = computed(() => safeClaudeHref(link.value?.url))

const chipText = computed(() => (link.value?.label ? t('claudelink.chip', { label: link.value.label }) : t('claudelink.chipPlain')))
/** The chip's words around the label, from one message (no concatenated sentence): [before, label, after]. */
const MARK = '\u0000'
const chipParts = computed((): [string, string, string] => {
  const label = link.value?.label
  if (!label) return [t('claudelink.chipPlain'), '', '']
  const [before = '', after = ''] = t('claudelink.chip', { label: MARK }).split(MARK)
  return [before, label, after]
})

let loadSeq = 0
async function load(): Promise<void> {
  const seq = ++loadSeq
  try {
    const response = await api.value.get()
    if (seq !== loadSeq) return
    link.value = response.data
    canEdit.value = response.meta.can_edit
    loadError.value = false
  } catch (error) {
    if (seq !== loadSeq) return
    link.value = null
    canEdit.value = false
    // Not visible (any more): nothing to show. Anything else: say so, with Retry.
    loadError.value = !(error instanceof HttpError && error.status === 404)
  }
}

function emitChange(): void {
  emit('changed', link.value)
}

async function copyBacklink(): Promise<void> {
  try {
    await navigator.clipboard.writeText(new URL(props.backlink, window.location.origin).toString())
    toast({ variant: 'success', title: t('claudelink.copied') })
  } catch {
    toast({ variant: 'error', title: t('claudelink.copyFailed') })
  }
}

function openDialog(): void {
  if (!canEdit.value) return
  dialog.value = { url: link.value?.url ?? '', label: link.value?.label ?? null, error: null }
}

async function save(value: { url: string; label: string | null }): Promise<void> {
  const before = link.value
  const now = new Date().toISOString()
  dialog.value = null
  // Optimistic: the chip shows the new address and label at once.
  link.value = { id: before?.id ?? '', subject_type: props.subjectType, subject_id: props.subjectId, url: value.url, label: value.label, created_at: before?.created_at ?? now, updated_at: now }
  try {
    const response = await api.value.save(value)
    link.value = response.data
    if (!before) toast({ variant: 'success', title: t('claudelink.linked') })
    emitChange()
  } catch (error) {
    link.value = before
    if (error instanceof HttpError && error.status === 422) {
      dialog.value = { url: value.url, label: value.label, error: refusedField(error.body) }
      return
    }
    if (refusedForGood(error)) return
    toast({
      variant: 'error',
      title: t('claudelink.saveFailed'),
      description: t('claudelink.saveFailedText'),
      action: { label: t('actions.retry'), onAction: () => void save(value) },
    })
  }
}

async function unlink(): Promise<void> {
  const before = link.value
  if (!before) return
  link.value = null
  try {
    const { undo_token } = await api.value.unlink()
    const description = before.label
      ? t(props.subjectType === 'project' ? 'claudelink.unlinkedProject' : 'claudelink.unlinkedTask', { label: before.label })
      : t(props.subjectType === 'project' ? 'claudelink.unlinkedProjectPlain' : 'claudelink.unlinkedTaskPlain')
    undo.offer({ token: undo_token, title: t('claudelink.unlinked'), description, onUndone: () => void load().then(emitChange) })
    emitChange()
  } catch (error) {
    link.value = before
    if (refusedForGood(error)) return
    toast({ variant: 'error', title: t('claudelink.saveFailed'), description: t('claudelink.saveFailedText'), action: { label: t('actions.retry'), onAction: () => void unlink() } })
  }
}

/** 403 / 404: the right or the subject is gone — retrying cannot help; show the state as it is now. */
function refusedForGood(error: unknown): boolean {
  if (!(error instanceof HttpError && (error.status === 403 || error.status === 404))) return false
  void load().then(emitChange)
  toast({ variant: 'error', title: t('claudelink.saveFailed'), description: t('claudelink.refused') })
  return true
}

function openMenu(event: MouseEvent): void {
  const target = event.currentTarget as HTMLElement
  const box = target.getBoundingClientRect()
  const items: ContextMenuItem[] = [
    { key: 'open', label: t('claudelink.menu.open'), icon: 'external', testid: 'claude-link-open' },
    { key: 'copy', label: t('claudelink.menu.copy'), icon: 'copy', testid: 'claude-link-copy-menu' },
    { key: 'edit', label: t('claudelink.menu.edit'), icon: 'edit', testid: 'claude-link-edit' },
    { key: 'unlink', label: t('claudelink.menu.unlink'), icon: 'trash', danger: true, divider: true, testid: 'claude-link-unlink' },
  ]
  menu.openAt(box.left, box.bottom + 4, items, (item) => {
    if (item.key === 'open' && href.value) window.open(href.value, '_blank', 'noopener,noreferrer')
    else if (item.key === 'copy') void copyBacklink()
    else if (item.key === 'edit') openDialog()
    else if (item.key === 'unlink') void unlink()
  }, target, { label: t('claudelink.actions') })
}

watch(() => [props.slug, props.subjectType, props.subjectId], () => {
  link.value = null
  canEdit.value = false
  dialog.value = null
  void load()
})

onMounted(async () => {
  await Promise.all([loadNamespace('claudelink').catch(() => undefined), load()])
  ready.value = true
})

defineExpose({ openDialog, canLink: computed(() => ready.value && canEdit.value && !link.value) })
</script>

<template>
  <span v-if="ready && loadError" class="cpl cpl__error" :data-variant="variant" role="status" data-testid="claude-link-error">
    <VtIcon name="alert" :size="12" />{{ t('claudelink.loadFailed') }}
    <VtButton variant="ghost" size="sm" data-testid="claude-link-reload" @click="load">{{ t('actions.retry') }}</VtButton>
  </span>
  <span v-else-if="ready && (link || (canEdit && variant === 'panel'))" class="cpl" :data-variant="variant" data-testid="claude-link">
    <template v-if="link && href">
      <button v-if="canEdit" ref="chip" type="button" class="cpl__chip" aria-haspopup="menu" :title="chipText" data-testid="claude-link-chip" @click="openMenu">
        <VtIcon name="sparkle" :size="12" class="cpl__sparkle" /><span class="cpl__text">{{ chipParts[0] }}<bdi v-if="chipParts[1]">{{ chipParts[1] }}</bdi>{{ chipParts[2] }}</span><VtIcon name="external" :size="12" class="cpl__ext" />
      </button>
      <a v-else class="cpl__chip" :href="href" target="_blank" rel="noopener noreferrer" :title="variant === 'header' ? t('claudelink.readOnly') : chipText" data-testid="claude-link-chip">
        <VtIcon name="sparkle" :size="12" class="cpl__sparkle" /><span class="cpl__text">{{ chipParts[0] }}<bdi v-if="chipParts[1]">{{ chipParts[1] }}</bdi>{{ chipParts[2] }}</span><VtIcon name="external" :size="12" class="cpl__ext" />
      </a>
      <span v-if="!canEdit && variant === 'panel'" class="cpl__lock" data-testid="claude-link-readonly"><VtIcon name="lock" :size="12" />{{ t('claudelink.readOnly') }}</span>
    </template>
    <VtButton v-else-if="!link && canEdit" variant="ghost" size="sm" icon="sparkle" data-testid="claude-link-add" @click="openDialog">{{ t('claudelink.link') }}</VtButton>
  </span>
  <LinkDialog
    v-if="dialog"
    :initial-url="dialog.url"
    :initial-label="dialog.label"
    :server-error="dialog.error"
    @submit="save"
    @copy="copyBacklink"
    @close="dialog = null"
  />
</template>

<style scoped>
.cpl {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  max-width: 100%;
}
/* In the title row the chip yields to the project's name; the whole text is its tooltip. */
.cpl[data-variant='header'] {
  flex: 0 1 auto;
  max-width: calc(var(--vt-space-8) * 6);
}
.cpl__chip {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
  padding: calc(var(--vt-space-1) + var(--vt-space-1) / 4) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.cpl__chip:hover {
  background: var(--vt-surface-hover);
}
.cpl__chip:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.cpl__text {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.cpl__sparkle {
  flex: none;
  color: var(--vt-app-task);
}
.cpl__ext {
  flex: none;
  color: var(--vt-text-secondary);
}
.cpl__error {
  gap: calc(var(--vt-space-1) * 1.5);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cpl__lock {
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
