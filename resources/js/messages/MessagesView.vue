<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { VtAvatar, VtButton, VtIcon, VtPopover, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { filesApi, putWithProgress, UploadError } from '@/files/api'
import FileChip from './FileChip.vue'
import { useUndo } from '@/composables/useUndo'
import { hasContent, type RichDoc } from '@/richtext/types'
import type { MentionCandidate } from '@/richtext/MentionList.vue'
import PostCard from './PostCard.vue'
import { POST_EMOJI, POST_MAX_BYTES, POST_MAX_FILES, messagesApi, type Feed, type FeedItem, type PostItem } from './api'

const RichTextEditor = defineAsyncComponent(() => import('@/richtext/RichTextEditor.vue'))

/**
 * M6.6 E1 — the project's Messages tab (spec 23.6, Figma 144:23287 + dev notes): the composer
 * ("@ to mention, # to link a task"), then the feed — the latest status update and the pinned posts
 * on top, the rest newest first — and "About messages" with the followers. Its own chunk.
 * `?post=<id>` (an Inbox line) scrolls to that post and marks it.
 * M6.10 (Figma 157:26206, 157:26224 + dev notes 2, 3): the empty feed with "Write first message";
 * the composer's paperclip and emoji, the picked files as chips (at most 10, 50 MB each). The post
 * goes out first, then its files upload to it through the Files module (presigned PUT, scan) with
 * their progress on the new post's chips; a file that fails says so there and in a toast.
 */
const props = defineProps<{
  slug: string
  projectId: string
  me: string
  people: MentionCandidate[]
  locale: string
  timeZone?: string
}>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => messagesApi(props.slug))

const feed = ref<Feed | null>(null)
const loading = ref(false)
const failed = ref(false)
const highlight = ref<string | null>(null)

/** A file still being scanned: look again a little later (a few times), so its chip opens once clean. */
let rescan: ReturnType<typeof setTimeout> | undefined
let rescans = 0
function watchScans(): void {
  clearTimeout(rescan)
  const pending = feed.value?.data.some((i) => i.type === 'post' && (i as PostItem).files?.some((f) => f.scan_status === 'pending'))
  if (!pending || rescans >= 10) return
  rescans++
  rescan = setTimeout(() => void load(), 3000)
}
onBeforeUnmount(() => clearTimeout(rescan))

async function load(): Promise<void> {
  loading.value = true
  try {
    const answer = await api.value.feed(props.projectId)
    feed.value = { data: answer.data ?? [], meta: answer.meta }
    failed.value = false
    watchScans()
  } catch {
    failed.value = true
    toast({ variant: 'error', title: t('messages.toast.loadFailed') })
  } finally {
    loading.value = false
  }
}
watch(() => props.projectId, () => void load())
onMounted(async () => {
  await load()
  const wanted = new URLSearchParams(window.location.search).get('post')
  if (wanted && /^[0-9A-HJKMNP-TV-Z]{26}$/.test(wanted)) {
    highlight.value = wanted
    await nextTick()
    document.querySelector(`[data-post="${wanted}"]`)?.scrollIntoView({ block: 'center' })
  }
})

async function loadOlder(): Promise<void> {
  const cursor = feed.value?.meta.next_cursor
  if (!cursor || !feed.value) return
  try {
    const page = await api.value.feed(props.projectId, cursor)
    feed.value.data = [...feed.value.data, ...page.data]
    feed.value.meta.next_cursor = page.meta.next_cursor
  } catch {
    toast({ variant: 'error', title: t('messages.toast.loadFailed') })
  }
}

const stamp = (iso: string) =>
  new Intl.DateTimeFormat(props.locale, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: props.timeZone }).format(new Date(iso))
const when = (iso: string) => t('collab.at', { time: stamp(iso) })

// ---- writing a post -------------------------------------------------------------------------------
const draft = ref<RichDoc | null>(null)
const composer = ref<{ clear: () => void; insertText: (text: string) => void }>()
const picked = ref<File[]>([])
const fileInput = ref<HTMLInputElement>()
type Upload = { key: string; name: string; bytes: number; mime: string; progress: number | null; failed: boolean }
const uploads = ref<Record<string, Upload[]>>({})
const files = computed(() => filesApi(props.slug))

function pick(event: Event): void {
  const input = event.target as HTMLInputElement
  const chosen = Array.from(input.files ?? [])
  input.value = ''
  const tooBig = chosen.filter((f) => f.size > POST_MAX_BYTES)
  if (tooBig.length) toast({ variant: 'error', title: t('msgdocs.files.tooLarge', { name: tooBig[0]!.name }) })
  const room = POST_MAX_FILES - picked.value.length
  const fitting = chosen.filter((f) => f.size <= POST_MAX_BYTES && f.size > 0)
  if (fitting.length > room) toast({ variant: 'error', title: t('msgdocs.files.tooMany', { count: POST_MAX_FILES }) })
  picked.value = [...picked.value, ...fitting.slice(0, Math.max(0, room))]
}
function unpick(i: number): void {
  picked.value = picked.value.filter((_, j) => j !== i)
}

/** The post's files, one after the other: start (presigned), PUT with progress, complete. */
async function uploadAll(postId: string, list: File[]): Promise<void> {
  uploads.value[postId] = list.map((f, i) => ({ key: `${postId}-${i}`, name: f.name, bytes: f.size, mime: f.type || 'application/octet-stream', progress: 0, failed: false }))
  for (const [i, file] of list.entries()) {
    const row = uploads.value[postId]![i]!
    try {
      const started = await api.value.startFile(postId, { name: file.name, mime: row.mime, bytes: file.size })
      await putWithProgress(started.upload, file, (loaded, total) => (row.progress = total ? loaded / total : 0))
      await files.value.complete(started.data.id)
      uploads.value[postId] = uploads.value[postId]!.filter((u) => u !== row)
    } catch (error) {
      row.failed = true
      row.progress = null
      const code = error instanceof HttpError ? error.code ?? '' : ''
      const known = ['file_too_large', 'storage_quota_exceeded', 'file_type_blocked', 'files_unavailable'].includes(code)
      toast({
        variant: 'error',
        title: t('files.toast.notAttached', { name: file.name }),
        description: known ? t(`files.refused.${code}`) : code === 'post_files_limit' ? t('msgdocs.files.tooMany', { count: POST_MAX_FILES }) : error instanceof UploadError && error.kind === 'network' ? t('files.failed.network') : t('files.toast.uploadFailed'),
      })
    }
  }
  rescans = 0
  await load()
  if (!uploads.value[postId]?.some((u) => u.failed)) delete uploads.value[postId]
}
const writing = ref(false)
const sending = ref(false)
const myName = computed(() => props.people.find((p) => p.id === props.me)?.label ?? '')

async function send(current?: RichDoc): Promise<void> {
  const body = current ?? draft.value
  if (!body || !hasContent(body) || sending.value || !feed.value) return
  sending.value = true
  const temp: PostItem = {
    type: 'post', id: `tmp-${Date.now()}`, author: { sub: props.me, name: myName.value }, body, created_at: new Date().toISOString(),
    edited: false, pinned: false, version: 1, reactions: [], replies: [], can: { edit: false, delete: false, pin: false, react: false, reply: false },
  }
  // Shown at once under the pinned items (rule 6).
  const lead = feed.value.data.filter((i) => i.pinned).length
  feed.value.data.splice(lead, 0, temp)
  const attached = picked.value
  composer.value?.clear()
  draft.value = null
  picked.value = []
  try {
    const { data } = await api.value.post(props.projectId, body)
    const at = feed.value.data.findIndex((i) => i.id === temp.id)
    if (at >= 0) feed.value.data.splice(at, 1, data)
    writing.value = false
    if (attached.length) void uploadAll(data.id, attached)
  } catch (error) {
    feed.value.data = feed.value.data.filter((i) => i.id !== temp.id)
    draft.value = body // nothing typed is lost
    picked.value = attached
    toast({ variant: 'error', title: error instanceof HttpError && error.status === 422 ? t('errors.rich_text_invalid') : t('toast.saveFailed') })
  } finally {
    sending.value = false
  }
}

/** Delete: gone at once, Undo for 8 s; a refusal brings it back with an error toast (rules 4, 6). */
async function remove(id: string): Promise<void> {
  if (!feed.value) return
  const before = feed.value.data
  feed.value.data = feed.value.data.filter((i: FeedItem) => i.id !== id)
  try {
    const { undo_token } = await api.value.remove(id)
    undo.offer({ token: undo_token, title: t('messages.toast.deleted'), duration: 10_000, onUndone: () => void load() })
  } catch {
    if (feed.value) feed.value.data = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
</script>

<template>
  <div class="msg" data-testid="messages-view">
    <section class="msg__feed" :aria-label="t('messages.title')">
      <div v-if="feed?.meta.can_post && (writing || feed.data.length > 0)" class="composer" :class="{ 'is-open': writing }" data-testid="post-composer">
        <VtAvatar v-if="!writing" :name="myName" size="sm" alt="" />
        <template v-if="writing">
          <RichTextEditor
            ref="composer"
            v-model="draft"
            class="composer__editor"
            :people="people"
            :workspace="slug"
            :placeholder="t('messages.composer.placeholder')"
            :label="t('messages.composer.label')"
            autofocus
            bare
            @submit="(doc) => send(doc)"
          />
          <div v-if="picked.length" class="composer__files" :aria-label="t('files.label')">
            <FileChip v-for="(f, i) in picked" :key="`${f.name}-${i}`" :name="f.name" :bytes="f.size" :mime="f.type" :locale="locale" can-remove @remove="unpick(i)" />
          </div>
          <div class="composer__bar">
            <input ref="fileInput" type="file" multiple class="sr" tabindex="-1" aria-hidden="true" data-testid="post-file-input" @change="pick" />
            <button type="button" class="composer__icon" :aria-label="t('msgdocs.composer.attach', { count: POST_MAX_FILES })" :title="t('msgdocs.composer.attach', { count: POST_MAX_FILES })" :disabled="picked.length >= POST_MAX_FILES" data-testid="post-attach" @click="fileInput?.click()"><VtIcon name="paperclip" :size="16" /></button>
            <VtPopover :label="t('msgdocs.composer.emoji')" placement="top-start">
              <template #trigger><span class="composer__icon" :title="t('msgdocs.composer.emoji')"><VtIcon name="smile" :size="16" /><span class="sr">{{ t('msgdocs.composer.emoji') }}</span></span></template>
              <div class="composer__emoji">
                <button v-for="e in POST_EMOJI" :key="e" type="button" class="composer__emojibtn" :aria-label="t('msgdocs.composer.insertEmoji', { emoji: e })" @click="composer?.insertText(e)">{{ e }}</button>
              </div>
            </VtPopover>
            <span class="composer__spacer" />
            <VtButton variant="ghost" size="sm" @click="writing = false">{{ t('collab.comment.cancel') }}</VtButton>
            <VtButton size="sm" icon="send" :disabled="sending || !hasContent(draft)" data-testid="post-send" @click="send()">{{ t('messages.composer.send') }}</VtButton>
          </div>
        </template>
        <template v-else>
          <button type="button" class="composer__open" data-testid="post-open" @click="writing = true">{{ t('messages.composer.placeholder') }}</button>
          <VtButton size="sm" icon="send" @click="writing = true">{{ t('messages.composer.send') }}</VtButton>
        </template>
      </div>

      <p v-if="loading && !feed" class="msg__state">{{ t('project.loading') }}</p>
      <div v-else-if="failed && !feed" class="msg__state">
        <span>{{ t('messages.toast.loadFailed') }}</span>
        <VtButton variant="ghost" size="sm" @click="load">{{ t('actions.retry') }}</VtButton>
      </div>
      <div v-else-if="feed && feed.data.length === 0 && !writing" class="empty" data-testid="messages-empty">
        <VtIcon name="megaphone" :size="24" />
        <h2 class="empty__title">{{ t('messages.empty.title') }}</h2>
        <p class="empty__text">{{ t(feed.meta.can_post ? 'msgdocs.empty.messages' : 'messages.empty.readOnly') }}</p>
        <VtButton v-if="feed.meta.can_post" size="sm" icon="plus" data-testid="messages-write-first" @click="writing = true">{{ t('msgdocs.empty.writeFirst') }}</VtButton>
      </div>

      <PostCard
        v-for="item in feed?.data ?? []"
        :key="`${item.type}-${item.id}`"
        :item="item"
        :api="api"
        :slug="slug"
        :me="me"
        :people="people"
        :when="when"
        :highlighted="highlight === item.id"
        :locale="locale"
        :uploads="uploads[item.id]"
        @changed="load"
        @remove="remove"
      />
      <VtButton v-if="feed?.meta.next_cursor" variant="ghost" size="sm" class="msg__older" @click="loadOlder">{{ t('messages.older') }}</VtButton>
    </section>

    <aside class="side" :aria-label="t('messages.about.title')">
      <h2 class="side__title">{{ t('messages.about.title') }}</h2>
      <p class="side__text">{{ t('messages.about.body') }}</p>
      <p v-if="feed" class="side__meta" data-testid="messages-followers">{{ t('messages.about.followers', { count: feed.meta.followers }) }}</p>
    </aside>
  </div>
</template>

<style scoped>
.msg {
  display: grid;
  grid-template-columns: minmax(0, 760px) minmax(0, 330px);
  gap: var(--vt-space-5);
  align-items: start;
  padding-top: var(--vt-space-4);
}
.msg__feed {
  display: grid;
  gap: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  min-width: 0;
}
.msg__state {
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
  margin: 0;
  color: var(--vt-text-secondary);
}
.msg__older {
  justify-self: start;
}
.composer {
  display: flex;
  gap: var(--vt-space-3);
  align-items: center;
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.composer.is-open {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  align-items: stretch;
  border-color: var(--vt-border);
  background: var(--vt-surface-1);
}
.composer__editor {
  flex: 1;
  min-width: 0;
}
.composer__files {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.composer__bar {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  align-items: center;
}
.composer__spacer {
  flex: 1;
}
.composer__icon {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.composer__icon:hover,
.composer__icon:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.composer__icon:disabled {
  opacity: 0.5;
  cursor: default;
}
.composer__emoji {
  display: grid;
  grid-template-columns: repeat(4, var(--vt-space-8));
  gap: var(--vt-space-2);
  padding: var(--vt-space-2);
}
.composer__emojibtn {
  all: unset;
  display: grid;
  place-items: center;
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  cursor: pointer;
}
.composer__emojibtn:hover,
.composer__emojibtn:focus-visible {
  background: var(--vt-surface-hover);
}
/* Figma 157:26206: the empty feed — a dashed frame, the megaphone, one call to action. */
.empty {
  display: grid;
  gap: var(--vt-space-2);
  justify-items: center;
  padding: var(--vt-space-8) var(--vt-space-4);
  border: 1px dashed var(--vt-border);
  border-radius: var(--vt-radius-lg);
  color: var(--vt-text-secondary);
  text-align: center;
}
.empty__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h3);
}
.empty__text {
  margin: 0;
  font: var(--vt-type-body-s);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.composer__open {
  all: unset;
  flex: 1;
  min-width: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  cursor: text;
}
.composer__open:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.composer__actions {
  display: inline-flex;
  gap: var(--vt-space-2);
}
.side {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.side__title {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}
.side__text {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.side__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
/* Phones and narrow windows: one column, the "About" card under the feed. */
@media (max-width: 1100px) {
  .msg {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
