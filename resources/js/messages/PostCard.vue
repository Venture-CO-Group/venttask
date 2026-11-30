<script setup lang="ts">
import { computed, defineAsyncComponent, ref } from 'vue'
import { VtAvatar, VtButton, VtIcon, VtMenu, VtPopover, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import RichTextView from '@/richtext/RichTextView.vue'
import { hasContent, type RichDoc } from '@/richtext/types'
import type { MentionCandidate } from '@/richtext/MentionList.vue'
import { EMOJI } from '@/collab/api'
import { STATUS_TONE } from '@/status/api'
import type { FeedItem, MessagesApi, PostItem, Reply } from './api'

const RichTextEditor = defineAsyncComponent(() => import('@/richtext/RichTextEditor.vue'))

/**
 * One item of a project's Messages (Figma 144:23287 + dev note 1): the author and time, the pinned
 * badge, a status update's pill, the Tiptap body, reactions and the replies (one level) with the
 * "Reply…" box. Every change shows at once and jumps back with an error toast if the server
 * refuses (rule 6); a delete offers Undo (rule 4). A status update is read-only here.
 */
const props = defineProps<{
  item: FeedItem
  api: MessagesApi
  slug: string
  me: string
  people: MentionCandidate[]
  when: (iso: string) => string
  highlighted?: boolean
}>()
// A delete is the feed's (this card is gone before the server answers, its Undo must outlive it).
const emit = defineEmits<{ changed: []; remove: [id: string] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()

const post = computed(() => (props.item.type === 'post' ? (props.item as PostItem) : null))
const failed = (error: unknown) =>
  toast({ variant: 'error', title: error instanceof HttpError && error.status === 422 ? t('errors.rich_text_invalid') : t('toast.saveFailed') })
const conflict = () => {
  toast({ variant: 'info', title: t('collab.toast.conflict') })
  emit('changed')
}

// ---- the post itself ------------------------------------------------------------------------------
const editing = ref(false)
const editDraft = ref<RichDoc | null>(null)
async function saveEdit(current?: RichDoc): Promise<void> {
  const p = post.value
  const body = current ?? editDraft.value
  if (!p || !body || !hasContent(body)) return
  const before = { body: p.body, edited: p.edited, version: p.version }
  Object.assign(p, { body, edited: true })
  editing.value = false
  try {
    const { data } = await props.api.edit(p.id, before.version, body)
    p.version = data.version
  } catch (error) {
    Object.assign(p, before)
    if (error instanceof HttpError && error.status === 409) conflict()
    else failed(error)
  }
}

async function pin(on: boolean): Promise<void> {
  const p = post.value
  if (!p) return
  p.pinned = on
  try {
    await props.api.pin(p.id, on)
    emit('changed')
  } catch {
    p.pinned = !on
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

async function react(emoji: string): Promise<void> {
  const p = post.value
  if (!p) return
  const before = p.reactions.map((r) => ({ ...r }))
  const existing = p.reactions.find((r) => r.emoji === emoji)
  const on = !existing?.mine
  if (existing) {
    existing.count += on ? 1 : -1
    existing.mine = on
    if (existing.count === 0) p.reactions = p.reactions.filter((r) => r !== existing)
  } else {
    p.reactions = [...p.reactions, { emoji, count: 1, mine: true }]
  }
  try {
    await props.api.react(p.id, emoji, on)
  } catch {
    p.reactions = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const menu = computed<VtMenuItem[]>(() => {
  const p = post.value
  if (!p) return []
  return [
    ...(p.can.edit ? [{ key: 'edit', label: t('messages.post.edit') }] : []),
    ...(p.can.pin ? [{ key: p.pinned ? 'unpin' : 'pin', label: t(p.pinned ? 'messages.post.unpin' : 'messages.post.pin') }] : []),
    ...(p.can.delete ? [{ key: 'delete', label: t('messages.post.delete'), danger: true }] : []),
  ]
})
function onMenu(key: string) {
  if (key === 'edit') {
    editDraft.value = post.value?.body ?? null
    editing.value = true
  } else if (key === 'pin' || key === 'unpin') void pin(key === 'pin')
  else if (key === 'delete' && post.value) emit('remove', post.value.id)
}

// ---- replies (one level) -----------------------------------------------------------------------------
const replying = ref(false)
const replyDraft = ref<RichDoc | null>(null)
const sending = ref(false)
async function sendReply(current?: RichDoc): Promise<void> {
  const p = post.value
  const body = current ?? replyDraft.value
  if (!p || !body || !hasContent(body) || sending.value) return
  sending.value = true
  const temp: Reply = {
    id: `tmp-${Date.now()}`, author: { sub: props.me, name: props.people.find((x) => x.id === props.me)?.label ?? '' },
    body, created_at: new Date().toISOString(), edited: false, version: 1, can: { edit: false, delete: false },
  }
  p.replies = [...p.replies, temp]
  replyDraft.value = null
  replying.value = false
  try {
    await props.api.reply(p.id, body)
    emit('changed')
  } catch (error) {
    p.replies = p.replies.filter((r) => r.id !== temp.id)
    replyDraft.value = body // nothing typed is lost
    replying.value = true
    failed(error)
  } finally {
    sending.value = false
  }
}

const editingReply = ref<string | null>(null)
const replyEditDraft = ref<RichDoc | null>(null)
async function saveReply(r: Reply, current?: RichDoc): Promise<void> {
  const body = current ?? replyEditDraft.value
  if (!body || !hasContent(body)) return
  const before = { body: r.body, edited: r.edited, version: r.version }
  Object.assign(r, { body, edited: true })
  editingReply.value = null
  try {
    const { data } = await props.api.editReply(r.id, before.version, body)
    r.version = data.version
  } catch (error) {
    Object.assign(r, before)
    if (error instanceof HttpError && error.status === 409) conflict()
    else failed(error)
  }
}
async function removeReply(r: Reply): Promise<void> {
  const p = post.value
  if (!p) return
  const before = p.replies
  p.replies = p.replies.filter((x) => x.id !== r.id)
  try {
    const { undo_token } = await props.api.removeReply(r.id)
    undo.offer({ token: undo_token, title: t('messages.toast.replyDeleted'), onUndone: () => emit('changed') })
  } catch {
    p.replies = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
const replyMenu = (r: Reply): VtMenuItem[] => [
  ...(r.can.edit ? [{ key: 'edit', label: t('messages.post.edit') }] : []),
  ...(r.can.delete ? [{ key: 'delete', label: t('messages.post.delete'), danger: true }] : []),
]
function onReplyMenu(r: Reply, key: string) {
  if (key === 'edit') {
    replyEditDraft.value = r.body
    editingReply.value = r.id
  } else if (key === 'delete') void removeReply(r)
}
</script>

<template>
  <article
    class="post"
    :class="{ 'is-pinned': item.pinned, 'is-pending': item.id.startsWith('tmp-'), 'is-highlighted': highlighted }"
    :data-testid="item.type === 'status' ? 'feed-status' : 'feed-post'"
    :data-post="item.id"
    :aria-label="t('messages.post.label', { name: item.author.name || t('realtime.someone') })"
  >
    <header class="post__head">
      <VtAvatar :name="item.author.name" size="sm" alt="" />
      <strong class="post__author">{{ item.author.name || t('realtime.someone') }}</strong>
      <time class="post__time" :datetime="item.created_at">{{ item.type === 'status' ? t('messages.post.statusAt', { time: when(item.created_at) }) : when(item.created_at) }}</time>
      <span v-if="item.edited" class="post__edited">· {{ t('collab.comment.edited') }}</span>
      <span class="post__spacer" />
      <span v-if="item.pinned" class="post__pinned" data-testid="post-pinned"><span class="post__dot" aria-hidden="true" />{{ t('messages.post.pinned') }}</span>
      <VtMenu v-if="menu.length" :items="menu" :label="t('messages.post.actions')" align="end" @select="(m) => onMenu(m.key)">
        <template #trigger="slot"><button type="button" class="icon" v-bind="slot" :aria-label="t('messages.post.actions')" data-testid="post-menu"><VtIcon name="more" :size="16" /></button></template>
      </VtMenu>
    </header>

    <span v-if="item.type === 'status'" class="post__status" :style="{ '--tone': STATUS_TONE[item.status] }"><span class="post__statusdot" aria-hidden="true" />{{ t(`status.value.${item.status}`) }}</span>

    <RichTextEditor v-if="editing" v-model="editDraft" :people="people" :workspace="slug" :placeholder="t('messages.composer.placeholder')" :label="t('messages.post.editLabel')" autofocus compact @submit="(doc) => saveEdit(doc)">
      <template #actions>
        <span class="post__actions">
          <VtButton variant="ghost" size="sm" @click="editing = false">{{ t('collab.comment.cancel') }}</VtButton>
          <VtButton size="sm" @click="saveEdit()">{{ t('collab.comment.save') }}</VtButton>
        </span>
      </template>
    </RichTextEditor>
    <RichTextView v-else :doc="item.body" class="post__body" />

    <div v-if="post && (post.reactions.length || post.can.react)" class="reactions">
      <button v-for="r in post.reactions" :key="r.emoji" type="button" class="reaction" :aria-pressed="r.mine" :aria-label="t('collab.reaction.toggle', { emoji: r.emoji, count: r.count })" :disabled="!post.can.react" @click="react(r.emoji)">{{ r.emoji }} {{ r.count }}</button>
      <VtPopover v-if="post.can.react" :label="t('collab.reaction.add')" placement="bottom-start">
        <template #trigger><span class="reaction reaction--add" :title="t('collab.reaction.add')"><VtIcon name="smile" :size="14" /><span class="sr">{{ t('collab.reaction.add') }}</span></span></template>
        <div class="emoji">
          <button v-for="e in EMOJI" :key="e" type="button" class="emoji__item" :aria-label="t('collab.reaction.react', { emoji: e })" @click="react(e)">{{ e }}</button>
        </div>
      </VtPopover>
    </div>

    <ol v-if="post && post.replies.length" class="replies" :aria-label="t('messages.replies.label', { count: post.replies.length })">
      <li v-for="r in post.replies" :key="r.id" class="reply" :class="{ 'is-pending': r.id.startsWith('tmp-') }" data-testid="post-reply">
        <VtAvatar :name="r.author.name" size="xs" alt="" />
        <div class="reply__main">
          <p class="reply__meta">
            <strong>{{ r.author.name || t('realtime.someone') }}</strong>
            <time :datetime="r.created_at">{{ when(r.created_at) }}</time>
            <span v-if="r.edited">· {{ t('collab.comment.edited') }}</span>
            <span class="post__spacer" />
            <VtMenu v-if="replyMenu(r).length" :items="replyMenu(r)" :label="t('messages.post.actions')" align="end" @select="(m) => onReplyMenu(r, m.key)">
              <template #trigger="slot"><button type="button" class="icon" v-bind="slot" :aria-label="t('messages.post.actions')"><VtIcon name="more" :size="14" /></button></template>
            </VtMenu>
          </p>
          <RichTextEditor v-if="editingReply === r.id" v-model="replyEditDraft" :people="people" :workspace="slug" :placeholder="t('messages.replies.placeholder')" :label="t('messages.replies.editLabel')" autofocus compact @submit="(doc) => saveReply(r, doc)">
            <template #actions>
              <span class="post__actions">
                <VtButton variant="ghost" size="sm" @click="editingReply = null">{{ t('collab.comment.cancel') }}</VtButton>
                <VtButton size="sm" @click="saveReply(r)">{{ t('collab.comment.save') }}</VtButton>
              </span>
            </template>
          </RichTextEditor>
          <RichTextView v-else :doc="r.body" class="reply__body" />
        </div>
      </li>
    </ol>

    <template v-if="post?.can.reply">
      <RichTextEditor v-if="replying" v-model="replyDraft" :people="people" :workspace="slug" :placeholder="t('messages.replies.placeholder')" :label="t('messages.replies.label', { count: post.replies.length })" autofocus compact @submit="(doc) => sendReply(doc)">
        <template #actions>
          <span class="post__actions">
            <VtButton variant="ghost" size="sm" @click="replying = false">{{ t('collab.comment.cancel') }}</VtButton>
            <VtButton size="sm" :disabled="sending || !hasContent(replyDraft)" data-testid="reply-send" @click="sendReply()">{{ t('messages.replies.send') }}</VtButton>
          </span>
        </template>
      </RichTextEditor>
      <button v-else type="button" class="post__reply" data-testid="reply-open" @click="replying = true">{{ t('messages.replies.placeholder') }}</button>
    </template>
  </article>
</template>

<style scoped>
.post {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.post.is-pinned {
  border-color: var(--vt-app-task);
}
.post.is-highlighted {
  box-shadow: 0 0 0 2px var(--vt-accent-line);
}
.post.is-pending,
.reply.is-pending {
  opacity: 0.6;
}
.post__head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  align-items: center;
  min-width: 0;
}
.post__author {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.post__time,
.post__edited {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.post__spacer {
  flex: 1;
}
.post__pinned {
  display: inline-flex;
  gap: calc(var(--vt-space-1) * 1.5);
  align-items: center;
  padding: calc(var(--vt-space-1) - 1px) var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-accent);
  font: var(--vt-type-caption);
}
.post__dot,
.post__statusdot {
  width: calc(var(--vt-space-1) * 1.5);
  height: calc(var(--vt-space-1) * 1.5);
  border-radius: var(--vt-radius-full);
  background: currentColor;
}
.post__status {
  display: inline-flex;
  gap: calc(var(--vt-space-1) * 1.5);
  align-items: center;
  justify-self: start;
  padding: var(--vt-space-1) var(--vt-space-3);
  border-radius: var(--vt-radius-full);
  background: color-mix(in srgb, var(--tone) 14%, transparent);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
}
.post__statusdot {
  background: var(--tone);
}
.post__actions {
  display: inline-flex;
  gap: var(--vt-space-2);
}
.post__reply {
  all: unset;
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  cursor: text;
}
.post__reply:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.replies {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: var(--vt-space-2) 0 0;
  list-style: none;
}
.reply {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: var(--vt-space-2);
}
.reply__main {
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
  min-width: 0;
}
.reply__meta {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
  align-items: center;
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.reply__meta strong {
  color: var(--vt-text-primary);
}
.reply__body {
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.reactions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.reaction {
  all: unset;
  display: inline-flex;
  gap: var(--vt-space-1);
  align-items: center;
  padding: calc(var(--vt-space-1) / 2) var(--vt-space-2);
  border: 1px solid transparent;
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.reaction[aria-pressed='true'] {
  border-color: var(--vt-accent-line);
  background: var(--vt-accent-soft);
}
.reaction:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.reaction--add {
  color: var(--vt-text-secondary);
}
.emoji {
  display: flex;
  gap: var(--vt-space-1);
  padding: var(--vt-space-2);
}
.emoji__item {
  all: unset;
  padding: var(--vt-space-1);
  border-radius: var(--vt-radius-sm);
  cursor: pointer;
}
.emoji__item:hover,
.emoji__item:focus-visible {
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
.icon {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.icon:hover,
.icon:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
</style>
