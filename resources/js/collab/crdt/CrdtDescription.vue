<script setup lang="ts">
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { VtAvatar, VtBadge, VtButton, VtIcon, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import RichTextEditor from '@/richtext/RichTextEditor.vue'
import type { MentionCandidate } from '@/richtext/MentionList.vue'
import { bridgeAwareness, echoPresence, type AwarenessBridge, type CrdtPeer, type PresenceRoom } from './awareness'
import { echoChannel, type CrdtChannel } from './channel'
import { descriptionSchema } from './descriptionSchema'
import { crdtExtensions } from './extensions'
import { CARET_COLORS, caretElement, presenceText, selectionAttrs } from './presence'
import { seedFromJson } from './seed'
import { createCrdtSession } from './session'
import { httpTransport, type CrdtTransport } from './transport'

/**
 * M7.11 (Figma 167:26638, ADR-0024): the task panel's description, edited together.
 * - Presence row: who else has it open (names from Reverb's presence, never from a whisper).
 * - Remote carets and selections in one token colour per person, the name above the caret
 *   (desktop; a phone shows the colour only), no blink or slide under reduced motion.
 * - Status: Synced · Saving · Offline (badge + note, typing goes on) · Reconnecting (badge,
 *   presence dimmed, remote carets hidden) · a failed sync is a danger toast with Retry, never silent.
 * - A write from elsewhere (/v1 PATCH, Claude) resets to the canonical text with an info toast.
 * - No edit right: live changes, no caret, a lock note. Access gone: the session closes, a danger card.
 * The feature being off for this subject (404 on the first load) hands back to the classic editor.
 */
const props = defineProps<{
  workspace: { id: string; slug: string }
  taskId: string
  me: string
  people: MentionCandidate[]
  /** Tests: stand-ins for the REST log, the signal channel and the presence room. */
  transport?: CrdtTransport
  channel?: CrdtChannel
  room?: PresenceRoom | null
}>()
const emit = defineEmits<{ close: []; unavailable: [] }>()
const { t, locale } = useI18n()
const { toast } = useToast()

const session = createCrdtSession({
  transport: props.transport ?? httpTransport(props.workspace.slug, 'task_description', props.taskId),
  channel: props.channel ?? echoChannel(props.workspace.id, 'task_description', props.taskId),
  seed: seedFromJson(descriptionSchema()),
  me: props.me,
})
const room = props.room === undefined ? echoPresence(props.workspace.id, 'task_description', props.taskId) : props.room
let bridge: AwarenessBridge | null = room ? bridgeAwareness(session.doc.value, room, props.me, CARET_COLORS) : null
const peers = shallowRef<CrdtPeer[]>([])
bridge?.onChange(() => (peers.value = bridge?.peers() ?? []))
session.onPeerRevoked((sub) => bridge?.drop(sub))
session.onRevoked(() => {
  // Out of the presence list at once: the others see me leave.
  bridge?.destroy()
  bridge = null
  peers.value = []
})

const ready = ref(false)
const status = session.status
const canEdit = session.canEdit
const revoked = computed(() => status.value === 'revoked')
const reconnecting = computed(() => status.value === 'reconnecting')
const offline = computed(() => status.value === 'offline')
const readOnly = computed(() => !canEdit.value || revoked.value)

// The editor binds to the session's doc: a reset replaces the doc, and the editor starts again on it.
const docKey = ref(0)
watch(session.doc, (doc) => {
  bridge?.rebind(doc)
  docKey.value++
})
const extensions = computed(() => {
  void docKey.value
  return crdtExtensions(session.doc.value, bridge?.awareness, caretElement, selectionAttrs)
})

// ---- presence row: "Anna and Bence are editing"; while reconnecting, when they were last seen.
const lostAt = ref<number | null>(null)
const now = ref(Date.now())
let clock: ReturnType<typeof setInterval> | null = null
watch(reconnecting, (on) => {
  lostAt.value = on ? Date.now() : null
  if (clock) clearInterval(clock)
  clock = on ? setInterval(() => (now.value = Date.now()), 5_000) : null
  now.value = Date.now()
})
const presence = computed(() => presenceText(t, locale.value, peers.value.map((p) => p.name), lostAt.value === null ? undefined : (now.value - lostAt.value) / 1000))

// ---- toasts: a reset from elsewhere (info), a sync failure (danger, Retry) — never silent.
let loadedEpoch = 0
session.onReset((epoch) => {
  if (loadedEpoch > 0 && epoch > loadedEpoch && session.lastError.value !== 'crdt_corrupt') {
    toast({ variant: 'info', title: t('collab.crdt.resetTitle'), description: t('collab.crdt.resetBody') })
  }
  loadedEpoch = Math.max(loadedEpoch, epoch)
})
const NOT_SAVED = ['validation_failed', 'invalid_rich_text', 'crdt_update_too_large', 'http_413', 'http_422']
function failure(): string {
  const code = session.lastError.value ?? ''
  if (code === 'crdt_corrupt') return t('collab.crdt.corrupt')
  return NOT_SAVED.includes(code) ? t('collab.crdt.notSaved') : t('collab.crdt.failedBody')
}
// One failure toast at a time: a retry that fails again updates it, a recovery takes it away.
const toasts = useToast()
let failedToast: number | null = null
watch(status, (now) => {
  if (now === 'unavailable') emit('unavailable')
  if (now === 'error') {
    const options = { variant: 'error' as const, title: t('collab.crdt.failedTitle'), description: failure(), duration: 0, action: { label: t('actions.retry'), onAction: () => session.retry() } }
    if (failedToast !== null && toasts.toasts.some((x) => x.id === failedToast)) toasts.update(failedToast, options)
    else failedToast = toast(options)
  } else if (now === 'synced' && failedToast !== null) {
    toasts.dismiss(failedToast)
    failedToast = null
  }
})

void session.start().then(() => {
  loadedEpoch = session.epoch.value
  ready.value = true
})

function onBlur() {
  void session.checkpoint()
}
onBeforeUnmount(() => {
  if (clock) clearInterval(clock)
  bridge?.destroy()
  bridge = null
  if (failedToast !== null) toasts.dismiss(failedToast)
  // What was typed in the last seconds becomes the description before the session goes (editors only).
  if (canEdit.value && !revoked.value) void session.checkpoint().finally(() => session.destroy())
  else session.destroy()
})
</script>

<template>
  <div class="crdt" :class="{ 'is-reconnecting': reconnecting }" data-testid="crdt-description" :data-status="status">
    <div class="crdt__head">
      <h3 class="crdt__title">{{ t('collab.description.label') }}</h3>
      <VtBadge v-if="offline" tone="warning" dot data-testid="crdt-offline">{{ t('collab.crdt.offline') }}</VtBadge>
      <VtBadge v-else-if="reconnecting" tone="info" dot data-testid="crdt-reconnecting">{{ t('collab.crdt.reconnecting') }}</VtBadge>
    </div>

    <div v-if="peers.length > 0" class="crdt__presence" role="group" :aria-label="t('collab.crdt.presence')" data-testid="crdt-presence">
      <span class="crdt__avatars">
        <VtAvatar v-for="p in peers.slice(0, 3)" :key="p.sub" :name="p.name" size="sm" :alt="p.name" />
      </span>
      <span class="crdt__who" aria-live="polite">{{ presence }}</span>
    </div>

    <div v-if="revoked" class="crdt__card crdt__card--danger" role="alert" data-testid="crdt-revoked">
      <p class="crdt__card-title"><VtIcon name="ban" :size="14" />{{ t('collab.crdt.revokedTitle') }}</p>
      <p class="crdt__card-body">{{ t('collab.crdt.revokedBody') }}</p>
      <div><VtButton variant="secondary" size="sm" icon="x" @click="emit('close')">{{ t('collab.crdt.closePanel') }}</VtButton></div>
    </div>

    <RichTextEditor
      v-if="ready"
      :key="docKey"
      class="crdt__editor"
      :model-value="null"
      :people="people"
      :workspace="workspace.slug"
      :placeholder="t('collab.description.placeholder')"
      :label="t('collab.description.label')"
      :collab="extensions"
      :readonly="readOnly"
      @blur="onBlur"
    />

    <div v-if="offline" class="crdt__card crdt__card--warning" role="status" data-testid="crdt-offline-note">
      <p class="crdt__card-title"><VtIcon name="clock" :size="12" />{{ t('collab.crdt.offlineNote') }}</p>
    </div>

    <p v-if="!ready" class="crdt__line" role="status">{{ t('collab.crdt.connecting') }}</p>
    <template v-else-if="revoked" />
    <p v-else-if="!canEdit" class="crdt__line" data-testid="crdt-readonly"><VtIcon name="lock" :size="12" />{{ t('collab.crdt.readOnly') }}</p>
    <p v-else-if="status === 'synced'" class="crdt__line" role="status" data-testid="crdt-synced"><VtIcon name="check" :size="12" class="crdt__ok" />{{ t('collab.crdt.synced') }}</p>
    <p v-else-if="status === 'syncing'" class="crdt__line" role="status">{{ t('collab.crdt.saving') }}</p>
    <p v-else-if="status === 'error'" class="crdt__line crdt__line--danger" role="status" data-testid="crdt-error">{{ t('collab.crdt.notSynced') }}</p>
  </div>
</template>

<style scoped>
.crdt {
  display: grid;
  gap: var(--vt-space-3);
}
.crdt__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  justify-content: space-between;
}
.crdt__title {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-overline-size);
  text-transform: uppercase;
}
.crdt__presence {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  transition: opacity var(--vt-motion-fast-duration) var(--vt-motion-fast-easing);
}
.is-reconnecting .crdt__presence {
  opacity: 0.5;
}
.crdt__avatars {
  display: inline-flex;
}
.crdt__avatars > * + * {
  margin-inline-start: calc(var(--vt-space-2) * -0.75);
}
.crdt__who,
.crdt__line {
  min-width: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption-weight) var(--vt-type-caption-size) / var(--vt-type-caption-line-height) var(--vt-font-body);
}
.crdt__line {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) * 0.75);
  margin: 0;
  color: var(--vt-text-secondary); /* Figma: text/tertiary — secondary for WCAG 1.4.3 (tertiary is 3.6:1) */
}
.crdt__editor :deep(.rte__area) {
  padding-block-start: var(--vt-space-3); /* room for a caret label on the first line */
}
.crdt__ok {
  color: var(--vt-status-success);
}
.crdt__line--danger {
  color: var(--vt-status-danger);
}
.crdt__card {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
}
.crdt__card p {
  margin: 0;
}
.crdt__card--warning {
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
}
.crdt__card--danger {
  background: var(--vt-status-danger-soft);
}
.crdt__card-title {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) * 0.75);
  font: var(--vt-type-caption-weight) var(--vt-type-caption-size) / var(--vt-type-caption-line-height) var(--vt-font-body);
}
.crdt__card--danger .crdt__card-title {
  color: var(--vt-status-danger);
  font: var(--vt-type-body-s-medium-weight) var(--vt-type-body-s-medium-size) / var(--vt-type-body-s-medium-line-height) var(--vt-font-body);
}
.crdt__card-body {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption-weight) var(--vt-type-caption-size) / var(--vt-type-caption-line-height) var(--vt-font-body);
}

/* Remote carets (decorations inside the editor): a 2 px bar in the person's token colour, the name above. */
.crdt :deep(.crdt-caret) {
  position: relative;
  margin-inline: -1px;
  border-inline-start: 2px solid var(--crdt-caret);
  word-break: normal;
  pointer-events: none;
}
.crdt :deep(.crdt-caret__label) {
  position: absolute;
  inset-block-end: 100%;
  inset-inline-start: -2px;
  padding: 1px calc(var(--vt-space-2) * 0.75);
  border-radius: var(--vt-radius-sm);
  background: var(--crdt-caret);
  color: var(--vt-bg-base);
  font: var(--vt-type-caption-weight) var(--vt-type-caption-size) / var(--vt-type-caption-line-height) var(--vt-font-body);
  white-space: nowrap;
  user-select: none;
}
@media (prefers-reduced-motion: no-preference) {
  .crdt :deep(.crdt-caret__label) {
    animation: crdt-label-in var(--vt-motion-fast-duration) var(--vt-motion-fast-easing);
  }
}
@keyframes crdt-label-in {
  from {
    opacity: 0;
  }
}
/* Phone: colour only, the names are in the presence row. */
@media (max-width: 767.98px) {
  .crdt :deep(.crdt-caret__label) {
    display: none;
  }
}
/* Reconnecting: where the others are is not known — their carets and selections are hidden. */
.is-reconnecting :deep(.crdt-caret) {
  display: none;
}
.is-reconnecting :deep(.crdt-selection) {
  background-color: transparent !important;
}
</style>
