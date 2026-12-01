<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { VtIcon, useToast, type VtIconName } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { useContextMenu } from '@/composables/useContextMenu'
import { driveApi, driveType, safeDriveHref, type DriveLink, type DriveMeta } from './drive/api'

/**
 * M6.8 G1 (spec 23.8, Figma 146:24601 + dev notes 1–2): Google Drive files and folders linked to a
 * task — in its own chunk (the task panel loads it lazily). Each row opens the item on Google's site
 * in a new tab with the viewer's own Google permissions; ventTask never downloads or proxies content.
 * Icons are local glyphs (no remote image). Remove is optimistic with an Undo (rule 4, 6). With Drive
 * turned off for the workspace (M6.10, Figma 161:26568 + dev note 3) a row degrades to a plain link:
 * the address itself, "Plain link · preview unavailable", a link glyph and the external icon — no
 * name, no preview, no menu; turning Drive back on restores the chip.
 *
 * pick(): the official Google Picker. The first time, the person is sent to Google to connect their
 * account (drive.file only) and comes back here (?drive=connected), and the picker opens on its own.
 */
const props = defineProps<{ slug: string; taskId: string; links: DriveLink[]; meta: DriveMeta; locale: string }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const menu = useContextMenu()
const api = driveApi(props.slug)

const ready = ref(false)
const rows = ref<DriveLink[]>([...props.links])
watch(() => props.links, (next) => (rows.value = [...next]))
const busy = ref(false)

function errorText(error: unknown, fallback: string): string {
  const code = error instanceof HttpError ? (error.code ?? '') : ''
  return code.startsWith('drive_') ? t(`integrations.drive.error.${code}`) : t(`integrations.drive.error.${fallback}`)
}

const here = () => window.location.pathname + window.location.search

async function pick(): Promise<void> {
  await loadNamespace('integrations').catch(() => undefined)
  if (!props.meta.available) {
    toast({ variant: 'warning', title: t('integrations.drive.error.drive_unavailable') })
    return
  }
  if (busy.value) return
  busy.value = true
  try {
    let grant
    try {
      grant = (await api.picker()).data
    } catch (error) {
      if (error instanceof HttpError && error.code === 'drive_not_connected') {
        window.location.assign(api.connectUrl(here())) // to Google and back (dev note 1)
        return
      }
      toast({ variant: 'error', title: errorText(error, 'pickerFailed') })
      return
    }
    let ids: string[]
    try {
      const { pickFromDrive } = await import('./drive/picker')
      ids = await pickFromDrive(grant, props.locale)
    } catch {
      toast({ variant: 'error', title: t('integrations.drive.error.pickerFailed') })
      return
    }
    if (ids.length === 0) return
    try {
      rows.value = (await api.link(props.taskId, ids)).data
      toast({ variant: 'success', title: t('integrations.drive.linked', { count: ids.length }) })
      emit('changed')
    } catch (error) {
      toast({ variant: 'error', title: errorText(error, 'linkFailed') })
    }
  } finally {
    busy.value = false
  }
}

async function remove(link: DriveLink): Promise<void> {
  const before = rows.value
  rows.value = rows.value.filter((x) => x.id !== link.id)
  try {
    const { undo_token } = await api.remove(link.id)
    undo.offer({ token: undo_token, title: t('integrations.drive.removed', { name: link.name }), onUndone: () => emit('changed') })
    emit('changed')
  } catch {
    rows.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

function openMenu(event: MouseEvent, link: DriveLink) {
  const box = (event.currentTarget as HTMLElement).getBoundingClientRect()
  menu.openAt(box.right, box.bottom + 4, [{ key: 'remove', label: t('integrations.drive.remove'), icon: 'trash', danger: true, testid: 'drive-remove' }], () => void remove(link), event.currentTarget as HTMLElement, {
    align: 'end',
    label: t('integrations.drive.actions', { name: link.name }),
  })
}

const glyph = (l: DriveLink): VtIconName => (!props.meta.enabled ? 'link' : l.kind === 'folder' ? 'folder' : driveType(l.mime) === 'image' ? 'image' : 'file')
/** The plain link's text: host and path, without the scheme, cut short (161:26568). */
function plainText(l: DriveLink): string {
  const href = safeDriveHref(l.web_view_link)
  if (!href) return l.web_view_link
  const u = new URL(href)
  const text = `${u.host}${u.pathname}`
  return text.length > 36 ? `${text.slice(0, 35)}…` : text
}
function meta(l: DriveLink): string {
  if (!props.meta.enabled) return t('integrations.drive.plain')
  if (l.kind === 'folder') return t('integrations.drive.folder', { name: l.linked_by.name })
  return t('integrations.drive.file', { type: t(`integrations.drive.type.${driveType(l.mime)}`), name: l.linked_by.name })
}

/** Back from Google: say how it went once, drop the marker from the URL, and open the picker if connected. */
function returnedFromGoogle(): void {
  const url = new URL(window.location.href)
  const outcome = url.searchParams.get('drive')
  const failure = url.searchParams.get('drive_error')
  if (!outcome && !failure) return
  url.searchParams.delete('drive')
  url.searchParams.delete('drive_error')
  window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash)
  if (failure) toast({ variant: 'error', title: failure.startsWith('drive_') ? t(`integrations.drive.error.${failure}`) : t('integrations.drive.error.pickerFailed') })
  else if (outcome === 'cancelled') toast({ variant: 'info', title: t('integrations.google.cancelled') })
  else if (outcome === 'connected') {
    toast({ variant: 'success', title: t('integrations.google.connectedToast') })
    void pick()
  }
}

onMounted(async () => {
  await loadNamespace('integrations').catch(() => undefined)
  ready.value = true
  returnedFromGoogle()
})
/** "Attach files ▾" (Figma 146:25467, dev note 1): from the computer, or a link from Google Drive. */
function attachMenu(event: MouseEvent, upload: () => void) {
  const box = (event.currentTarget as HTMLElement).getBoundingClientRect()
  menu.openAt(box.right, box.bottom + 4, [
    { key: 'upload', label: t('integrations.drive.menu.upload'), icon: 'paperclip', testid: 'attach-upload' },
    { key: 'drive', label: t('integrations.drive.menu.drive'), icon: 'drive', testid: 'attach-drive' },
  ], (item) => (item.key === 'drive' ? void pick() : upload()), event.currentTarget as HTMLElement, { align: 'end', label: t('integrations.drive.menu.label') })
}
defineExpose({ pick, attachMenu })
</script>

<template>
  <ul v-if="ready && rows.length" class="dl" :aria-label="t('integrations.drive.listLabel')" data-testid="drive-links">
    <li v-for="l in rows" :key="l.id" class="dl__row" :data-kind="l.kind" data-testid="drive-link">
      <span class="dl__icon" aria-hidden="true"><VtIcon :name="glyph(l)" :size="16" /></span>
      <span class="dl__text">
        <a v-if="safeDriveHref(l.web_view_link)" :href="safeDriveHref(l.web_view_link) ?? undefined" target="_blank" rel="noopener noreferrer" class="dl__name" :aria-label="props.meta.enabled ? t('integrations.drive.open', { name: l.name }) : t('integrations.drive.openPlain')">{{ props.meta.enabled ? l.name : plainText(l) }}</a>
        <span v-else class="dl__name">{{ props.meta.enabled ? l.name : plainText(l) }}</span>
        <span class="dl__meta">{{ meta(l) }}</span>
      </span>
      <a v-if="safeDriveHref(l.web_view_link)" :href="safeDriveHref(l.web_view_link) ?? undefined" target="_blank" rel="noopener noreferrer" class="dl__act" tabindex="-1" aria-hidden="true"><VtIcon name="external" :size="14" /></a>
      <button v-if="l.can.remove && props.meta.enabled" type="button" class="dl__act" :aria-label="t('integrations.drive.actions', { name: l.name })" data-testid="drive-link-menu" @click="openMenu($event, l)"><VtIcon name="more" :size="14" /></button>
    </li>
  </ul>
</template>

<style scoped>
.dl {
  display: grid;
  gap: calc(var(--vt-space-1) * 1.5);
  margin: 0;
  padding: 0;
  list-style: none;
}
.dl__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.dl__icon {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: calc(var(--vt-space-8) + var(--vt-space-1));
  height: calc(var(--vt-space-8) + var(--vt-space-1));
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
}
.dl__text {
  display: grid;
  flex: 1 1 auto;
  gap: calc(var(--vt-space-1) / 2);
  min-width: 0;
}
.dl__name {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
  text-overflow: ellipsis;
  white-space: nowrap;
}
a.dl__name:hover,
a.dl__name:focus-visible {
  text-decoration: underline;
}
.dl__meta {
  overflow: hidden;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.dl__act {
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
.dl__act:hover,
.dl__act:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.dl__act:focus-visible {
  outline: 2px solid var(--vt-accent);
}
</style>
