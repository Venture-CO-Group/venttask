<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { VtBadge, VtIcon, VtInput, VtModal } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { moveTarget, NAME_MAX, type SavedView } from './savedViews'

/**
 * M7.3 (Figma 168:26899, dev note 4): "Manage views" — the views this person may change (their
 * personal ones; the shared ones too as an editor). Inline rename (Enter saves, Esc cancels),
 * reorder inside its group by dragging the handle (mouse at once, touch after a long press) or with
 * ↑ / ↓ on the focused handle (frontend rule: every drag has a keyboard way), delete → Undo toast.
 */
const props = defineProps<{ open: boolean; views: SavedView[] }>()
const emit = defineEmits<{
  close: []
  rename: [id: string, name: string]
  move: [id: string, target: { after_id: string } | { before_id: string }]
  remove: [id: string]
}>()
const { t } = useI18n()

/** Shared first, then personal (Figma 168:26899). */
const rows = computed(() => [...props.views.filter((v) => v.can_edit && v.shared), ...props.views.filter((v) => v.can_edit && !v.shared)])

const editing = ref<string | null>(null)
const draft = ref('')
async function startRename(view: SavedView) {
  editing.value = view.id
  draft.value = view.name
  await nextTick()
  document.querySelector<HTMLInputElement>(`[data-rename="${view.id}"] input, input[data-rename="${view.id}"]`)?.focus()
}
const draftValid = computed(() => {
  const n = [...draft.value.trim()].length
  return n >= 1 && n <= NAME_MAX
})
function commit(view: SavedView) {
  if (editing.value !== view.id) return
  editing.value = null
  if (draftValid.value && draft.value.trim() !== view.name) emit('rename', view.id, draft.value.trim())
}
function renameKey(event: KeyboardEvent, view: SavedView) {
  if (event.key === 'Enter') {
    event.preventDefault()
    commit(view)
  } else if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation() // the dialog stays open
    editing.value = null
  }
}

const announce = ref('')
function said(view: SavedView, list: SavedView[]) {
  const group = list.filter((v) => v.shared === view.shared)
  announce.value = t('savedViews.manage.moved', { name: view.name, position: group.findIndex((v) => v.id === view.id) + 1, total: group.length })
}
function handleKey(event: KeyboardEvent, view: SavedView) {
  if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return
  event.preventDefault()
  const target = moveTarget(rows.value, view.id, event.key === 'ArrowUp' ? -1 : 1)
  if (!target) return
  emit('move', view.id, target)
  void nextTick(() => {
    said(view, rows.value)
    document.querySelector<HTMLElement>(`[data-sv-handle="${view.id}"]`)?.focus()
  })
}

// ---- pointer reorder (the AssigneesPicker's way) --------------------------------------------------
const dragging = ref<string | null>(null)
const over = ref<string | null>(null)
let pressTimer: ReturnType<typeof setTimeout> | undefined
function startDrag(event: PointerEvent, view: SavedView) {
  if (event.button !== 0) return
  const handle = event.currentTarget as HTMLElement
  const begin = () => {
    dragging.value = view.id
    try {
      handle.setPointerCapture(event.pointerId)
    } catch {
      // A synthetic or already-ended pointer: the drag still follows the moves it gets.
    }
  }
  if (event.pointerType === 'touch') {
    clearTimeout(pressTimer)
    pressTimer = setTimeout(begin, 400)
  } else {
    event.preventDefault()
    begin()
  }
}
function overDrag(event: PointerEvent) {
  if (!dragging.value) {
    clearTimeout(pressTimer)
    return
  }
  event.preventDefault()
  const id = document.elementFromPoint(event.clientX, event.clientY)?.closest<HTMLElement>('[data-sv-row]')?.dataset.svRow ?? null
  const from = rows.value.find((v) => v.id === dragging.value)
  const to = rows.value.find((v) => v.id === id)
  // Only inside its own group: a personal view never lands among the shared ones.
  over.value = to && from && to.shared === from.shared && to.id !== from.id ? to.id : null
}
function endDrag() {
  clearTimeout(pressTimer)
  const id = dragging.value
  const to = over.value
  dragging.value = null
  over.value = null
  if (!id || !to) return
  const list = rows.value
  const target = list.findIndex((v) => v.id === to) < list.findIndex((v) => v.id === id) ? { before_id: to } : { after_id: to }
  emit('move', id, target)
  const view = list.find((v) => v.id === id)
  if (view) void nextTick(() => said(view, rows.value))
}
onBeforeUnmount(() => clearTimeout(pressTimer))
</script>

<template>
  <VtModal :open="open" :title="t('savedViews.manage.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <div class="mv" data-testid="manage-views-dialog">
      <ol v-if="rows.length > 0" class="mv__list">
        <li
          v-for="v in rows"
          :key="v.id"
          class="mv__row"
          :class="{ 'is-dragging': dragging === v.id, 'is-over': over === v.id }"
          :data-sv-row="v.id"
          data-testid="manage-view-row"
        >
          <button
            type="button"
            class="mv__icon mv__handle"
            :data-sv-handle="v.id"
            :aria-label="t('savedViews.manage.handle', { name: v.name })"
            aria-describedby="mv-hint"
            data-testid="manage-view-handle"
            @keydown="handleKey($event, v)"
            @pointerdown="startDrag($event, v)"
            @pointermove="overDrag"
            @pointerup="endDrag"
            @pointercancel="endDrag"
            @contextmenu.prevent
          >
            <VtIcon name="more" :size="14" />
          </button>
          <template v-if="editing === v.id">
            <VtInput
              v-model="draft"
              class="mv__input"
              :invalid="!draftValid"
              :data-rename="v.id"
              maxlength="80"
              :aria-label="t('savedViews.manage.nameLabel', { name: v.name })"
              data-testid="manage-view-input"
              @keydown="renameKey($event, v)"
              @blur="commit(v)"
            />
          </template>
          <template v-else>
            <span class="mv__name">{{ v.name }}</span>
            <VtBadge :tone="v.shared ? 'accent' : 'neutral'" :dot="false">{{ v.shared ? t('savedViews.manage.shared') : t('savedViews.manage.personal') }}</VtBadge>
            <button type="button" class="mv__icon" :aria-label="t('savedViews.manage.rename', { name: v.name })" data-testid="manage-view-rename" @click="startRename(v)"><VtIcon name="edit" :size="14" /></button>
            <button type="button" class="mv__icon" :aria-label="t('savedViews.manage.delete', { name: v.name })" data-testid="manage-view-delete" @click="emit('remove', v.id)"><VtIcon name="trash" :size="14" /></button>
          </template>
        </li>
      </ol>
      <p v-else class="mv__hint">{{ t('savedViews.manage.empty') }}</p>
      <p id="mv-hint" class="mv__hint">{{ t('savedViews.manage.hint') }}</p>
      <span class="mv__sr" aria-live="polite">{{ announce }}</span>
    </div>
  </VtModal>
</template>

<style scoped>
.mv {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}
.mv__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}
.mv__row {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-height: calc(var(--vt-space-8) + var(--vt-space-1) * 1.5);
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-surface-2);
}
.mv__row.is-dragging {
  opacity: 0.6;
}
.mv__row.is-over {
  box-shadow: inset 0 0 0 1px var(--vt-accent-line);
}
.mv__name {
  flex: 1;
  min-width: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  overflow-wrap: anywhere;
}
.mv__input {
  flex: 1;
  min-width: 0;
}
.mv__icon {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.mv__handle {
  cursor: grab;
  touch-action: none;
}
.mv__icon:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.mv__icon:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 1px;
}
.mv__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.mv__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
