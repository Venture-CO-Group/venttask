<script setup lang="ts">
import { formatDuration } from '@/time/duration'
import { computed, defineAsyncComponent, ref, watch } from 'vue'
import { VtAvatar, VtButton, VtIcon, VtMenu, VtPopover, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { shortDate } from '@/project/dates'
import RichTextView from '@/richtext/RichTextView.vue'
import { hasContent, type RichDoc } from '@/richtext/types'
import type { MentionCandidate } from '@/richtext/MentionList.vue'
import { collabApi, EMOJI, type ActivityItem, type CommentItem, type Timeline, type TimelineItem } from './api'
// M5.6 (spec 19): the editor (Tiptap/ProseMirror) loads only when a task is open.
const RichTextEditor = defineAsyncComponent(() => import('@/richtext/RichTextEditor.vue'))

/**
 * Comments and activity on one timeline (spec 8.2, Figma 114:4199): "Comments · n" or "All
 * activity", pinned comments on top, a composer at the bottom. Every change shows at once and
 * jumps back with an error toast when the server refuses (rule 6); deleting offers Undo (rule 4).
 */
const props = defineProps<{
  slug: string
  taskId: string
  me: string
  people: MentionCandidate[]
  canComment: boolean
  locale: string
  timeZone?: string
}>()
const emit = defineEmits<{ counted: [count: number] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => collabApi(props.slug))

const filter = ref<'comments' | 'all'>('all')
const data = ref<Timeline | null>(null)
const loading = ref(false)
const older = ref<TimelineItem[]>([])

async function load(): Promise<void> {
  loading.value = true
  try {
    const answer = await api.value.timeline(props.taskId, filter.value)
    data.value = { pinned: answer?.pinned ?? [], items: answer?.items ?? [], next_cursor: answer?.next_cursor ?? null, comment_count: answer?.comment_count ?? 0 }
    older.value = []
    emit('counted', data.value.comment_count)
  } catch {
    toast({ variant: 'error', title: t('collab.toast.loadFailed') })
  } finally {
    loading.value = false
  }
}
watch([() => props.taskId, filter], () => void load(), { immediate: true })

async function loadOlder(): Promise<void> {
  const cursor = data.value?.next_cursor
  if (!cursor || !data.value) return
  try {
    const page = await api.value.timeline(props.taskId, filter.value, cursor)
    older.value = [...page.items, ...older.value]
    data.value.next_cursor = page.next_cursor
  } catch {
    toast({ variant: 'error', title: t('collab.toast.loadFailed') })
  }
}
const items = computed<TimelineItem[]>(() => [...older.value, ...(data.value?.items ?? [])])
const count = computed(() => data.value?.comment_count ?? 0)

// ---- time and activity sentences ---------------------------------------------------------------
const stamp = (iso: string) =>
  new Intl.DateTimeFormat(props.locale, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: props.timeZone }).format(new Date(iso))
/** A time shown on its own goes through a message too (pseudo-localisation, word order). */
const when = (iso: string) => t('collab.at', { time: stamp(iso) })
const dateOf = (value: unknown): string => {
  if (typeof value !== 'string') return ''
  return /^\d{4}-\d{2}-\d{2}$/.test(value) ? shortDate(value, props.locale) : stamp(value)
}

/** The day an instant falls on where the person is ("Nov 30" on a "Mentioned in …" line). */
const dayIn = (iso: string) => new Intl.DateTimeFormat('en-CA', { timeZone: props.timeZone }).format(new Date(iso))

/** One line per changed field (an edit of two fields reads as two short sentences). */
function sentences(a: ActivityItem): string[] {
  const name = a.actor.name || t('realtime.someone')
  const before = a.before ?? {}
  const after = a.after ?? {}
  const person = (sub: unknown) => (typeof sub === 'string' ? (a.people[sub] ?? t('realtime.someone')) : '')
  if (a.kind === 'file_attached' || a.kind === 'file_removed') {
    return [t(`collab.activity.${a.kind}`, { name, file: String((a.kind === 'file_attached' ? after.file : before.file) ?? '') })]
  }
  // M6.6 E4: proofing — a comment on, a resolve of, or a subtask from an image's pin.
  if (a.kind === 'pin_comment' || a.kind === 'pin_resolved' || a.kind === 'pin_subtask') {
    return [t(`collab.activity.${a.kind}`, { name, file: String(after.file ?? ''), number: Number(after.number ?? 0) })]
  }
  if (a.kind === 'imported') return [t('collab.activity.imported', { name, source: String(after.source ?? 'none') })]
  if (a.kind === 'labels') return [t('collab.activity.labels', { name, labels: ((after.labels as string[] | undefined) ?? []).join(', ') || t('project.panel.noLabels') })]
  if (a.kind === 'field') {
    return [after.value ? t('collab.activity.fieldSet', { name, field: String(after.field ?? ''), to: String(after.value) }) : t('collab.activity.fieldCleared', { name, field: String(after.field ?? '') })]
  }
  // M6.2: conversions, approval decisions (with the optional comment) and follow-ups.
  if (a.kind === 'converted') {
    return [after.parent_id && !before.parent_id ? t('tasklevel.activity.toSubtask', { name }) : t(`tasklevel.activity.converted.${String(after.type ?? 'task')}`, { name })]
  }
  if (a.kind === 'approval') {
    const line = t(`tasklevel.activity.decided.${String(after.approval_status ?? 'approved')}`, { name })
    return typeof after.comment === 'string' && after.comment !== '' ? [line, t('tasklevel.activity.comment', { comment: after.comment })] : [line]
  }
  if (a.kind === 'follow_up_of') return [t('tasklevel.activity.followUpOf', { name })]
  if (a.kind === 'follow_up_created') return [t('tasklevel.activity.followUpCreated', { name })]
  // M6.10 (Figma 153:25934): "Anna mentioned this task in “Copy guidelines” (doc)" — only a visible source has a line.
  if (a.kind === 'task_ref') return [t('richtext.taskRef.mentionedIn', { name, title: a.source?.title ?? '', kind: a.source?.kind ?? 'task' })]
  if (a.kind === 'approval_undone') return [t('tasklevel.activity.undone', { name })]
  if (a.kind === 'approval_asked') return [t('tasklevel.activity.askedAgain', { name })]
  // M6.9 (Figma 148:24987 dev note 3): one line per task for an applied AI plan.
  if (a.kind === 'assistant') return [t(a.created ? 'collab.activity.aiCreated' : 'collab.activity.aiChanged', { name })]
  if (a.kind !== 'updated') {
    return [t(`collab.activity.${['created', 'moved', 'deleted', 'restored', 'project_added', 'project_removed', 'copied_in'].includes(a.kind) ? a.kind : 'changed'}`, { name })]
  }
  const out: string[] = []
  const dated = (field: 'due' | 'start', from: unknown, to: unknown) => {
    if (!to) out.push(t(`collab.activity.${field}Removed`, { name }))
    else if (!from) out.push(t(`collab.activity.${field}Set`, { name, to: dateOf(to) }))
    else out.push(t(`collab.activity.${field}Changed`, { name, from: dateOf(from), to: dateOf(to) }))
  }
  if ('title' in after) out.push(t('collab.activity.title', { name, to: String(after.title ?? '') }))
  // M7.2a: a change of the assignee list is one line (its primary change is part of it).
  if ('assignees' in after) out.push(t('collab.activity.assignees', { name }))
  else if ('assignee_sub' in after) out.push(after.assignee_sub ? t('collab.activity.assigned', { name, to: person(after.assignee_sub) }) : t('collab.activity.unassigned', { name }))
  if ('due_on' in after || 'due_at' in after) dated('due', before.due_on ?? before.due_at, after.due_on ?? after.due_at)
  if ('start_on' in after) dated('start', before.start_on, after.start_on)
  if ('priority' in after) out.push(t('collab.activity.priority', { name, to: t(`project.priority.${String(after.priority)}`) }))
  // M6.4 T5: the estimate.
  if ('estimate_minutes' in after) out.push(after.estimate_minutes == null ? t('time.activity.estimateRemoved', { name }) : t('time.activity.estimateSet', { name, to: formatDuration(Number(after.estimate_minutes), t) }))
  if ('recurrence' in after) out.push(t(after.recurrence ? 'collab.activity.repeatSet' : 'collab.activity.repeatRemoved', { name }))
  if ('waiting_on' in after) out.push(t('collab.activity.waitingOn', { name, count: Number(after.waiting_on ?? 0) }))
  if ('completed' in after) out.push(t(after.completed ? 'collab.activity.completed' : 'collab.activity.reopened', { name }))
  if (a.description) out.push(t('collab.activity.description', { name }))
  return out.length ? out : [t('collab.activity.changed', { name })]
}
const iconOf = (a: ActivityItem): string =>
  a.kind === 'assistant' ? 'sparkle' : a.kind === 'copied_in' ? 'layers' : a.after && ('assignee_sub' in a.after || 'assignees' in a.after) ? 'user' : a.after && ('due_on' in a.after || 'due_at' in a.after || 'start_on' in a.after) ? 'calendar'
    : a.kind === 'task_ref' ? 'hash' : a.kind.startsWith('approval') ? 'user-check' : a.kind === 'converted' ? 'refresh' : a.kind.startsWith('follow_up') ? 'repeat'
    : a.after && 'completed' in a.after ? 'check' : a.kind.startsWith('file_') ? 'paperclip' : a.kind.startsWith('pin_') ? 'message' : a.kind === 'moved' || a.kind.startsWith('project_') ? 'columns' : a.description ? 'pen' : 'activity'

// ---- writing --------------------------------------------------------------------------------------
const draft = ref<RichDoc | null>(null)
const composer = ref<{ focus: () => void; clear: () => void }>()
const sending = ref(false)
async function send(current?: RichDoc): Promise<void> {
  const body = current ?? draft.value
  if (!body || !hasContent(body) || sending.value) return
  sending.value = true
  // Shown at once even while the timeline is still loading (it is read again right after).
  const temp: CommentItem = {
    type: 'comment', id: `tmp-${Date.now()}`, author: { sub: props.me, name: props.people.find((p) => p.id === props.me)?.label ?? '' },
    body, deleted: false, edited: false, pinned: false, version: 1, created_at: new Date().toISOString(), reactions: [],
    can: { edit: false, delete: false, pin: false, react: false },
  }
  data.value?.items.push(temp)
  composer.value?.clear()
  draft.value = null
  try {
    await api.value.post(props.taskId, body)
    await load()
  } catch (error) {
    if (data.value) data.value.items = data.value.items.filter((x) => x.id !== temp.id)
    draft.value = body // nothing typed is lost
    toast({ variant: 'error', title: error instanceof HttpError && error.status === 422 ? t('errors.rich_text_invalid') : t('toast.saveFailed') })
  } finally {
    sending.value = false
  }
}

const editing = ref<string | null>(null)
const editDraft = ref<RichDoc | null>(null)
function startEdit(c: CommentItem) {
  editing.value = c.id
  editDraft.value = c.body
}
async function saveEdit(c: CommentItem, current?: RichDoc): Promise<void> {
  const body = current ?? editDraft.value
  if (!body || !hasContent(body)) return
  const before = { body: c.body, edited: c.edited, version: c.version }
  Object.assign(c, { body, edited: true })
  editing.value = null
  try {
    const { data: saved } = await api.value.edit(c.id, before.version, body)
    c.version = saved.version
  } catch (error) {
    Object.assign(c, before)
    toast({ variant: error instanceof HttpError && error.status === 409 ? 'info' : 'error', title: error instanceof HttpError && error.status === 409 ? t('collab.toast.conflict') : t('toast.saveFailed') })
    if (error instanceof HttpError && error.status === 409) void load()
  }
}

async function remove(c: CommentItem): Promise<void> {
  const before = { body: c.body, deleted: c.deleted, pinned: c.pinned }
  Object.assign(c, { deleted: true, body: null, pinned: false })
  if (data.value) data.value.comment_count--
  try {
    const { undo_token } = await api.value.remove(c.id)
    undo.offer({ token: undo_token, title: t('collab.toast.deleted'), onUndone: () => void load() })
    await load()
  } catch {
    Object.assign(c, before)
    if (data.value) data.value.comment_count++
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

async function pin(c: CommentItem, on: boolean): Promise<void> {
  c.pinned = on
  try {
    await api.value.pin(c.id, on)
    await load()
  } catch {
    c.pinned = !on
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

async function react(c: CommentItem, emoji: string): Promise<void> {
  const before = c.reactions.map((r) => ({ ...r }))
  const existing = c.reactions.find((r) => r.emoji === emoji)
  const on = !existing?.mine
  if (existing) {
    existing.count += on ? 1 : -1
    existing.mine = on
    if (existing.count === 0) c.reactions = c.reactions.filter((r) => r !== existing)
  } else {
    c.reactions = [...c.reactions, { emoji, count: 1, mine: true }]
  }
  try {
    await api.value.react(c.id, emoji, on)
  } catch {
    c.reactions = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const menuFor = (c: CommentItem): VtMenuItem[] => [
  ...(c.can.edit ? [{ key: 'edit', label: t('collab.comment.edit') }] : []),
  ...(c.can.pin ? [{ key: c.pinned ? 'unpin' : 'pin', label: t(c.pinned ? 'collab.comment.unpin' : 'collab.comment.pin') }] : []),
  ...(c.can.delete ? [{ key: 'delete', label: t('collab.comment.delete'), danger: true }] : []),
]
function onMenu(c: CommentItem, key: string) {
  if (key === 'edit') startEdit(c)
  else if (key === 'pin' || key === 'unpin') void pin(c, key === 'pin')
  else if (key === 'delete') void remove(c)
}

defineExpose({ reload: load })
</script>

<template>
  <section class="tl" :aria-label="t('collab.timeline')">
    <div class="tl__tabs" role="tablist">
      <button type="button" role="tab" class="tl__tab" :aria-selected="filter === 'comments'" @click="filter = 'comments'">{{ t('collab.tabs.comments', { count }) }}</button>
      <button type="button" role="tab" class="tl__tab" :aria-selected="filter === 'all'" @click="filter = 'all'">{{ t('collab.tabs.all') }}</button>
    </div>

    <template v-for="c in data?.pinned ?? []" :key="`pin-${c.id}`">
      <article class="comment comment--pinned">
        <VtAvatar :name="c.author.name" size="sm" alt="" />
        <div class="comment__main">
          <p class="comment__meta"><strong>{{ c.author.name }}</strong> <time :datetime="c.created_at">{{ when(c.created_at) }}</time> <span class="comment__badge">{{ t('collab.comment.pinned') }}</span></p>
          <RichTextView :doc="c.body" />
        </div>
      </article>
    </template>

    <button v-if="data?.next_cursor" type="button" class="tl__older" @click="loadOlder">{{ t('collab.older') }}</button>
    <p v-if="loading && !data" class="tl__state">{{ t('project.loading') }}</p>
    <p v-else-if="data && items.length === 0" class="tl__state">{{ t(filter === 'comments' ? 'collab.emptyComments' : 'collab.empty') }}</p>

    <ol class="tl__list">
      <li v-for="item in items" :key="item.id" class="tl__item">
        <article v-if="item.type === 'comment'" class="comment" :class="{ 'is-pending': item.id.startsWith('tmp-') }">
          <VtAvatar :name="item.author.name" size="sm" alt="" />
          <div class="comment__main">
            <p class="comment__meta">
              <strong>{{ item.author.name }}</strong> <time :datetime="item.created_at">{{ when(item.created_at) }}</time>
              <span v-if="item.edited && !item.deleted" class="comment__edited">· {{ t('collab.comment.edited') }}</span>
              <span v-if="item.pinned" class="comment__badge">{{ t('collab.comment.pinned') }}</span>
              <span v-if="item.imported" class="comment__badge">{{ item.imported.from === 'duplicate' ? t('collab.comment.copied') : t('collab.comment.imported', { source: item.imported.from }) }}</span>
              <span v-if="item.imported?.external" class="comment__badge">{{ t('collab.comment.external') }}</span>
              <span v-if="item.ai_assisted" class="comment__badge" data-testid="comment-ai-badge">{{ t('collab.comment.aiAssisted') }}</span>
              <span class="comment__spacer" />
              <VtMenu v-if="menuFor(item).length" :items="menuFor(item)" :label="t('collab.comment.actions')" align="end" @select="(m) => onMenu(item, m.key)">
                <template #trigger="slot"><button type="button" class="icon" v-bind="slot" :aria-label="t('collab.comment.actions')"><VtIcon name="more" :size="14" /></button></template>
              </VtMenu>
            </p>
            <p v-if="item.deleted" class="comment__deleted">{{ t('collab.comment.deletedText') }}</p>
            <RichTextEditor v-else-if="editing === item.id" v-model="editDraft" :people="people" :workspace="slug" :placeholder="t('collab.composer.placeholder')" :label="t('collab.comment.editLabel')" autofocus compact @submit="(doc) => saveEdit(item, doc)">
              <template #actions>
                <span class="comment__editactions">
                  <VtButton variant="ghost" size="sm" @click="editing = null">{{ t('collab.comment.cancel') }}</VtButton>
                  <VtButton size="sm" @click="saveEdit(item)">{{ t('collab.comment.save') }}</VtButton>
                </span>
              </template>
            </RichTextEditor>
            <RichTextView v-else :doc="item.body" />
            <div v-if="!item.deleted && (item.reactions.length || item.can.react)" class="reactions">
              <button v-for="r in item.reactions" :key="r.emoji" type="button" class="reaction" :aria-pressed="r.mine" :aria-label="t('collab.reaction.toggle', { emoji: r.emoji, count: r.count })" :disabled="!item.can.react" @click="react(item, r.emoji)">{{ r.emoji }} {{ r.count }}</button>
              <VtPopover v-if="item.can.react" :label="t('collab.reaction.add')" placement="bottom-start">
                <template #trigger><span class="reaction reaction--add" :title="t('collab.reaction.add')"><VtIcon name="smile" :size="14" /></span></template>
                <div class="emoji">
                  <button v-for="e in EMOJI" :key="e" type="button" class="emoji__item" :aria-label="t('collab.reaction.react', { emoji: e })" @click="react(item, e)">{{ e }}</button>
                </div>
              </VtPopover>
            </div>
          </div>
        </article>
        <div v-else class="activity">
          <VtIcon :name="(iconOf(item) as 'activity')" :size="14" class="activity__icon" />
          <span class="activity__text">
            <span v-for="(line, i) in sentences(item)" :key="i" class="activity__line">{{ line }}</span>
            <span v-if="item.automation" class="activity__line" data-test="activity-automation">{{ t('collab.activity.automation', { name: item.automation.name }) }}</span>
          </span>
          <time class="activity__time" :datetime="item.created_at">{{ item.kind === 'task_ref' ? dateOf(dayIn(item.created_at)) : when(item.created_at) }}</time>
        </div>
      </li>
    </ol>

    <RichTextEditor v-if="canComment" ref="composer" v-model="draft" class="tl__composer" :people="people" :workspace="slug" :placeholder="t('collab.composer.placeholder')" :label="t('collab.composer.label')" @submit="(doc) => send(doc)">
      <template #actions>
        <span class="tl__send">
          <kbd class="tl__kbd" aria-hidden="true">⌘↵</kbd>
          <VtButton size="sm" :disabled="sending || !hasContent(draft)" @click="send()">{{ t('collab.composer.send') }}</VtButton>
        </span>
      </template>
    </RichTextEditor>
  </section>
</template>

<style scoped>
.tl {
  display: grid;
  gap: var(--vt-space-3);
}
.tl__tabs {
  display: flex;
  gap: var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.tl__tab {
  all: unset;
  padding: var(--vt-space-2) 0;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.tl__tab[aria-selected='true'] {
  color: var(--vt-text-primary);
  box-shadow: inset 0 -2px 0 var(--vt-accent);
}
.tl__tab:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.tl__list {
  display: grid;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}
.tl__state,
.tl__older {
  color: var(--vt-text-secondary);
}
.tl__older {
  all: unset;
  cursor: pointer;
  text-decoration: underline;
}
.comment {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: var(--vt-space-2);
}
.comment--pinned {
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.comment.is-pending {
  opacity: 0.6;
}
.comment__main {
  display: grid;
  gap: var(--vt-space-1);
  min-width: 0;
}
.comment__meta {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
  align-items: center;
  margin: 0;
  color: var(--vt-text-secondary);
}
.comment__meta strong {
  color: var(--vt-text-primary);
}
.comment__spacer {
  flex: 1;
}
.comment__badge {
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
}
.comment__deleted {
  margin: 0;
  color: var(--vt-text-secondary);
  font-style: italic;
}
.comment__editactions,
.tl__send {
  display: inline-flex;
  gap: var(--vt-space-2);
  align-items: center;
}
.tl__kbd {
  color: var(--vt-text-secondary);
  font-family: var(--vt-font-mono);
}
.reactions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
}
.reaction {
  all: unset;
  display: inline-flex;
  gap: var(--vt-space-1);
  align-items: center;
  padding: 0 var(--vt-space-2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-sm);
  cursor: pointer;
}
.reaction[aria-pressed='true'] {
  border-color: var(--vt-accent-line);
  background: var(--vt-accent-soft);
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
.activity {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  gap: var(--vt-space-2);
  align-items: baseline;
  color: var(--vt-text-secondary);
}
.activity__icon {
  color: var(--vt-text-secondary);
}
.activity__text {
  display: grid;
}
.activity__time {
  color: var(--vt-text-secondary);
  white-space: nowrap;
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
</style>
