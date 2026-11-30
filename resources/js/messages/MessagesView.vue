<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onMounted, ref, watch } from 'vue'
import { VtAvatar, VtButton, VtEmptyState, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { hasContent, type RichDoc } from '@/richtext/types'
import type { MentionCandidate } from '@/richtext/MentionList.vue'
import PostCard from './PostCard.vue'
import { messagesApi, type Feed, type FeedItem, type PostItem } from './api'

const RichTextEditor = defineAsyncComponent(() => import('@/richtext/RichTextEditor.vue'))

/**
 * M6.6 E1 — the project's Messages tab (spec 23.6, Figma 144:23287 + dev notes): the composer
 * ("@ to mention, # to link a task"), then the feed — the latest status update and the pinned posts
 * on top, the rest newest first — and "About messages" with the followers. Its own chunk.
 * `?post=<id>` (an Inbox line) scrolls to that post and marks it.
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

async function load(): Promise<void> {
  loading.value = true
  try {
    const answer = await api.value.feed(props.projectId)
    feed.value = { data: answer.data ?? [], meta: answer.meta }
    failed.value = false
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
const composer = ref<{ clear: () => void }>()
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
  composer.value?.clear()
  draft.value = null
  try {
    const { data } = await api.value.post(props.projectId, body)
    const at = feed.value.data.findIndex((i) => i.id === temp.id)
    if (at >= 0) feed.value.data.splice(at, 1, data)
    writing.value = false
  } catch (error) {
    feed.value.data = feed.value.data.filter((i) => i.id !== temp.id)
    draft.value = body // nothing typed is lost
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
    undo.offer({ token: undo_token, title: t('messages.toast.deleted'), onUndone: () => void load() })
  } catch {
    if (feed.value) feed.value.data = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
</script>

<template>
  <div class="msg" data-testid="messages-view">
    <section class="msg__feed" :aria-label="t('messages.title')">
      <div v-if="feed?.meta.can_post" class="composer" data-testid="post-composer">
        <VtAvatar :name="myName" size="sm" alt="" />
        <RichTextEditor
          v-if="writing"
          ref="composer"
          v-model="draft"
          class="composer__editor"
          :people="people"
          :workspace="slug"
          :placeholder="t('messages.composer.placeholder')"
          :label="t('messages.composer.label')"
          autofocus
          @submit="(doc) => send(doc)"
        >
          <template #actions>
            <span class="composer__actions">
              <VtButton variant="ghost" size="sm" @click="writing = false">{{ t('collab.comment.cancel') }}</VtButton>
              <VtButton size="sm" :disabled="sending || !hasContent(draft)" data-testid="post-send" @click="send()">{{ t('messages.composer.send') }}</VtButton>
            </span>
          </template>
        </RichTextEditor>
        <template v-else>
          <button type="button" class="composer__open" data-testid="post-open" @click="writing = true">{{ t('messages.composer.placeholder') }}</button>
          <VtButton size="sm" @click="writing = true">{{ t('messages.composer.send') }}</VtButton>
        </template>
      </div>

      <p v-if="loading && !feed" class="msg__state">{{ t('project.loading') }}</p>
      <div v-else-if="failed && !feed" class="msg__state">
        <span>{{ t('messages.toast.loadFailed') }}</span>
        <VtButton variant="ghost" size="sm" @click="load">{{ t('actions.retry') }}</VtButton>
      </div>
      <VtEmptyState v-else-if="feed && feed.data.length === 0" icon="message" :title="t('messages.empty.title')" :text="t(feed.meta.can_post ? 'messages.empty.body' : 'messages.empty.readOnly')" />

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
.composer__editor {
  flex: 1;
  min-width: 0;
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
