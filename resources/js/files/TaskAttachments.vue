<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, ref, watch } from 'vue'
import { VtButton, VtIcon, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { filesApi, putWithProgress, UploadError, type TaskFile } from './api'
import type { DriveLink, DriveMeta } from './drive/api'

// M6.6 E4: proofing — the lightbox with pins on a clean image, in its own chunk.
const ProofingLightbox = defineAsyncComponent(() => import('./ProofingLightbox.vue'))
// M6.8 G1: Google Drive links and the picker, in their own chunk.
const DriveLinks = defineAsyncComponent(() => import('./DriveLinks.vue'))

/**
 * Attachments of a task (spec 9, Figma 115:4229; M6.0 B10 states, 134:15581): (1) ready — an empty
 * task offers the drop zone; (2) uploading — progress per file, × cancels, then the scan badge until
 * ventSec says clean; (3) storage not set up — said plainly, Attach off, a drop explains; (4) failed —
 * the row stays in error with the reason and Retry, plus a danger toast with Retry. Never silent.
 * Downloads are always attachments; a preview only for a clean image.
 */
const props = defineProps<{
  slug: string
  taskId: string
  canAttach: boolean
  locale: string
  /** M6.2 T7: the task's cover file, and whether this person may change it (an editor). */
  coverFileId?: string | null
  canSetCover?: boolean
  timeZone?: string
}>()
const emit = defineEmits<{ changed: [count: number]; cover: [fileId: string | null]; proofed: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => filesApi(props.slug))

const files = ref<TaskFile[]>([])
const previews = ref<Record<string, string>>({})
const uploading = ref<{ key: string; name: string; loaded: number; total: number; abort: AbortController }[]>([])
const failed = ref<{ key: string; file: File; reason: string }[]>([])
const dragging = ref(false)
/** B10: false while this box has no (complete) file store — known from the list before anyone tries. */
const available = ref(true)
const picker = ref<HTMLInputElement>()
const canUpload = computed(() => props.canAttach && available.value)
/** M6.6 E4: images that take pins — clean, with a preview (rule 9). */
const proofable = (f: TaskFile) => f.can.preview && f.mime.startsWith('image/')
const images = computed(() => files.value.filter(proofable))
const proofing = ref<string | null>(null)
/** M6.8 G1: the task's Drive links, and whether "Link from Google Drive" is offered (dev note 1). */
const driveLinks = ref<DriveLink[]>([])
const drive = ref<DriveMeta>({ enabled: false, available: false, connected: false })
const drivePane = ref<{ attachMenu: (event: MouseEvent, upload: () => void) => void } | null>(null)
const driveShown = computed(() => driveLinks.value.length > 0 || (props.canAttach && drive.value.enabled))
const backFromGoogle = () => /[?&]drive(_error)?=/.test(window.location.search)

async function load(): Promise<void> {
  try {
    const answer = await api.value.list(props.taskId)
    files.value = Array.isArray(answer?.data) ? answer.data : []
    available.value = answer?.meta?.uploads_available !== false
    driveLinks.value = Array.isArray(answer?.drive_links) ? answer.drive_links : []
    if (answer?.meta?.drive) drive.value = answer.meta.drive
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
const percent = (share: number) => new Intl.NumberFormat(props.locale, { style: 'percent', maximumFractionDigits: 0 }).format(share)

function reason(error: unknown): string {
  if (error instanceof HttpError && ['file_too_large', 'storage_quota_exceeded', 'file_type_blocked', 'files_unavailable'].includes(error.code ?? '')) return t(`files.refused.${error.code}`)
  if (error instanceof UploadError && error.kind === 'network') return t('files.failed.network')
  return t('files.toast.uploadFailed')
}

function notAvailable() {
  toast({ variant: 'warning', title: t('files.unavailable.title'), description: t('files.unavailable.body') })
}

async function uploadOne(file: File): Promise<void> {
  const row = { key: `${Date.now()}-${Math.random().toString(36).slice(2)}-${file.name}`, name: file.name, loaded: 0, total: file.size, abort: new AbortController() }
  uploading.value = [...uploading.value, row]
  try {
    const started = await api.value.start(props.taskId, { name: file.name, mime: file.type || 'application/octet-stream', bytes: file.size })
    await putWithProgress(started.upload, file, (loaded, total) => {
      Object.assign(row, { loaded, total })
      uploading.value = [...uploading.value]
    }, row.abort.signal)
    await api.value.complete(started.data.id)
    toast({ variant: 'success', title: t('files.toast.attached', { name: file.name }) })
  } catch (error) {
    if (error instanceof UploadError && error.kind === 'aborted') return // cancelled with ×: nothing to say
    if (error instanceof HttpError && error.code === 'files_unavailable') available.value = false
    const why = reason(error)
    const key = row.key
    failed.value = [...failed.value, { key, file, reason: why }]
    toast({ variant: 'error', title: t('files.toast.notAttached', { name: file.name }), description: why, action: { label: t('files.retry'), onAction: () => retry(key) } })
  } finally {
    uploading.value = uploading.value.filter((x) => x.key !== row.key)
  }
}

async function upload(list: FileList | File[]): Promise<void> {
  if (!available.value) return notAvailable()
  for (const file of Array.from(list)) await uploadOne(file)
  await load()
}

function retry(key: string) {
  const row = failed.value.find((x) => x.key === key)
  if (!row) return
  failed.value = failed.value.filter((x) => x.key !== key)
  void upload([row.file])
}
const dismiss = (key: string) => (failed.value = failed.value.filter((x) => x.key !== key))

function onPick(event: Event) {
  const input = event.target as HTMLInputElement
  if (input.files?.length) void upload(input.files)
  input.value = ''
}
function onDrop(event: DragEvent) {
  dragging.value = false
  if (!props.canAttach || !event.dataTransfer?.files.length) return
  if (!available.value) return notAvailable()
  void upload(event.dataTransfer.files)
}
const browse = () => picker.value?.click()

/** "Attach files ▾" (Figma 146:25467): the menu lives with the Drive links (their chunk). */
const fromComputer = () => (available.value ? browse() : notAvailable())
const attach = (event: MouseEvent) => (drive.value.enabled && drivePane.value ? drivePane.value.attachMenu(event, fromComputer) : fromComputer())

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
      <template v-if="canAttach">
        <VtButton
          variant="secondary"
          size="sm"
          icon="paperclip"
          data-testid="attach-files"
          :aria-disabled="available || drive.enabled ? undefined : 'true'"
          :title="available ? undefined : t('files.unavailable.body')"
          :class="{ 'is-off': !available && !drive.enabled }"
          :aria-haspopup="drive.enabled ? 'menu' : undefined"
          @click="attach"
        >{{ t('files.add') }}<VtIcon v-if="drive.enabled" name="chevron-down" :size="14" /></VtButton>
        <input v-if="available" ref="picker" type="file" multiple class="sr" tabindex="-1" aria-hidden="true" @change="onPick" />
      </template>
    </header>

    <!-- State 3: no (complete) file store on this server. -->
    <div v-if="canAttach && !available" class="att__off" role="status">
      <VtIcon name="alert" :size="16" />
      <p class="att__off-text"><strong>{{ t('files.unavailable.title') }}</strong> {{ t('files.unavailable.body') }}</p>
    </div>

    <p v-if="dragging && canUpload" class="att__drop">{{ t('files.dropHere') }}</p>
    <ul class="att__list">
      <li v-for="u in uploading" :key="u.key" class="file is-uploading">
        <VtIcon name="image" :size="16" />
        <span class="file__main">
          <span class="file__name">{{ u.name }}</span>
          <progress class="file__bar" :max="u.total || 1" :value="u.loaded" :aria-label="t('files.uploading', { name: u.name })" />
          <span class="file__meta">{{ t('files.progress', { done: size(u.loaded), total: size(u.total), percent: percent(u.total ? u.loaded / u.total : 0) }) }}</span>
        </span>
        <button type="button" class="icon" :aria-label="t('files.cancel', { name: u.name })" @click="u.abort.abort()"><VtIcon name="x" :size="14" /></button>
      </li>
      <li v-for="f in failed" :key="f.key" class="file is-failed" role="alert">
        <VtIcon name="image" :size="16" />
        <span class="file__main">
          <span class="file__name">{{ f.file.name }}</span>
          <span class="file__error">{{ f.reason }}</span>
        </span>
        <VtButton variant="secondary" size="sm" icon="refresh" data-testid="upload-retry" @click="retry(f.key)">{{ t('files.retry') }}</VtButton>
        <button type="button" class="icon" :aria-label="t('files.dismiss', { name: f.file.name })" @click="dismiss(f.key)"><VtIcon name="x" :size="14" /></button>
      </li>
      <li v-for="f in files" :key="f.id" class="file" :data-status="f.scan_status">
        <button v-if="previews[f.id] && proofable(f)" type="button" class="file__thumbbtn" :aria-label="t('proof.open')" :data-testid="`proof-open-${f.id}`" @click="proofing = f.id"><img :src="previews[f.id]" class="file__thumb" alt="" /></button>
        <img v-else-if="previews[f.id]" :src="previews[f.id]" class="file__thumb" alt="" />
        <VtIcon v-else :name="(iconOf(f) as 'file')" :size="16" />
        <span class="file__main">
          <button v-if="f.can.download" type="button" class="file__name file__link" @click="download(f)">{{ f.name }}</button>
          <span v-else class="file__name">{{ f.name }}</span>
          <span class="file__meta">{{ t('files.meta', { size: size(f.bytes), name: f.uploaded_by.name }) }}</span>
          <span v-if="f.origin === 'form' && f.scan_status !== 'clean'" class="file__meta" data-testid="file-from-form">{{ t('forms.fromForm') }}</span>
        </span>
        <button v-if="proofable(f)" type="button" class="icon" :aria-label="t('proof.open')" :title="t('proof.open')" @click="proofing = f.id"><VtIcon name="message" :size="14" /></button>
        <span v-if="f.scan_status !== 'clean'" class="file__badge" :data-status="f.scan_status">{{ t(`files.status.${f.scan_status}`) }}</span>
        <span v-if="coverFileId === f.id" class="file__badge" data-status="cover">{{ t('tasklevel.cover.badge') }}</span>
        <!-- T7 / rule 9: only a clean image with a thumbnail can be the cover. -->
        <button
          v-if="canSetCover && f.can.preview && f.mime.startsWith('image/')"
          type="button"
          class="icon"
          :data-testid="coverFileId === f.id ? 'cover-remove' : 'cover-set'"
          :aria-label="t(coverFileId === f.id ? 'tasklevel.cover.remove' : 'tasklevel.cover.set', { name: f.name })"
          :title="t(coverFileId === f.id ? 'tasklevel.cover.remove' : 'tasklevel.cover.set', { name: f.name })"
          @click="emit('cover', coverFileId === f.id ? null : f.id)"
        ><VtIcon :name="coverFileId === f.id ? 'eye-off' : 'image'" :size="14" /></button>
        <button v-if="f.can.remove" type="button" class="icon" :aria-label="t('files.remove', { name: f.name })" @click="remove(f)"><VtIcon name="trash" :size="14" /></button>
      </li>
    </ul>

    <DriveLinks v-if="driveShown || backFromGoogle()" ref="drivePane" :slug="slug" :task-id="taskId" :links="driveLinks" :meta="drive" :locale="locale" @changed="load" />

    <!-- State 1: nothing attached yet — the drop zone (or a plain line for those who cannot attach). -->
    <button v-if="canUpload && !files.length && !driveLinks.length && !uploading.length && !failed.length" type="button" class="att__zone" @click="browse">
      <VtIcon name="upload" :size="16" />
      <span class="att__zone-title">{{ t('files.zone.title') }}</span>
      <span class="att__zone-hint">{{ t('files.zone.hint') }}</span>
    </button>
    <p v-else-if="!canAttach && !files.length && !driveLinks.length" class="att__empty">{{ t('files.empty') }}</p>
    <ProofingLightbox v-if="proofing" :slug="slug" :files="images" :previews="previews" :start-id="proofing" :locale="locale" :time-zone="timeZone" @close="proofing = null; emit('proofed')" />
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
.att__off {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-status-warning);
  border-radius: var(--vt-radius-md);
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
}
.att__off-text {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.att__off-text strong {
  color: var(--vt-text-primary);
  font-weight: var(--vt-weight-medium);
}
.att :deep(.is-off) {
  opacity: 0.5;
  cursor: not-allowed;
}
.att__zone {
  all: unset;
  box-sizing: border-box;
  display: grid;
  justify-items: center;
  gap: var(--vt-space-1);
  padding: var(--vt-space-5) var(--vt-space-4);
  border: 1px dashed var(--vt-border-strong);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  text-align: center;
  cursor: pointer;
}
.att__zone:hover,
.att__zone:focus-visible {
  border-color: var(--vt-accent-line);
  background: var(--vt-surface-hover);
}
.att__zone-title {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.att__zone-hint {
  font: var(--vt-type-caption);
}
.file.is-failed {
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-status-danger);
  border-radius: var(--vt-radius-md);
}
.file__error {
  color: var(--vt-status-danger);
  font-size: var(--vt-type-caption-size);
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
  grid-template-columns: auto minmax(0, 1fr) auto;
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
.file__badge[data-status='cover'] {
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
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
.file__thumbbtn {
  display: inline-flex;
  flex: none;
  padding: 0;
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  cursor: zoom-in;
}
</style>
