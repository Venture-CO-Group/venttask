<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtAvatar, VtButton, VtIcon, VtModal, useToast, VtMenu, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useFormat } from '@/composables/useFormat'
import { useUndo } from '@/composables/useUndo'
import { useMediaQuery } from '@/composables/useMediaQuery'
import RichTextEditor from '@/richtext/RichTextEditor.vue'
import RichTextView from '@/richtext/RichTextView.vue'
import type { MentionCandidate } from '@/richtext/MentionList.vue'
import type { RichDoc } from '@/richtext/types'
import { PROJECT_STATUSES, type ProjectStatus } from '@/project/types'
import { STATUS_TONE, statusApi, statusTemplate, type StatusUpdate } from './api'

/**
 * M6.3 N6 (Figma 140:21620 + dev notes): "Post a status update" — the five statuses, a Tiptap text
 * (optional template: done / next / risks), who will hear it; the history beside it (newest first,
 * author and date). The author edits within 15 minutes; the author or a project admin deletes, with
 * Undo. Optimistic: the update shows at once, a refusal takes it back with an error toast.
 */
const props = defineProps<{ open: boolean; slug: string; projectId: string; status: ProjectStatus | null; people: MentionCandidate[] }>()
/** `status`: shown at once; `confirmed` once the server has it (the sidebar re-reads then). */
const emit = defineEmits<{ 'update:open': [open: boolean]; status: [status: ProjectStatus | null, confirmed?: boolean] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const format = useFormat()
const api = computed(() => statusApi(props.slug))
const isPhone = useMediaQuery('(max-width: 767.98px)')

const history = ref<StatusUpdate[]>([])
const followers = ref(0)
const canPost = ref(false)
const loaded = ref(false)
const chosen = ref<ProjectStatus>(props.status ?? 'on_track')
const draft = ref<RichDoc | null>(null)
const editing = ref<StatusUpdate | null>(null)
const sending = ref(false)

async function load() {
  try {
    const answer = await api.value.history(props.projectId)
    history.value = answer.data
    followers.value = answer.meta.followers
    canPost.value = answer.meta.can_post
  } catch {
    toast({ variant: 'error', title: t('status.toast.loadFailed') })
  } finally {
    loaded.value = true
  }
}
watch(() => props.open, (open) => {
  if (!open) return
  chosen.value = props.status ?? 'on_track'
  draft.value = null
  editing.value = null
  void load()
}, { immediate: true })

const latest = () => history.value[0]?.status ?? null
const itemMenu = (u: StatusUpdate): VtMenuItem[] => [
  ...(u.can_edit ? [{ key: 'edit', label: t('status.dialog.editWindow') }] : []),
  ...(u.can_delete ? [{ key: 'delete', label: t('status.dialog.delete'), danger: true }] : []),
]
function useTemplate() {
  draft.value = statusTemplate([t('status.template.done'), t('status.template.next'), t('status.template.risks')])
}

async function submit() {
  if (sending.value) return
  sending.value = true
  const body = draft.value ?? { type: 'doc', content: [{ type: 'paragraph' }] }
  if (editing.value) {
    await saveEdit(editing.value, body)
    sending.value = false
    return
  }
  // Optimistic (rule 6): on screen and in the pill at once.
  const temp: StatusUpdate = {
    id: `tmp-${Date.now()}`, project_id: props.projectId, status: chosen.value, body, author: { sub: '', name: '' },
    created_at: new Date().toISOString(), edited_at: null, can_edit: false, can_delete: false,
  }
  const before = props.status
  history.value = [temp, ...history.value]
  emit('status', chosen.value)
  try {
    const { data } = await api.value.post(props.projectId, chosen.value, body)
    history.value = history.value.map((u) => (u.id === temp.id ? data : u))
    emit('status', chosen.value, true)
    draft.value = null
    toast({ variant: 'success', title: t('status.toast.posted') })
    emit('update:open', false)
  } catch {
    history.value = history.value.filter((u) => u.id !== temp.id)
    emit('status', before)
    toast({ variant: 'error', title: t('toast.saveFailed') })
  } finally {
    sending.value = false
  }
}

function startEdit(update: StatusUpdate) {
  editing.value = update
  chosen.value = update.status
  draft.value = update.body
}
async function saveEdit(update: StatusUpdate, body: RichDoc) {
  const snapshot = { ...update }
  const index = history.value.findIndex((u) => u.id === update.id)
  history.value[index] = { ...update, status: chosen.value, body }
  emit('status', latest())
  try {
    const { data } = await api.value.edit(update.id, { status: chosen.value, body })
    history.value = history.value.map((u) => (u.id === data.id ? data : u))
    emit('status', latest(), true)
    editing.value = null
    draft.value = null
  } catch (error) {
    history.value = history.value.map((u) => (u.id === snapshot.id ? snapshot : u))
    emit('status', latest())
    const closed = error instanceof HttpError && error.code === 'edit_window_closed'
    toast({ variant: 'error', title: closed ? t('status.toast.editClosed') : t('toast.saveFailed') })
  }
}

async function remove(update: StatusUpdate) {
  const before = [...history.value]
  history.value = history.value.filter((u) => u.id !== update.id)
  emit('status', latest())
  try {
    const { undo_token } = await api.value.remove(update.id)
    emit('status', latest(), true)
    undo.offer({
      token: undo_token,
      title: t('status.toast.deleted'),
      onUndone: () => void load().then(() => emit('status', latest(), true)),
    })
  } catch {
    history.value = before
    emit('status', latest())
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const when = (iso: string) => format.value.date(new Date(iso))
const hasText = (doc: RichDoc | null) => JSON.stringify(doc ?? {}).includes('"text"')
</script>

<template>
  <VtModal :open="open" :title="canPost ? t('status.dialog.title') : t('status.dialog.history')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => emit('update:open', v)">
    <div class="sd" :class="{ 'is-phone': isPhone, 'is-readonly': loaded && !canPost }" data-testid="status-dialog">
      <form v-if="canPost" class="sd__compose" @submit.prevent="submit">
        <h2 class="sd__title">{{ editing ? t('status.dialog.edit') : t('status.dialog.title') }}</h2>
        <div class="sd__chips" role="radiogroup" :aria-label="t('status.dialog.statusLabel')">
          <button
            v-for="s in PROJECT_STATUSES"
            :key="s"
            type="button"
            role="radio"
            class="sd__chip"
            :class="{ 'is-on': chosen === s }"
            :aria-checked="chosen === s"
            :style="{ '--tone': STATUS_TONE[s] }"
            :data-status="s"
            @click="chosen = s"
          >
            <span class="sd__dot" aria-hidden="true" />{{ t(`status.value.${s}`) }}
          </button>
        </div>
        <RichTextEditor v-model="draft" class="sd__editor" :people="people" :workspace="slug" :placeholder="t('status.dialog.placeholder')" :label="t('status.dialog.textLabel')" @submit="submit" />
        <!-- Figma 154:25838: "Use template" fills done / next / risks; Clear empties the text. -->
        <div class="sd__tools">
          <VtButton variant="secondary" size="sm" icon="clipboard" type="button" data-testid="status-template" @click="useTemplate">{{ t('status.dialog.useTemplateShort') }}</VtButton>
          <VtButton variant="ghost" size="sm" type="button" :disabled="!hasText(draft)" data-testid="status-clear" @click="draft = null">{{ t('status.dialog.clear') }}</VtButton>
        </div>
        <div class="sd__foot">
          <p class="sd__note">{{ t('status.dialog.notifies', { count: followers }) }}</p>
          <span class="sd__spacer" />
          <VtButton variant="ghost" type="button" @click="editing ? ((editing = null), (draft = null)) : emit('update:open', false)">{{ t('status.dialog.cancel') }}</VtButton>
          <VtButton type="submit" icon="megaphone" :disabled="sending" data-testid="status-post">{{ editing ? t('status.dialog.save') : t('status.dialog.post') }}</VtButton>
        </div>
      </form>

      <!-- Figma 154:25884: someone who may not post reads the history, with the reason. -->
      <p v-if="loaded && !canPost" class="sd__lock" data-testid="status-readonly-note"><VtIcon name="lock" :size="12" />{{ t('status.dialog.adminsOnly') }}</p>
      <section class="sd__history" :aria-label="t('status.dialog.historyLabel')">
        <h3 class="sd__overline">{{ t('status.dialog.historyHead') }}</h3>
        <p v-if="loaded && history.length === 0" class="sd__empty">{{ t('status.dialog.empty') }}</p>
        <ol class="sd__list">
          <li v-for="u in history" :key="u.id" class="sd__item" :data-status="u.status">
            <div class="sd__itemhead">
              <span class="sd__dot" :style="{ '--tone': STATUS_TONE[u.status] }" aria-hidden="true" />
              <strong class="sd__status">{{ t(`status.value.${u.status}`) }}</strong>
              <span class="sd__spacer" />
              <VtAvatar v-if="u.author.name" :name="u.author.name" size="sm" :title="u.author.name" :alt="u.author.name" class="sd__avatar" />
              <time class="sd__date" :datetime="u.created_at">{{ when(u.created_at) }}</time>
              <!-- Figma 154:25838: one ··· menu — Edit (within its 15 minutes), Delete (with Undo). -->
              <VtMenu v-if="u.can_edit || u.can_delete" :items="itemMenu(u)" :label="t('status.dialog.itemMenu', { date: when(u.created_at) })" align="end" @select="(item) => (item.key === 'edit' ? startEdit(u) : remove(u))">
                <template #trigger="slot"><button type="button" class="sd__icon" :aria-label="t('status.dialog.itemMenu', { date: when(u.created_at) })" data-testid="status-item-menu" v-bind="slot"><VtIcon name="more" :size="16" /></button></template>
              </VtMenu>
            </div>
            <RichTextView v-if="u.body" class="sd__body" :doc="u.body" />
            <p v-if="u.edited_at" class="sd__edited">{{ t('status.dialog.edited') }}</p>
          </li>
        </ol>
      </section>
    </div>
  </VtModal>
</template>

<style scoped>
:global(.vt-modal__panel:has(.sd)) {
  max-width: calc(var(--vt-space-14) * 18.6);
  overflow: hidden;
}
:global(.vt-modal__panel:has(.sd) > .vt-modal__header) {
  display: none;
}
:global(.vt-modal__panel:has(.sd) > .vt-modal__body) {
  padding: 0;
}
:global(.vt-modal__panel:has(.sd.is-phone)) {
  max-width: none;
  height: 100vh;
  max-height: none;
  overflow: auto;
  border-radius: 0;
}
:global(.vt-modal:has(.sd.is-phone)) {
  padding: 0;
}
.sd {
  display: grid;
  grid-template-columns: minmax(0, 620fr) minmax(0, 418fr);
  min-height: calc(var(--vt-space-14) * 7.8);
}
.sd.is-phone,
.sd.is-readonly {
  grid-template-columns: minmax(0, 1fr);
}
.sd__compose {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
  padding: var(--vt-space-6);
}
.sd__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h2);
  font-family: var(--vt-font-display);
}
.sd__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.sd__chip {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-1) + var(--vt-space-1) / 2) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.sd__chip.is-on {
  border-color: var(--tone);
  background: color-mix(in srgb, var(--tone) 12%, transparent);
  color: var(--vt-text-primary);
}
.sd__chip:focus-visible,
.sd__link:focus-visible,
.sd__icon:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.sd__dot {
  display: inline-block;
  flex: none;
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--tone);
}
.sd__chip .sd__dot {
  background: var(--tone);
}
.sd__editor {
  min-height: calc(var(--vt-space-14) * 3.3);
}
.sd__link {
  all: unset;
  display: inline-flex;
  align-self: flex-start;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-accent-hover);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.sd__foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin-top: auto;
}
.sd__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sd__spacer {
  flex: 1;
}
.sd__tools {
  display: flex;
  gap: var(--vt-space-2);
}
.sd__lock {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  margin: 0;
  font: var(--vt-type-caption);
  color: var(--vt-text-secondary);
}
.sd__history {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  max-height: calc(var(--vt-space-14) * 11);
  padding: var(--vt-space-6);
  overflow: auto;
  background: var(--vt-bg-raised);
}
.sd__overline {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}
.sd__empty {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.sd__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}
.sd__item {
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
}
.sd__itemhead {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.sd__status {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.sd__date,
.sd__edited {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sd__body {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sd__icon {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.sd__icon:hover {
  background: var(--vt-surface-hover);
}
</style>
