<script setup lang="ts">
import { computed, defineAsyncComponent, ref } from 'vue'
import { VtAvatar, VtButton, VtIcon, VtPopover, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import RichTextView from '@/richtext/RichTextView.vue'
import { hasContent, type RichDoc } from '@/richtext/types'
import type { MentionCandidate } from '@/richtext/MentionList.vue'
import { STATUS_TONE } from '@/status/api'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import { filesApi } from '@/files/api'
import FileChip from './FileChip.vue'
import { POST_EMOJI, type FeedItem, type MessagesApi, type PostFile, type PostItem, type Reply } from './api'

const RichTextEditor = defineAsyncComponent(() => import('@/richtext/RichTextEditor.vue'))

/**
 * One item of a project's Messages (Figma 144:23287 + dev note 1): the author and time, the pinned
 * badge, a status update's pill, the Tiptap body, the files, reactions and the replies (one level)
 * with the "Reply…" box. Every change shows at once and jumps back with an error toast if the
 * server refuses (rule 6); a delete offers Undo (rule 4). A status update is read-only here.
 * M6.10 (Figma 157:26112, 157:26146, 157:26224 + dev notes 1, 2): the edit state in place ("editing",
 * Esc cancels, ⌘↵ saves), "(edited)" with the edit time on hover; ··· on posts and replies — Edit /
 * Copy link / Delete for one's own, Copy link for others'; the eight quick reactions, the tooltip
 * lists who reacted; the file chips (open when clean, × for the uploader or a project admin, Undo).
 */
const props = defineProps<{
  item: FeedItem
  api: MessagesApi
  slug: string
  me: string
  people: MentionCandidate[]
  when: (iso: string) => string
  highlighted?: boolean
  locale: string
  /** Uploads of a post just sent (the feed's): name, size and progress per chip. */
  uploads?: { key: string; name: string; bytes: number; mime: string; progress: number | null; failed: boolean }[]
}>()
// A delete is the feed's (this card is gone before the server answers, its Undo must outlive it).
const emit = defineEmits<{ changed: []; remove: [id: string] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const contextMenu = useContextMenu()
const files = computed(() => filesApi(props.slug))
const editedTitle = (iso?: string | null) => (iso ? t('msgdocs.post.editedAt', { time: props.when(iso) }) : undefined)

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
const myName = computed(() => props.people.find((x) => x.id === props.me)?.label ?? '')
async function saveEdit(current?: RichDoc): Promise<void> {
  const p = post.value
  const body = current ?? editDraft.value
  if (!p || !body || !hasContent(body)) return
  const before = { body: p.body, edited: p.edited, version: p.version }
  const beforeAt = p.edited_at
  Object.assign(p, { body, edited: true, edited_at: new Date().toISOString() })
  editing.value = false
  try {
    const { data } = await props.api.edit(p.id, before.version, body)
    p.version = data.version
  } catch (error) {
    Object.assign(p, before, { edited_at: beforeAt })
    if (error instanceof HttpError && error.status === 409) conflict()
    else failed(error)
  }
}

/** Copy link: the project's Messages with this post marked (`?post=`). */
async function copyLink(postId: string): Promise<void> {
  const url = new URL(window.location.href)
  url.searchParams.set('post', postId)
  url.hash = ''
  try {
    await navigator.clipboard.writeText(url.toString())
    toast({ variant: 'success', title: t('msgdocs.toast.linkCopied') })
  } catch {
    toast({ variant: 'error', title: t('msgdocs.toast.linkFailed') })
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
    existing.people = on ? [...(existing.people ?? []), myName.value].filter(Boolean) : (existing.people ?? []).filter((n) => n !== myName.value)
    if (existing.count === 0) p.reactions = p.reactions.filter((r) => r !== existing)
  } else {
    p.reactions = [...p.reactions, { emoji, count: 1, mine: true, people: [myName.value].filter(Boolean) }]
  }
  try {
    await props.api.react(p.id, emoji, on)
  } catch {
    p.reactions = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const reactionTitle = (r: { emoji: string; people?: string[]; count: number }) =>
  r.people?.length ? t('msgdocs.reactions.who', { emoji: r.emoji, names: new Intl.ListFormat(props.locale, { type: 'conjunction' }).format(r.people), more: Math.max(0, r.count - r.people.length) }) : t('collab.reaction.toggle', { emoji: r.emoji, count: r.count })

/** ··· (Figma 157:26146): own — Edit / Copy link / Delete; others' — Copy link (and Pin / Delete for a project admin). */
function openPostMenu(event: MouseEvent): void {
  const p = post.value
  if (!p) return
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  const items: ContextMenuItem[] = [
    ...(p.can.edit ? [{ key: 'edit', label: t('messages.post.edit'), icon: 'edit' as const, testid: 'post-edit' }] : []),
    { key: 'link', label: t('msgdocs.menu.copyLink'), icon: 'link', testid: 'post-copy-link' },
    ...(p.can.pin ? [{ key: p.pinned ? 'unpin' : 'pin', label: t(p.pinned ? 'messages.post.unpin' : 'messages.post.pin'), icon: 'flag' as const }] : []),
    ...(p.can.delete ? [{ key: 'delete', label: t('messages.post.delete'), icon: 'trash' as const, danger: true, divider: true, testid: 'post-delete' }] : []),
  ]
  contextMenu.openAt(box.right, box.bottom + 4, items, (item) => {
    if (item.key === 'edit') {
      editDraft.value = p.body
      editing.value = true
    } else if (item.key === 'link') void copyLink(p.id)
    else if (item.key === 'pin' || item.key === 'unpin') void pin(item.key === 'pin')
    else if (item.key === 'delete') emit('remove', p.id)
  }, button, { align: 'end', label: t('messages.post.actions') })
}

// ---- files (extra 1) ---------------------------------------------------------------------------------
async function openFile(f: PostFile): Promise<void> {
  try {
    const { url } = await files.value.download(f.id)
    window.location.assign(url) // an attachment: the page stays where it is
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'file_infected' ? t('files.infected') : t('files.toast.downloadFailed') })
  }
}
async function removeFile(f: PostFile): Promise<void> {
  const p = post.value
  if (!p) return
  const before = p.files ?? []
  p.files = before.filter((x) => x.id !== f.id)
  try {
    const { undo_token } = await files.value.remove(f.id)
    undo.offer({ token: undo_token, title: t('files.toast.removed', { name: f.name }), duration: 10_000, onUndone: () => emit('changed') })
  } catch {
    p.files = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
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
    undo.offer({ token: undo_token, title: t('messages.toast.replyDeleted'), duration: 10_000, onUndone: () => emit('changed') })
  } catch {
    p.replies = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
function openReplyMenu(event: MouseEvent, r: Reply): void {
  const p = post.value
  if (!p) return
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  const items: ContextMenuItem[] = [
    ...(r.can.edit ? [{ key: 'edit', label: t('messages.post.edit'), icon: 'edit' as const, testid: 'reply-edit' }] : []),
    { key: 'link', label: t('msgdocs.menu.copyLink'), icon: 'link', testid: 'reply-copy-link' },
    ...(r.can.delete ? [{ key: 'delete', label: t('messages.post.delete'), icon: 'trash' as const, danger: true, divider: true, testid: 'reply-delete' }] : []),
  ]
  contextMenu.openAt(box.right, box.bottom + 4, items, (item) => {
    if (item.key === 'edit') {
      replyEditDraft.value = r.body
      editingReply.value = r.id
    } else if (item.key === 'link') void copyLink(p.id)
    else if (item.key === 'delete') void removeReply(r)
  }, button, { align: 'end', label: t('messages.post.actions') })
}
</script>

<template>
  <article
    class="post"
    :class="{ 'is-pinned': item.pinned, 'is-pending': item.id.startsWith('tmp-'), 'is-highlighted': highlighted, 'is-editing': editing }"
    :data-testid="item.type === 'status' ? 'feed-status' : 'feed-post'"
    :data-post="item.id"
    :aria-label="t('messages.post.label', { name: item.author.name || t('realtime.someone') })"
    @keydown.esc="editing = false; editingReply = null"
  >
    <header class="post__head">
      <VtAvatar :name="item.author.name" size="sm" alt="" />
      <strong class="post__author">{{ item.author.name || t('realtime.someone') }}</strong>
      <span v-if="editing" class="post__time" data-testid="post-editing">{{ t('msgdocs.post.editing') }}</span>
      <template v-else>
        <time class="post__time" :datetime="item.created_at">{{ item.type === 'status' ? t('messages.post.statusAt', { time: when(item.created_at) }) : when(item.created_at) }}</time>
        <span v-if="item.edited" class="post__edited" :title="editedTitle(post?.edited_at)" data-testid="post-edited">{{ t('msgdocs.post.edited') }}</span>
      </template>
      <span class="post__spacer" />
      <span v-if="item.pinned" class="post__pinned" data-testid="post-pinned"><span class="post__dot" aria-hidden="true" />{{ t('messages.post.pinned') }}</span>
      <button v-if="post && !editing && !post.id.startsWith('tmp-')" type="button" class="icon" aria-haspopup="menu" :aria-label="t('messages.post.actions')" :title="t('messages.post.actions')" data-testid="post-menu" @click="openPostMenu"><VtIcon name="more" :size="16" /></button>
    </header>

    <span v-if="item.type === 'status'" class="post__status" :style="{ '--tone': STATUS_TONE[item.status] }"><span class="post__statusdot" aria-hidden="true" />{{ t(`status.value.${item.status}`) }}</span>

    <div v-if="editing" class="post__editbox">
      <RichTextEditor v-model="editDraft" :people="people" :workspace="slug" :placeholder="t('messages.composer.placeholder')" :label="t('messages.post.editLabel')" autofocus compact bare @submit="(doc) => saveEdit(doc)" />
      <div class="post__editbar">
        <span class="post__hint">{{ t('msgdocs.post.editHint') }}</span>
        <span class="post__spacer" />
        <VtButton variant="ghost" size="sm" data-testid="post-edit-cancel" @click="editing = false">{{ t('collab.comment.cancel') }}</VtButton>
        <VtButton size="sm" data-testid="post-edit-save" @click="saveEdit()">{{ t('collab.comment.save') }}</VtButton>
      </div>
    </div>
    <RichTextView v-else :doc="item.body" class="post__body" />

    <div v-if="(post?.files?.length || uploads?.length) && !editing" class="post__files" :aria-label="t('files.label')">
      <FileChip
        v-for="f in post?.files ?? []"
        :key="f.id"
        :name="f.name"
        :bytes="f.bytes"
        :mime="f.mime"
        :locale="locale"
        :status="f.scan_status"
        :can-open="f.can.download"
        :can-remove="f.can.remove"
        @open="openFile(f)"
        @remove="removeFile(f)"
      />
      <FileChip v-for="u in uploads ?? []" :key="u.key" :name="u.name" :bytes="u.bytes" :mime="u.mime" :locale="locale" :progress="u.failed ? null : u.progress" :failed="u.failed" />
    </div>

    <div v-if="post && (post.reactions.length || post.can.react)" class="reactions">
      <button v-for="r in post.reactions" :key="r.emoji" type="button" class="reaction" :aria-pressed="r.mine" :aria-label="t('collab.reaction.toggle', { emoji: r.emoji, count: r.count })" :title="reactionTitle(r)" :disabled="!post.can.react" data-testid="post-reaction" @click="react(r.emoji)">{{ r.emoji }} {{ r.count }}</button>
      <VtPopover v-if="post.can.react" :label="t('collab.reaction.add')" placement="bottom-start">
        <template #trigger><span class="reaction reaction--add" :title="t('collab.reaction.add')" data-testid="reaction-add"><VtIcon name="smile" :size="14" /><span class="sr">{{ t('collab.reaction.add') }}</span></span></template>
        <div class="emoji" role="group" :aria-label="t('collab.reaction.add')" data-testid="reaction-picker">
          <button v-for="e in POST_EMOJI" :key="e" type="button" class="emoji__item" :aria-pressed="post.reactions.some((r) => r.emoji === e && r.mine)" :aria-label="t('collab.reaction.react', { emoji: e })" @click="react(e)">{{ e }}</button>
        </div>
      </VtPopover>
    </div>

    <ol v-if="post && post.replies.length" class="replies" :aria-label="t('messages.replies.label', { count: post.replies.length })">
      <li v-for="r in post.replies" :key="r.id" class="reply" :class="{ 'is-pending': r.id.startsWith('tmp-') }" data-testid="post-reply">
        <VtAvatar :name="r.author.name" size="xs" alt="" />
        <div class="reply__main">
          <p class="reply__meta">
            <strong>{{ r.author.name || t('realtime.someone') }}</strong>
            <span v-if="editingReply === r.id">{{ t('msgdocs.post.editing') }}</span>
            <template v-else>
              <time :datetime="r.created_at">{{ when(r.created_at) }}</time>
              <span v-if="r.edited" :title="editedTitle(r.edited_at)">{{ t('msgdocs.post.edited') }}</span>
            </template>
            <span class="post__spacer" />
            <button v-if="editingReply !== r.id && !r.id.startsWith('tmp-')" type="button" class="icon" aria-haspopup="menu" :aria-label="t('messages.post.actions')" :title="t('messages.post.actions')" data-testid="reply-menu" @click="openReplyMenu($event, r)"><VtIcon name="more" :size="14" /></button>
          </p>
          <div v-if="editingReply === r.id" class="post__editbox">
            <RichTextEditor v-model="replyEditDraft" :people="people" :workspace="slug" :placeholder="t('messages.replies.placeholder')" :label="t('messages.replies.editLabel')" autofocus compact bare @submit="(doc) => saveReply(r, doc)" />
            <div class="post__editbar">
              <span class="post__hint">{{ t('msgdocs.post.editHint') }}</span>
              <span class="post__spacer" />
              <VtButton variant="ghost" size="sm" @click="editingReply = null">{{ t('collab.comment.cancel') }}</VtButton>
              <VtButton size="sm" data-testid="reply-edit-save" @click="saveReply(r)">{{ t('collab.comment.save') }}</VtButton>
            </div>
          </div>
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
/* Figma 157:26112: the post being edited is outlined in the accent. */
.post.is-editing {
  border-color: var(--vt-accent);
}
.post__editbox {
  display: grid;
  gap: var(--vt-space-2);
}
.post__editbar {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  align-items: center;
}
.post__hint {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.post__files {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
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
/* Figma 157:26146: the eight quick reactions, four to a row. */
.emoji {
  display: grid;
  grid-template-columns: repeat(4, var(--vt-space-8));
  gap: var(--vt-space-2);
  padding: var(--vt-space-2);
}
.emoji__item {
  all: unset;
  display: grid;
  place-items: center;
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  cursor: pointer;
}
.emoji__item[aria-pressed='true'] {
  background: var(--vt-accent-soft);
  box-shadow: inset 0 0 0 1px var(--vt-accent-line);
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
