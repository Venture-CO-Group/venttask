<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { VtBadge, VtButton, VtCheckbox, VtIcon } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import { awayBadge } from '@/settings/away'
import { assignMe, MAX_ASSIGNEES, moveAssignee, moveAssigneeTo, namesOf, removeAssignee, toggleAssignee } from '../assignees'
import type { Member } from '../types'

/**
 * M7.2a (Figma 182:28549, 182:28632, 182:28818): the multi-select assignee picker. Search; ASSIGNED in
 * order (the first is the primary — accent row and "Primary" badge), each row with a drag handle and
 * Remove; PROJECT MEMBERS with checkboxes (ticking adds at the end); Assign to me, Clear all. Every
 * change is emitted at once as the whole new list (the parent saves it optimistically, If-Match).
 *
 * Reorder: drag the handle (mouse at once, touch after a long press) — or from the keyboard, Alt+↑/↓
 * on a row, or ↑/↓ on the focused handle (frontend rule: every drag has a keyboard equivalent).
 * Private project (rule 2): `blocked` people are listed but disabled, with a lock note.
 */
const props = defineProps<{
  assignees: string[]
  members: Member[]
  me?: string
  /** Subs that may not be assigned here (not a member of this private project). */
  blocked?: string[]
  /** The phone sheet's wording (long-press). */
  phone?: boolean
}>()
const emit = defineEmits<{ change: [list: string[]] }>()
const { t, locale } = useI18n()
const lang = () => (locale.value === PSEUDO_LOCALE ? 'en' : locale.value)

const query = ref('')
const input = ref<HTMLInputElement>()
onMounted(() => {
  if (!props.phone) void nextTick(() => input.value?.focus())
})

const selected = computed(() => namesOf(props.assignees, props.members, t('lanes.formerMember')))
const isBlocked = (sub: string) => props.blocked?.includes(sub) ?? false
const full = computed(() => props.assignees.length >= MAX_ASSIGNEES)
const others = computed(() => {
  const q = query.value.trim().toLocaleLowerCase()
  const list = props.members.filter((m) => !props.assignees.includes(m.sub) && (q === '' || m.name.toLocaleLowerCase().includes(q)))
  // Me first, then the people who can be assigned, then the locked ones.
  return [...list].sort((a, b) => Number(b.sub === props.me) - Number(a.sub === props.me) || Number(isBlocked(a.sub)) - Number(isBlocked(b.sub)))
})
const anyBlockedShown = computed(() => others.value.some((m) => isBlocked(m.sub)))
const canAssignMe = computed(() => !!props.me && !props.assignees.includes(props.me) && !full.value && !isBlocked(props.me) && props.members.some((m) => m.sub === props.me))
const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => Array.from(w)[0]?.toUpperCase()).join('') || '?'
const roleOf = (m: Member) => (m.role === 'guest' ? t('workspace.role.guest') : null)

// ---- writes ------------------------------------------------------------------------------------
const announce = ref('')
function change(list: string[]) {
  emit('change', list)
}
function tick(sub: string) {
  if (isBlocked(sub)) return
  const next = toggleAssignee(props.assignees, sub)
  if (next !== props.assignees) change(next)
}
function remove(sub: string) {
  change(removeAssignee(props.assignees, sub))
}

// ---- keyboard reorder --------------------------------------------------------------------------
async function move(sub: string, by: -1 | 1) {
  const next = moveAssignee(props.assignees, sub, by)
  if (next === props.assignees) return
  change(next)
  const name = selected.value.find((p) => p.sub === sub)?.name ?? ''
  announce.value = t('project.assignees.moved', { name, position: next.indexOf(sub) + 1, count: next.length })
  // The moved row keeps the focus (its handle) so the next arrow moves it again.
  await nextTick()
  ;[...document.querySelectorAll<HTMLElement>('[data-assignee-handle]')].find((el) => el.dataset.assigneeHandle === sub)?.focus()
}
function rowKey(event: KeyboardEvent, sub: string) {
  if (!event.altKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return
  event.preventDefault()
  void move(sub, event.key === 'ArrowUp' ? -1 : 1)
}
function handleKey(event: KeyboardEvent, sub: string) {
  if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return
  event.preventDefault()
  event.stopPropagation()
  void move(sub, event.key === 'ArrowUp' ? -1 : 1)
}

// ---- pointer reorder: mouse at once, touch after a long press (Figma 182:28818) -----------------
const dragging = ref<string | null>(null)
let order: string[] = []
let pressTimer: ReturnType<typeof setTimeout> | undefined
function startDrag(event: PointerEvent, sub: string) {
  if (event.button !== 0) return
  const handle = event.currentTarget as HTMLElement
  const begin = () => {
    dragging.value = sub
    order = [...props.assignees]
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
    // A touch that moves before the long press is a scroll, not a drag.
    clearTimeout(pressTimer)
    return
  }
  event.preventDefault()
  const target = document.elementFromPoint(event.clientX, event.clientY)?.closest<HTMLElement>('[data-assignee-row]')?.dataset.assigneeRow
  if (target && target !== dragging.value) order = moveAssigneeTo(order, dragging.value, target)
  previewOrder.value = order
}
function endDrag() {
  clearTimeout(pressTimer)
  const sub = dragging.value
  dragging.value = null
  previewOrder.value = null
  if (sub && order.some((s, i) => s !== props.assignees[i])) {
    change(order)
    const name = selected.value.find((p) => p.sub === sub)?.name ?? ''
    announce.value = t('project.assignees.moved', { name, position: order.indexOf(sub) + 1, count: order.length })
  }
}
onBeforeUnmount(() => clearTimeout(pressTimer))
/** While dragging, the rows show the order the drop would give. */
const previewOrder = ref<string[] | null>(null)
const shown = computed(() => (previewOrder.value ? previewOrder.value.map((sub) => selected.value.find((p) => p.sub === sub)!).filter(Boolean) : selected.value))
</script>

<template>
  <div class="ap" :class="{ 'is-phone': phone }" data-testid="assignees-picker">
    <label class="ap__search">
      <VtIcon name="search" :size="16" />
      <input ref="input" v-model="query" type="search" :placeholder="t('project.panel.searchPeople')" :aria-label="t('project.panel.searchPeople')" />
    </label>

    <template v-if="shown.length > 0">
      <p v-if="!phone" class="ap__overline" aria-hidden="true">{{ t('project.assignees.assigned', { count: shown.length }) }}</p>
      <ol class="ap__selected" :aria-label="t('project.assignees.assigned', { count: shown.length })" data-testid="assignees-selected">
        <li
          v-for="(p, index) in shown"
          :key="p.sub"
          class="ap__row"
          :class="{ 'is-primary': index === 0, 'is-dragging': dragging === p.sub }"
          :data-assignee-row="p.sub"
          data-testid="assignee-row"
          @keydown="rowKey($event, p.sub)"
        >
          <button
            type="button"
            class="ap__handle"
            :data-assignee-handle="p.sub"
            :aria-label="t('project.assignees.handle', { name: p.name })"
            :aria-describedby="`ap-hint`"
            data-testid="assignee-handle"
            @keydown="handleKey($event, p.sub)"
            @pointerdown="startDrag($event, p.sub)"
            @pointermove="overDrag"
            @pointerup="endDrag"
            @pointercancel="endDrag"
            @contextmenu.prevent
          >
            <VtIcon name="more" :size="12" />
          </button>
          <span class="ap__avatar" aria-hidden="true">{{ initials(p.name) }}</span>
          <span class="ap__name">{{ p.name }}</span>
          <VtBadge v-if="index === 0" tone="accent" :dot="false" data-testid="assignee-primary">{{ t('project.assignees.primary') }}</VtBadge>
          <span class="ap__moves">
            <button type="button" class="ap__icon ap__move" :disabled="index === 0" :aria-label="t('project.assignees.moveUp', { name: p.name })" @click="move(p.sub, -1)"><VtIcon name="chevron-down" :size="12" class="ap__up" /></button>
            <button type="button" class="ap__icon ap__move" :disabled="index === shown.length - 1" :aria-label="t('project.assignees.moveDown', { name: p.name })" @click="move(p.sub, 1)"><VtIcon name="chevron-down" :size="12" /></button>
          </span>
          <button type="button" class="ap__icon" :aria-label="t('project.assignees.remove', { name: p.name })" data-testid="assignee-remove" @click="remove(p.sub)"><VtIcon name="x" :size="14" /></button>
        </li>
      </ol>
      <p id="ap-hint" class="ap__hint">{{ t(phone ? 'project.assignees.sheetHint' : 'project.assignees.dragHint') }}</p>
      <hr class="ap__divider" />
    </template>

    <p class="ap__overline">{{ t('project.assignees.members') }}</p>
    <ul class="ap__members" data-testid="assignees-members">
      <li v-for="m in others" :key="m.sub" class="ap__member" :class="{ 'is-blocked': isBlocked(m.sub) }" data-testid="assignee-option" :data-sub="m.sub">
        <VtCheckbox :model-value="false" :disabled="isBlocked(m.sub) || full" @update:model-value="tick(m.sub)">
          <span class="ap__option">
            <span class="ap__avatar" aria-hidden="true">{{ initials(m.name) }}</span>
            <span class="ap__who">
              <span class="ap__name">{{ m.sub === me ? t('project.panel.me', { name: m.name }) : m.name }}</span>
              <span v-if="isBlocked(m.sub)" class="ap__meta">{{ t('project.assignees.notMember') }}</span>
              <span v-else-if="m.away" class="ap__meta ap__away"><VtIcon name="calendar" :size="12" />{{ awayBadge(t, lang(), m.away) }}</span>
              <span v-else-if="roleOf(m)" class="ap__meta">{{ roleOf(m) }}</span>
            </span>
          </span>
        </VtCheckbox>
        <VtIcon v-if="isBlocked(m.sub)" name="lock" :size="12" class="ap__lock" />
      </li>
      <li v-if="others.length === 0" class="ap__empty">{{ t('project.panel.noPeople') }}</li>
    </ul>
    <p v-if="anyBlockedShown" class="ap__note" data-testid="assignees-private-note"><VtIcon name="lock" :size="12" />{{ t('project.assignees.privateNote') }}</p>
    <p v-if="full" class="ap__note" role="status" data-testid="assignees-max">{{ t('project.assignees.max', { max: MAX_ASSIGNEES }) }}</p>

    <div class="ap__foot">
      <VtButton v-if="!phone" variant="ghost" size="sm" icon="user" :disabled="!canAssignMe" data-testid="assign-me" @click="change(assignMe(assignees, me!))">{{ t('project.assignees.assignMe') }}</VtButton>
      <span class="ap__grow" />
      <VtButton v-if="!phone" variant="ghost" size="sm" icon="x" :disabled="assignees.length === 0" data-testid="assignees-clear" @click="change([])">{{ t('project.assignees.clearAll') }}</VtButton>
    </div>
    <span class="ap__sr" aria-live="polite">{{ announce }}</span>
  </div>
</template>

<style scoped>
.ap {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  width: min(calc(var(--vt-space-14) * 6.75), 100%);
}
.ap.is-phone {
  width: 100%;
  gap: var(--vt-space-2);
}
.ap__search {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-10);
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-tertiary);
}
.ap__search input {
  flex: 1;
  min-width: 0;
  border: 0;
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  outline: none;
}
.ap__overline {
  margin: var(--vt-space-1) 0 0;
  /* text/secondary, not Figma's text/tertiary: tertiary on surface/1 is 3.3:1 (AA, as H43). */
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}
.ap__selected,
.ap__members {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.ap__members {
  max-height: calc(var(--vt-space-14) * 4);
  overflow: auto;
}
.ap__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: calc(var(--vt-space-8) + var(--vt-space-1));
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.ap__row.is-primary {
  background: var(--vt-accent-soft);
}
.ap__row.is-dragging {
  opacity: 0.6;
}
.ap__handle {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-5);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-tertiary);
  cursor: grab;
  touch-action: none;
}
/* Phone: a 24 × 24 target (WCAG 2.5.8). */
@media (max-width: 640px) {
  .ap__handle {
    width: var(--vt-space-6);
  }
}
.ap__handle:focus-visible,
.ap__icon:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 1px;
}
.ap__avatar {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
  font: var(--vt-type-mono-s);
}
.ap__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.ap__moves {
  display: inline-flex;
}
.ap__icon {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.ap__icon:hover {
  background: var(--vt-surface-hover);
}
.ap__icon:disabled {
  opacity: 0.35;
  cursor: default;
}
/* The move buttons are the keyboard / screen-reader way; the mouse drags (Figma shows the handle).
   Full 24 px targets (WCAG 2.5.8). */
.ap__row:not(:focus-within):not(:hover) .ap__moves {
  opacity: 0;
}
.ap__up {
  transform: rotate(180deg);
}
.ap__hint,
.ap__note {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0 var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ap__divider {
  width: 100%;
  margin: var(--vt-space-1) 0;
  border: 0;
  border-top: 1px solid var(--vt-border-subtle);
}
.ap__member {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-10);
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
}
.ap__member:hover:not(.is-blocked) {
  background: var(--vt-surface-hover);
}
.ap__member :deep(.vt-check) {
  flex: 1;
  min-width: 0;
}
.ap__member :deep(.vt-check__label) {
  flex: 1;
  min-width: 0;
}
.ap__option {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.ap__who {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.ap__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ap__away {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-status-warning);
}
.ap__member.is-blocked .ap__avatar,
.ap__member.is-blocked .ap__who {
  opacity: 0.4;
}
.ap__lock {
  flex: none;
  color: var(--vt-text-tertiary);
}
.ap__empty {
  padding: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ap__foot {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.ap__grow {
  flex: 1;
}
.ap__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
@media (prefers-reduced-motion: no-preference) {
  .ap__moves {
    transition: opacity var(--vt-motion-fast-duration) var(--vt-motion-fast-easing);
  }
}
</style>
