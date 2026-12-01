<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { VtAvatar, VtBadge, VtButton, VtIcon, VtMenu, VtModal, VtToggle, useFocusTrap, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { useUndo } from '@/composables/useUndo'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import RichTextView from '@/richtext/RichTextView.vue'
import { filesApi, type TaskFile } from './api'
import { PIN_KINDS, pinsApi, plainDoc, pinTone, type PinKind, type ProofPin } from './pins'

/**
 * M6.6 E4 — proofing on an image attachment (spec 23.6, Figma 145:24140), aligned with Figma
 * 159:26491 / 159:26541 in M6.10. A lightbox over the task: the clean image (its re-encoded
 * preview, rule 9) with numbered pins — accent open, success resolved, numbers always in dark text
 * (bg/base; white fails AA, dev note 5) — and ‹ › on the image for the previous / next image (also
 * ← → and a swipe). A click / tap drops a dashed pin there until its first comment is saved; N
 * drops one in the centre and the arrow keys move it. Desktop: the threads on the right. Phone
 * (≤ 767 px): full screen, "file · 2 / 5", ··· (resolve, subtask, download, show resolved), the
 * chosen pin's thread in a bottom sheet with Reply and its trash. Deleting a pin asks first
 * ("Its 1 reply is deleted too"), then offers Undo. Every change shows at once; a refusal rolls
 * back with an error toast. Its own chunk. H66 (1): a pin's ··· marks it as changes needed (danger),
 * a question (info) or a note (accent) — whoever may resolve it; resolved still wins visually.
 */
const props = defineProps<{ slug: string; files: TaskFile[]; previews: Record<string, string>; startId: string; locale: string; timeZone?: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const contextMenu = useContextMenu()
const pins = computed(() => pinsApi(props.slug))
const fileApi = computed(() => filesApi(props.slug))

const root = ref<HTMLElement | null>(null)
const open = ref(true)
useFocusTrap(root, open)

// Its messages come with its chunk; nothing shows before they are there.
const ready = ref(false)
void loadNamespace('proofing').then(() => (ready.value = true), () => (ready.value = true))
const index = ref(Math.max(0, props.files.findIndex((f) => f.id === props.startId)))
const file = computed(() => props.files[index.value] ?? null)
const list = ref<ProofPin[]>([])
const canPin = ref(false)
const showResolved = ref(false)
const active = ref<string | null>(null)
/** The pin whose thread the phone's bottom sheet shows. */
const selected = ref<string | null>(null)
const draft = ref<{ x: number; y: number } | null>(null)
const draftText = ref('')
const replies = ref<Record<string, string>>({})
const busy = ref(false)
const composer = ref<HTMLTextAreaElement | null>(null)
const confirming = ref<ProofPin | null>(null)
/** The preview's width / height: the frame takes the image's shape, so a pin's share is the image's. */
const ratio = ref(4 / 3)
const phone = ref(false)
const frameWidth = computed(() => `min(100%, calc(${phone.value ? '52vh' : '70vh'} * ${ratio.value}))`)
function measured(event: Event) {
  const img = event.target as HTMLImageElement
  if (img.naturalWidth && img.naturalHeight) ratio.value = img.naturalWidth / img.naturalHeight
}

const shown = computed(() => list.value.filter((p) => showResolved.value || !p.resolved))
const sheetPin = computed(() => shown.value.find((p) => p.id === selected.value) ?? shown.value[0] ?? null)
const repliesOf = (p: ProofPin) => Math.max(0, p.comments.length - 1)
const stamp = (iso: string) => new Intl.DateTimeFormat(props.locale, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: props.timeZone }).format(new Date(iso))

async function load(): Promise<void> {
  if (!file.value) return
  try {
    const res = await pins.value.list(file.value.id)
    list.value = res.data
    canPin.value = res.meta.can_pin
  } catch {
    toast({ variant: 'error', title: t('proofing.loadFailed') })
  }
}
watch(file, () => {
  draft.value = null
  active.value = null
  selected.value = null
  void load()
}, { immediate: true })

// ---- previous / next (‹ › on the image, ← →, a swipe) --------------------------------------------
function go(step: -1 | 1) {
  const next = index.value + step
  if (next < 0 || next >= props.files.length) return
  index.value = next
}
let touchX: number | null = null
function touchStart(event: TouchEvent) {
  touchX = event.touches[0]?.clientX ?? null
}
function touchEnd(event: TouchEvent) {
  const end = event.changedTouches[0]?.clientX
  if (touchX === null || end === undefined) return
  const dx = end - touchX
  touchX = null
  if (Math.abs(dx) > 48) go(dx < 0 ? 1 : -1)
}

// ---- dropping a pin -----------------------------------------------------------------------------
function place(event: MouseEvent) {
  if (!canPin.value) return
  const box = (event.currentTarget as HTMLElement).getBoundingClientRect()
  const clamp = (v: number) => Math.min(1, Math.max(0, v))
  draft.value = { x: clamp((event.clientX - box.left) / box.width), y: clamp((event.clientY - box.top) / box.height) }
  void nextTick(() => composer.value?.focus({ preventScroll: true }))
}
function choose(pin: ProofPin) {
  active.value = pin.id
  selected.value = pin.id
  draft.value = null
}

function onKey(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    // The lightbox owns Escape while it is open (the task panel under it stays open).
    event.stopPropagation()
    event.preventDefault()
    if (confirming.value) confirming.value = null
    else if (draft.value) draft.value = null
    else emit('close')
    return
  }
  const typing = event.target instanceof HTMLTextAreaElement || event.target instanceof HTMLInputElement
  if (typing || confirming.value) return
  if ((event.key === 'n' || event.key === 'N') && canPin.value && !event.metaKey && !event.ctrlKey) {
    event.preventDefault()
    draft.value = { x: 0.5, y: 0.5 }
    return
  }
  if (draft.value && event.key.startsWith('Arrow')) {
    event.preventDefault()
    const step = event.shiftKey ? 0.1 : 0.02
    const d = { ...draft.value }
    if (event.key === 'ArrowLeft') d.x = Math.max(0, d.x - step)
    if (event.key === 'ArrowRight') d.x = Math.min(1, d.x + step)
    if (event.key === 'ArrowUp') d.y = Math.max(0, d.y - step)
    if (event.key === 'ArrowDown') d.y = Math.min(1, d.y + step)
    draft.value = d
    return
  }
  if (!draft.value && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
    event.preventDefault()
    go(event.key === 'ArrowLeft' ? -1 : 1)
  }
}
let media: MediaQueryList | null = null
const onMedia = () => (phone.value = media?.matches ?? false)
onMounted(() => {
  document.addEventListener('keydown', onKey, true)
  if (typeof window.matchMedia === 'function') {
    media = window.matchMedia('(max-width: 767.98px)')
    onMedia()
    media.addEventListener?.('change', onMedia)
  }
  watch(ready, (on) => on && void nextTick(() => root.value?.focus({ preventScroll: true })), { immediate: true })
})
onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKey, true)
  media?.removeEventListener?.('change', onMedia)
})

async function post(): Promise<void> {
  if (!file.value || !draft.value || !draftText.value.trim() || busy.value) return
  busy.value = true
  const at = draft.value
  const text = draftText.value
  // Shown at once with a temporary number; replaced by the server's on success.
  const temp: ProofPin = {
    id: `new-${Date.now()}`, number: (list.value.at(-1)?.number ?? 0) + 1, x: at.x, y: at.y, resolved: false, kind: 'note',
    created_by: { sub: '', name: '' }, created_at: new Date().toISOString(), subtask: null,
    comments: [{ id: 'new', author: { sub: '', name: '' }, body: plainDoc(text), created_at: new Date().toISOString() }],
    can: { reply: false, resolve: false, subtask: false, delete: false },
  }
  list.value = [...list.value, temp]
  selected.value = temp.id
  draft.value = null
  draftText.value = ''
  try {
    const { data } = await pins.value.create(file.value.id, at.x, at.y, plainDoc(text))
    await load()
    selected.value = data.id
  } catch {
    list.value = list.value.filter((p) => p.id !== temp.id)
    draft.value = at
    draftText.value = text
    toast({ variant: 'error', title: t('proofing.saveFailed') })
  } finally {
    busy.value = false
  }
}

async function reply(pin: ProofPin): Promise<void> {
  const text = replies.value[pin.id]?.trim()
  if (!text) return
  const before = pin.comments
  pin.comments = [...pin.comments, { id: `new-${Date.now()}`, author: { sub: '', name: '' }, body: plainDoc(text), created_at: new Date().toISOString() }]
  replies.value = { ...replies.value, [pin.id]: '' }
  try {
    await pins.value.reply(pin.id, plainDoc(text))
    await load()
  } catch {
    pin.comments = before
    replies.value = { ...replies.value, [pin.id]: text }
    toast({ variant: 'error', title: t('proofing.saveFailed') })
  }
}

async function resolve(pin: ProofPin): Promise<void> {
  const on = !pin.resolved
  pin.resolved = on
  try {
    await pins.value.resolve(pin.id, on)
  } catch {
    pin.resolved = !on
    toast({ variant: 'error', title: t('proofing.saveFailed') })
  }
}

/** H66 (1): "Mark as …" — shows at once, jumps back with an error toast when refused. */
async function mark(pin: ProofPin, kind: PinKind): Promise<void> {
  const before = pin.kind
  if (before === kind) return
  pin.kind = kind
  try {
    await pins.value.mark(pin.id, kind)
  } catch {
    pin.kind = before
    toast({ variant: 'error', title: t('proofing.saveFailed') })
  }
}
const MARK_KEYS: Record<PinKind, string> = { changes: 'mark-changes', question: 'mark-question', note: 'mark-note' }
const MARK_ORDER: PinKind[] = ['changes', 'question', 'note']
/** The pin's ··· items: the kinds it is not yet. */
const markItems = (pin: ProofPin): VtMenuItem[] => MARK_ORDER.filter((k) => k !== pin.kind).map((k) => ({ key: MARK_KEYS[k], label: t(`proofing.markAs.${k}`) }))
function onMark(pin: ProofPin, key: string): void {
  const kind = PIN_KINDS.find((k) => MARK_KEYS[k] === key)
  if (kind) void mark(pin, kind)
}

async function subtask(pin: ProofPin): Promise<void> {
  try {
    const { data } = await pins.value.subtask(pin.id)
    pin.subtask = { id: data.id, title: data.title }
    toast({ variant: 'success', title: t('proofing.subtaskCreated') })
  } catch {
    toast({ variant: 'error', title: t('proofing.saveFailed') })
  }
}

/** Figma 159:26541: trash → "Delete pin 2? Its 1 reply is deleted too." → gone, with Undo. */
async function remove(): Promise<void> {
  const pin = confirming.value
  confirming.value = null
  if (!pin) return
  const before = list.value
  list.value = list.value.filter((p) => p.id !== pin.id)
  try {
    const res = await pins.value.remove(pin.id)
    undo.offer({ token: res.undo_token, title: t('proofing.deleted'), onUndone: () => void load() })
  } catch {
    list.value = before
    toast({ variant: 'error', title: t('proofing.saveFailed') })
  }
}

async function download(): Promise<void> {
  if (!file.value) return
  try {
    const { url } = await fileApi.value.download(file.value.id)
    window.location.assign(url)
  } catch {
    toast({ variant: 'error', title: t('files.toast.downloadFailed') })
  }
}

/** The phone header's ··· (not drawn separately: the desktop's own actions, in one menu). */
function phoneMenu(event: MouseEvent) {
  const pin = sheetPin.value
  const items: ContextMenuItem[] = [
    ...(pin?.can.resolve ? [{ key: 'resolve', label: t(pin.resolved ? 'proofing.reopen' : 'proofing.resolve'), icon: (pin.resolved ? 'refresh' : 'check') as 'refresh' | 'check' }] : []),
    ...(pin?.can.resolve && !pin.resolved ? markItems(pin) : []),
    ...(pin?.can.subtask && !pin.subtask?.id ? [{ key: 'subtask', label: t('proofing.makeSubtask'), icon: 'branch' as const }] : []),
    { key: 'resolved', label: t('proofing.showResolved'), icon: 'eye', checked: showResolved.value },
    ...(file.value?.can.download ? [{ key: 'download', label: t('proofing.download'), icon: 'download' as const }] : []),
  ]
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.right, box.bottom + 4, items, (item) => {
    if (item.key === 'resolve' && pin) void resolve(pin)
    if (item.key === 'subtask' && pin) void subtask(pin)
    if (item.key.startsWith('mark-') && pin) onMark(pin, item.key)
    if (item.key === 'resolved') showResolved.value = !showResolved.value
    if (item.key === 'download') void download()
  }, button, { align: 'end', label: t('proofing.more') })
}
</script>

<template>
  <Teleport to="body">
    <div v-if="ready" class="pl" :class="{ 'is-phone': phone }" role="dialog" aria-modal="true" :aria-label="file ? t('proofing.title', { name: file.name, index: index + 1, count: files.length }) : t('proof.open')" data-testid="proofing">
      <div ref="root" class="pl__in" tabindex="-1">
        <header class="pl__head">
          <VtButton v-if="phone" variant="ghost" size="sm" icon="x" :aria-label="t('proofing.close')" :title="t('proofing.close')" data-testid="proofing-close" @click="emit('close')" />
          <VtIcon v-else name="image" :size="16" />
          <h2 class="pl__name">{{ file ? t('proofing.title', { name: file.name, index: index + 1, count: files.length }) : '' }}</h2>
          <template v-if="phone">
            <button type="button" class="pl__more" aria-haspopup="menu" :aria-label="t('proofing.more')" data-testid="proofing-more" @click="phoneMenu"><VtIcon name="more" :size="18" /></button>
          </template>
          <template v-else>
            <span class="pl__spacer" />
            <VtBadge v-if="canPin" tone="info" dot>{{ t('proofing.hint') }}</VtBadge>
            <VtButton v-if="file?.can.download" variant="ghost" size="sm" icon="download" @click="download">{{ t('proofing.download') }}</VtButton>
            <VtButton variant="ghost" size="sm" icon="x" :aria-label="t('proofing.close')" :title="t('proofing.close')" data-testid="proofing-close" @click="emit('close')" />
          </template>
        </header>

        <div class="pl__body">
          <div class="pl__stage" @touchstart.passive="touchStart" @touchend="touchEnd">
            <!-- The image takes clicks (a mouse drops a pin); N and the arrows do the same from the keyboard. -->
            <div class="pl__frame" :class="{ 'can-pin': canPin }" :style="{ width: frameWidth }" data-testid="proofing-image" @click="place">
              <img v-if="file && previews[file.id]" :src="previews[file.id]" :alt="t('proofing.image')" class="pl__img" draggable="false" @load="measured" />
              <button
                v-for="p in shown"
                :key="p.id"
                type="button"
                class="pl__pin"
                :class="{ 'is-active': active === p.id || (phone && sheetPin?.id === p.id) }"
                :data-tone="pinTone(p)"
                :style="{ left: `${p.x * 100}%`, top: `${p.y * 100}%` }"
                :aria-label="t('proofing.pinLabel', { number: p.number })"
                :data-testid="`pin-${p.number}`"
                @click.stop="choose(p)"
                @mouseenter="active = p.id"
                @mouseleave="active = null"
              >{{ p.number }}</button>
              <span v-if="draft" class="pl__pin is-draft" :style="{ left: `${draft.x * 100}%`, top: `${draft.y * 100}%` }" aria-hidden="true" data-testid="proofing-draft"><VtIcon name="plus" :size="14" /></span>
              <button v-if="files.length > 1" type="button" class="pl__nav is-prev" :aria-label="t('proofing.previous')" :title="t('proofing.previous')" :disabled="index === 0" data-testid="proofing-prev" @click.stop="go(-1)"><VtIcon name="chevron-right" :size="18" /></button>
              <button v-if="files.length > 1" type="button" class="pl__nav is-next" :aria-label="t('proofing.next')" :title="t('proofing.next')" :disabled="index === files.length - 1" data-testid="proofing-next" @click.stop="go(1)"><VtIcon name="chevron-right" :size="18" /></button>
            </div>
            <p v-if="canPin && !phone" class="pl__keys">{{ t('proofing.keyboard') }}</p>
          </div>

          <!-- Phone (Figma 159:26491): the chosen pin's thread in a bottom sheet. -->
          <section v-if="phone" class="pl__sheet" :aria-label="t('proofing.threads', { count: shown.length })" data-testid="proofing-sheet">
            <form v-if="draft" class="pl__sheet-new" data-testid="proofing-new" @submit.prevent="post">
              <label class="pl__label" for="pl-new">{{ t('proofing.newPin') }}</label>
              <div class="pl__replyform">
                <textarea id="pl-new" ref="composer" v-model="draftText" class="pl__input" rows="1" maxlength="5000" :placeholder="t('proofing.placeholder')" />
                <button type="submit" class="pl__send" :disabled="!draftText.trim() || busy" :aria-label="t('proofing.post')" data-testid="proofing-post"><VtIcon name="send" :size="18" /></button>
              </div>
              <VtButton variant="ghost" size="sm" type="button" class="pl__sheet-cancel" @click="draft = null">{{ t('proofing.cancel') }}</VtButton>
            </form>
            <div v-else-if="sheetPin" class="pl__sheet-pin" :data-testid="`thread-${sheetPin.number}`">
              <div class="pl__sheet-top">
                <span class="pl__num" :data-tone="pinTone(sheetPin)" aria-hidden="true">{{ sheetPin.number }}</span>
                <div class="pl__sheet-text"><RichTextView v-if="sheetPin.comments[0]" :doc="sheetPin.comments[0].body" /></div>
                <button v-if="sheetPin.can.delete" type="button" class="pl__trash" :aria-label="t('proofing.delete')" :title="t('proofing.delete')" :data-testid="`pin-delete-${sheetPin.number}`" @click="confirming = sheetPin"><VtIcon name="trash" :size="16" /></button>
              </div>
              <VtBadge v-if="!sheetPin.resolved && sheetPin.kind !== 'note'" :tone="pinTone(sheetPin)" dot>{{ t(`proofing.kind.${sheetPin.kind}`) }}</VtBadge>
              <p class="pl__meta">{{ t('proofing.byReplies', { name: sheetPin.comments[0]?.author.name || sheetPin.created_by.name, count: repliesOf(sheetPin) }) }}</p>
              <div v-for="c in sheetPin.comments.slice(1)" :key="c.id" class="pl__comment">
                <span class="pl__reply-who"><span>{{ c.author.name }}</span><time :datetime="c.created_at">{{ stamp(c.created_at) }}</time></span>
                <RichTextView :doc="c.body" />
              </div>
              <a v-if="sheetPin.subtask?.id" class="pl__subtask" :href="`/w/${slug}?task=${sheetPin.subtask.id}`"><VtIcon name="branch" :size="14" />{{ sheetPin.subtask.title }}</a>
              <form v-if="sheetPin.can.reply" class="pl__replyform" @submit.prevent="reply(sheetPin)">
                <label class="pl__sr" :for="`pl-reply-${sheetPin.id}`">{{ t('proofing.reply') }}</label>
                <input :id="`pl-reply-${sheetPin.id}`" v-model="replies[sheetPin.id]" class="pl__input" maxlength="5000" :placeholder="t('proofing.replyPlaceholder')" />
                <button type="submit" class="pl__send" :disabled="!replies[sheetPin.id]?.trim()" :aria-label="t('proofing.reply')"><VtIcon name="send" :size="18" /></button>
              </form>
            </div>
            <p v-else class="pl__empty">{{ t('proofing.empty') }}</p>
            <p v-if="canPin" class="pl__meta">{{ t('proofing.phoneHint') }}</p>
          </section>

          <aside v-else class="pl__threads" :aria-label="t('proofing.threads', { count: shown.length })">
            <div class="pl__threads-head">
              <p class="pl__over">{{ t('proofing.threads', { count: shown.length }) }}</p>
              <VtToggle v-model="showResolved" :label="t('proofing.showResolved')" />
            </div>

            <form v-if="draft" class="pl__card is-new" data-testid="proofing-new" @submit.prevent="post">
              <label class="pl__label" for="pl-new">{{ t('proofing.newPin') }}</label>
              <textarea id="pl-new" ref="composer" v-model="draftText" class="pl__text" rows="3" maxlength="5000" :placeholder="t('proofing.placeholder')" @keydown.meta.enter.prevent="post" @keydown.ctrl.enter.prevent="post" />
              <div class="pl__actions">
                <VtButton variant="ghost" size="sm" type="button" @click="draft = null">{{ t('proofing.cancel') }}</VtButton>
                <VtButton size="sm" type="submit" :disabled="!draftText.trim() || busy" data-testid="proofing-post">{{ t('proofing.post') }}</VtButton>
              </div>
            </form>

            <p v-if="!shown.length && !draft" class="pl__empty">{{ t('proofing.empty') }}</p>
            <ul class="pl__list">
              <li
                v-for="p in shown"
                :key="p.id"
                class="pl__card"
                :class="{ 'is-active': active === p.id }"
                :data-testid="`thread-${p.number}`"
                @mouseenter="active = p.id"
                @mouseleave="active = null"
                @focusin="active = p.id"
              >
                <div class="pl__who">
                  <span class="pl__num" :data-tone="pinTone(p)" aria-hidden="true">{{ p.number }}</span>
                  <VtAvatar :name="p.comments[0]?.author.name || p.created_by.name" size="xs" alt="" />
                  <span class="pl__author">{{ p.comments[0]?.author.name || p.created_by.name }}</span>
                  <span class="pl__spacer" />
                  <VtBadge v-if="p.resolved" tone="success" dot>{{ t('proofing.resolved') }}</VtBadge>
                  <VtBadge v-else-if="p.kind !== 'note'" :tone="pinTone(p)" dot :data-testid="`pin-kind-${p.number}`">{{ t(`proofing.kind.${p.kind}`) }}</VtBadge>
                  <VtMenu v-if="p.can.resolve && !p.resolved" :items="markItems(p)" :label="t('proofing.pinMenu', { number: p.number })" align="end" @select="(i: VtMenuItem) => onMark(p, i.key)">
                    <template #trigger="slot"><button type="button" class="pl__more" v-bind="slot" :aria-label="t('proofing.pinMenu', { number: p.number })" :title="t('proofing.pinMenu', { number: p.number })" :data-testid="`pin-menu-${p.number}`"><VtIcon name="more" :size="16" /></button></template>
                  </VtMenu>
                </div>
                <div v-for="c in p.comments" :key="c.id" class="pl__comment">
                  <span v-if="c !== p.comments[0]" class="pl__reply-who"><span>{{ c.author.name }}</span><time :datetime="c.created_at">{{ stamp(c.created_at) }}</time></span>
                  <RichTextView :doc="c.body" />
                </div>
                <a v-if="p.subtask?.id" class="pl__subtask" :href="`/w/${slug}?task=${p.subtask.id}`"><VtIcon name="branch" :size="14" />{{ p.subtask.title }}</a>
                <div v-if="active === p.id || p.can.reply" class="pl__actions">
                  <VtButton v-if="p.can.resolve" variant="secondary" size="sm" :icon="p.resolved ? 'refresh' : 'check'" :data-testid="`pin-resolve-${p.number}`" @click="resolve(p)">{{ t(p.resolved ? 'proofing.reopen' : 'proofing.resolve') }}</VtButton>
                  <VtButton v-if="p.can.subtask && !p.subtask?.id" variant="ghost" size="sm" icon="branch" :data-testid="`pin-subtask-${p.number}`" @click="subtask(p)">{{ t('proofing.makeSubtask') }}</VtButton>
                  <VtButton v-if="p.can.delete" variant="ghost" size="sm" icon="trash" :aria-label="t('proofing.delete')" :title="t('proofing.delete')" :data-testid="`pin-delete-${p.number}`" @click="confirming = p" />
                </div>
                <form v-if="p.can.reply" class="pl__replyform" @submit.prevent="reply(p)">
                  <label class="pl__sr" :for="`pl-reply-${p.id}`">{{ t('proofing.reply') }}</label>
                  <input :id="`pl-reply-${p.id}`" v-model="replies[p.id]" class="pl__input" maxlength="5000" :placeholder="t('proofing.replyPlaceholder')" />
                  <VtButton variant="ghost" size="sm" type="submit" :disabled="!replies[p.id]?.trim()">{{ t('proofing.reply') }}</VtButton>
                </form>
              </li>
            </ul>
          </aside>
        </div>
      </div>

      <VtModal :open="confirming !== null" :title="t('proofing.deleteTitle', { number: confirming?.number ?? 0 })" :close-label="t('proofing.cancel')" @update:open="(v: boolean) => { if (!v) confirming = null }">
        <p v-if="confirming && repliesOf(confirming) > 0" class="pl__confirm" data-testid="pin-delete-confirm">{{ t('proofing.deleteBody', { count: repliesOf(confirming) }) }}</p>
        <div class="pl__confirm-actions">
          <VtButton variant="ghost" size="sm" @click="confirming = null">{{ t('proofing.cancel') }}</VtButton>
          <VtButton variant="danger" size="sm" icon="trash" data-testid="pin-delete-yes" @click="remove">{{ t('proofing.deleteYes') }}</VtButton>
        </div>
      </VtModal>
    </div>
  </Teleport>
</template>

<style scoped>
.pl {
  position: fixed;
  inset: 0;
  z-index: var(--vt-z-modal);
  display: grid;
  background: color-mix(in srgb, var(--vt-bg-base) 88%, transparent);
}
.pl__in {
  display: grid;
  grid-template-rows: auto 1fr;
  gap: var(--vt-space-4);
  min-height: 0;
  padding: var(--vt-space-8) var(--vt-space-10);
  outline: none;
  overflow: auto;
}
.pl__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.pl__name {
  margin: 0;
  font: var(--vt-type-body-s-medium);
  overflow-wrap: anywhere;
}
.pl__spacer {
  flex: 1;
}
.pl__body {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(min(100%, calc(var(--vt-space-14) * 6)), 1fr);
  align-items: start;
  gap: var(--vt-space-10);
  min-height: 0;
}
.pl__stage {
  display: grid;
  gap: var(--vt-space-2);
  min-width: 0;
}
.pl__frame {
  position: relative;
  justify-self: start;
  max-width: 100%;
  border-radius: var(--vt-radius-md);
  line-height: 0;
}
.pl__frame.can-pin {
  cursor: crosshair;
}
.pl__img {
  display: block;
  width: 100%;
  height: auto;
  border-radius: var(--vt-radius-md);
  image-rendering: auto;
  user-select: none;
}
.pl__stage {
  position: relative;
}
/* Figma 159:26541: the fill says the state; the number is always dark (bg/base, ≥ 5.4:1). */
.pl__pin,
.pl__num {
  --pin: var(--vt-accent);
  display: inline-grid;
  place-items: center;
  padding: 0;
  border-radius: var(--vt-radius-full);
  background: var(--pin);
  color: var(--vt-bg-base);
  font: var(--vt-type-caption);
  font-weight: 600;
  line-height: 1;
}
[data-tone='danger'] {
  --pin: var(--vt-status-danger);
}
[data-tone='info'] {
  --pin: var(--vt-status-info);
}
[data-tone='success'] {
  --pin: var(--vt-status-success);
}
.pl__pin {
  position: absolute;
  width: calc(var(--vt-space-6) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-6) + var(--vt-space-1) / 2);
  border: 2px solid var(--vt-bg-base);
  transform: translate(-50%, -50%);
  cursor: pointer;
}
.pl__pin.is-active,
.pl__pin:focus-visible {
  outline: 3px solid var(--vt-text-primary);
  outline-offset: 1px;
}
.pl__pin.is-draft {
  border: 2px dashed var(--vt-accent);
  background: var(--vt-accent-soft);
  color: var(--vt-accent);
  pointer-events: none;
}
/* ‹ › over the image (Figma 159:26491), on desktop too. */
.pl__nav {
  position: absolute;
  top: 50%;
  display: inline-grid;
  place-items: center;
  width: calc(var(--vt-space-8) + var(--vt-space-1));
  height: calc(var(--vt-space-8) + var(--vt-space-1));
  padding: 0;
  border: 0;
  border-radius: var(--vt-radius-full);
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
  transform: translateY(-50%);
  cursor: pointer;
}
.pl__nav.is-prev {
  left: var(--vt-space-2);
}
.pl__nav.is-prev .vt-icon {
  transform: rotate(180deg);
}
.pl__nav.is-next {
  right: var(--vt-space-2);
}
.pl__nav:disabled {
  opacity: 0.4;
  cursor: default;
}
.pl__nav:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.pl__keys {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.pl__threads {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-width: 0;
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.pl__threads-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
}
.pl__over {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.pl__empty {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.pl__list {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.pl__card {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.pl__card.is-active,
.pl__card.is-new {
  border-color: var(--vt-accent);
  background: var(--vt-surface-2);
}
.pl__who {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.pl__num {
  flex: none;
  width: var(--vt-space-5);
  height: var(--vt-space-5);
}
.pl__author {
  font: var(--vt-type-body-s-medium);
}
.pl__comment {
  display: grid;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.pl__reply-who {
  display: flex;
  gap: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.pl__subtask {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-accent-hover);
  font: var(--vt-type-caption);
}
.pl__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.pl__label {
  font: var(--vt-type-body-s-medium);
}
.pl__text,
.pl__input {
  width: 100%;
  min-width: 0;
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  font-family: var(--vt-font-body);
  resize: vertical;
}
.pl__text:focus-visible,
.pl__input:focus-visible {
  border-color: var(--vt-accent);
  outline: none;
}
.pl__replyform {
  display: flex;
  gap: var(--vt-space-2);
}
.pl__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}
.pl__more,
.pl__trash,
.pl__send {
  display: inline-grid;
  place-items: center;
  flex: none;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  padding: 0;
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.pl__trash {
  color: var(--vt-status-danger);
}
.pl__send {
  width: var(--vt-space-10);
  height: var(--vt-space-10);
  color: var(--vt-accent-hover);
}
.pl__send:disabled {
  color: var(--vt-text-secondary);
  cursor: default;
}
.pl__more:hover,
.pl__trash:hover,
.pl__send:not(:disabled):hover {
  background: var(--vt-surface-hover);
}
.pl__confirm {
  margin: 0 0 var(--vt-space-4);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.pl__confirm-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--vt-space-2);
}
/* Phone (Figma 159:26491): full screen — the image, then the bottom sheet. */
.pl.is-phone {
  background: var(--vt-bg-base);
}
.is-phone .pl__in {
  grid-template-rows: auto auto 1fr;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2) 0 0;
}
.is-phone .pl__head {
  flex-wrap: nowrap;
  padding: 0 var(--vt-space-2);
}
.is-phone .pl__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.is-phone .pl__body {
  display: contents;
}
.is-phone .pl__stage {
  display: grid;
  place-items: center;
  min-height: calc(var(--vt-space-14) * 6);
  padding: var(--vt-space-4) var(--vt-space-12);
  background: var(--vt-surface-2);
}
.is-phone .pl__frame {
  justify-self: center;
}
.pl__sheet {
  display: grid;
  align-content: start;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3) var(--vt-space-4) var(--vt-space-6);
  border-radius: var(--vt-radius-xl) var(--vt-radius-xl) 0 0;
  background: var(--vt-surface-1);
}
.pl__sheet-pin,
.pl__sheet-new {
  display: grid;
  gap: var(--vt-space-2);
}
.pl__sheet-top {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.pl__sheet-text {
  flex: 1;
  min-width: 0;
  font: var(--vt-type-body-s-medium);
}
.pl__sheet-text :deep(p) {
  margin: 0;
}
.pl__sheet-cancel {
  justify-self: start;
}
.pl__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.is-phone .pl__replyform {
  align-items: center;
}
.is-phone .pl__input {
  min-height: var(--vt-space-10);
}
@media (max-width: 900px) {
  .pl__in {
    padding: var(--vt-space-4);
  }
  .pl__body {
    grid-template-columns: 1fr;
    gap: var(--vt-space-4);
  }
}
</style>
