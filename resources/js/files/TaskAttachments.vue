<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { VtIcon, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { filesApi, putWithProgress, type TaskFile } from './api'

/**
 * Attachments of a task (spec 9, Figma 115:4229): drop files on it or pick them; each shows its
 * progress, then whether it was scanned. Downloads are always attachments; a preview only for a
 * clean image. Nothing is silent: a refused or failed upload says why and disappears.
 */
const props = defineProps<{ slug: string; taskId: string; canAttach: boolean; locale: string }>()
const emit = defineEmits<{ changed: [count: number] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => filesApi(props.slug))

const files = ref<TaskFile[]>([])
const previews = ref<Record<string, string>>({})
const uploading = ref<{ key: string; name: string; share: number }[]>([])
const dragging = ref(false)

async function load(): Promise<void> {
  try {
    const answer = await api.value.list(props.taskId)
    files.value = Array.isArray(answer?.data) ? answer.data : []
    emit('changed', files.value.length)
    for (const f of files.value.filter((x) => x.can.preview && !previews.value[x.id])) {
      api.value.preview(f.id).then(({ url }) => (previews.value = { ...previews.value, [f.id]: url })).catch(() => {})
    }
  } catch {
    toast({ variant: 'error', title: t('files.toast.loadFailed') })
  }
}
onMounted(load)
watch(() => props.taskId, load)

const size = (bytes: number) =>
  new Intl.NumberFormat(props.locale, { style: 'unit', unit: bytes >= 1048576 ? 'megabyte' : 'kilobyte', maximumFractionDigits: 1 }).format(bytes >= 1048576 ? bytes / 1048576 : Math.max(1, bytes / 1024))

function reason(error: unknown): string {
  if (error instanceof HttpError && ['file_too_large', 'storage_quota_exceeded', 'file_type_blocked', 'files_unavailable'].includes(error.code ?? '')) return t(`files.refused.${error.code}`)
  return t('files.toast.uploadFailed')
}

async function upload(list: FileList | File[]): Promise<void> {
  for (const file of Array.from(list)) {
    const row = { key: `${Date.now()}-${file.name}`, name: file.name, share: 0 }
    uploading.value = [...uploading.value, row]
    try {
      const started = await api.value.start(props.taskId, { name: file.name, mime: file.type || 'application/octet-stream', bytes: file.size })
      await putWithProgress(started.upload, file, (share) => {
        row.share = share
        uploading.value = [...uploading.value]
      })
      await api.value.complete(started.data.id)
      toast({ variant: 'success', title: t('files.toast.attached', { name: file.name }) })
    } catch (error) {
      toast({ variant: 'error', title: t('files.toast.notAttached', { name: file.name }), description: reason(error) })
    } finally {
      uploading.value = uploading.value.filter((x) => x.key !== row.key)
    }
  }
  await load()
}

function onPick(event: Event) {
  const input = event.target as HTMLInputElement
  if (input.files?.length) void upload(input.files)
  input.value = ''
}
function onDrop(event: DragEvent) {
  dragging.value = false
  if (props.canAttach && event.dataTransfer?.files.length) void upload(event.dataTransfer.files)
}

async function download(file: TaskFile): Promise<void> {
  try {
    const { url } = await api.value.download(file.id)
    window.location.assign(url) // an attachment: the page stays where it is
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'file_infected' ? t('files.infected') : t('files.toast.downloadFailed') })
  }
}

async function remove(file: TaskFile): Promise<void> {
  const before = files.value
  files.value = files.value.filter((x) => x.id !== file.id)
  try {
    const { undo_token } = await api.value.remove(file.id)
    undo.offer({ token: undo_token, title: t('files.toast.removed', { name: file.name }), onUndone: () => void load() })
    emit('changed', files.value.length)
  } catch {
    files.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const iconOf = (f: TaskFile): string => (f.mime.startsWith('image/') ? 'image' : f.mime === 'application/pdf' ? 'file' : 'paperclip')
defineExpose({ reload: load })
</script>

<template>
  <section
    class="att"
    :class="{ 'is-dragging': dragging }"
    :aria-label="t('files.label')"
    @dragover.prevent="canAttach && (dragging = true)"
    @dragleave="dragging = false"
    @drop.prevent="onDrop"
  >
    <header class="att__head">
      <h3 class="att__title">{{ t('files.title', { count: files.length }) }}</h3>
      <label v-if="canAttach" class="att__add">
        <VtIcon name="paperclip" :size="14" /><span>{{ t('files.add') }}</span>
        <input type="file" multiple class="sr" @change="onPick" />
      </label>
    </header>
    <p v-if="dragging" class="att__drop">{{ t('files.dropHere') }}</p>
    <ul class="att__list">
      <li v-for="u in uploading" :key="u.key" class="file is-uploading">
        <VtIcon name="upload" :size="16" />
        <span class="file__name">{{ u.name }}</span>
        <progress class="file__bar" max="1" :value="u.share" :aria-label="t('files.uploading', { name: u.name })" />
      </li>
      <li v-for="f in files" :key="f.id" class="file" :data-status="f.scan_status">
        <img v-if="previews[f.id]" :src="previews[f.id]" class="file__thumb" alt="" />
        <VtIcon v-else :name="(iconOf(f) as 'file')" :size="16" />
        <span class="file__main">
          <button v-if="f.can.download" type="button" class="file__name file__link" @click="download(f)">{{ f.name }}</button>
          <span v-else class="file__name">{{ f.name }}</span>
          <span class="file__meta">{{ t('files.meta', { size: size(f.bytes), name: f.uploaded_by.name }) }}</span>
        </span>
        <span v-if="f.scan_status !== 'clean'" class="file__badge" :data-status="f.scan_status">{{ t(`files.status.${f.scan_status}`) }}</span>
        <button v-if="f.can.remove" type="button" class="icon" :aria-label="t('files.remove', { name: f.name })" @click="remove(f)"><VtIcon name="trash" :size="14" /></button>
      </li>
    </ul>
    <p v-if="!files.length && !uploading.length" class="att__empty">{{ t(canAttach ? 'files.emptyCanAttach' : 'files.empty') }}</p>
  </section>
</template>

<style scoped>
.att {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2);
  border: 1px dashed transparent;
  border-radius: var(--vt-radius-md);
}
.att.is-dragging {
  border-color: var(--vt-accent-line);
  background: var(--vt-surface-hover);
}
.att__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.att__title {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-overline-size);
  text-transform: uppercase;
}
.att__add {
  display: inline-flex;
  gap: var(--vt-space-1);
  align-items: center;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.att__add:focus-within {
  outline: 2px solid var(--vt-accent);
}
.att__drop,
.att__empty {
  margin: 0;
  color: var(--vt-text-secondary);
}
.att__list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.file {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto auto;
  gap: var(--vt-space-2);
  align-items: center;
}
.file.is-uploading {
  grid-template-columns: auto minmax(0, 1fr) minmax(0, 1fr);
}
.file__thumb {
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  object-fit: cover;
}
.file__main {
  display: grid;
  min-width: 0;
}
.file__name {
  overflow: hidden;
  color: var(--vt-text-primary);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.file__link {
  all: unset;
  overflow: hidden;
  color: var(--vt-text-primary);
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
.file__link:hover,
.file__link:focus-visible {
  text-decoration: underline;
}
.file__meta {
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
.file__bar {
  width: 100%;
  accent-color: var(--vt-accent);
}
.file__badge {
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
.file__badge[data-status='unscanned'] {
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
}
.file__badge[data-status='infected'] {
  background: var(--vt-status-danger-soft);
  color: var(--vt-status-danger);
}
.icon {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  cursor: pointer;
}
.icon:hover,
.icon:focus-visible {
  background: var(--vt-surface-hover);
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
