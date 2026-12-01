<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { VtBadge, VtIcon } from '@venture-co-group/ui'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'

/**
 * The one right-click menu of the app (M6.0 B9 skeleton, Figma 129:12777), mounted once in the shell
 * and opened through useContextMenu. On the shared menu surface (app.css `.menu-surface`), teleported
 * to body, kept inside the viewport. Keyboard: ↑ ↓ Home End move, → / Enter open a submenu, ← closes
 * it, Enter / Space choose, Esc closes and returns focus to the row. A submenu opens on hover after
 * 120 ms and flips to the left when there is no room on the right.
 * Stays local on purpose (H48, venture-ui 2.5.0): VtMenu is anchored to its own trigger and its items
 * carry no icon, shortcut hint, meta value, divider, section heading, header block or testid, none of
 * which the app's menus can drop; a right-click menu sits at the pointer, not at a trigger.
 */
const { state, close } = useContextMenu()

const root = ref<HTMLElement>()
const subRoot = ref<HTMLElement>()
const pos = ref({ left: 0, top: 0 })
const sub = ref<{ item: ContextMenuItem; left: number; top: number } | null>(null)
const subPos = ref({ left: 0, top: 0 })
const MARGIN = 8
const HOVER_MS = 120
let hoverTimer: ReturnType<typeof setTimeout> | undefined

const rows = (el: HTMLElement | undefined) => [...(el?.querySelectorAll<HTMLElement>(':scope > [role^="menuitem"]') ?? [])]
const isChoice = computed(() => sub.value?.item.children?.some((c) => c.checked !== undefined) ?? false)

function clamp(left: number, top: number, el: HTMLElement | undefined) {
  const box = el?.getBoundingClientRect()
  const width = box?.width ?? 0
  const height = box?.height ?? 0
  return {
    left: Math.max(MARGIN, Math.min(left, window.innerWidth - MARGIN - width)),
    top: Math.max(MARGIN, Math.min(top, window.innerHeight - MARGIN - height)),
  }
}

watch(
  () => state.open,
  async (open) => {
    sub.value = null
    if (!open) return document.removeEventListener('pointerdown', onOutside, true)
    pos.value = { left: state.x, top: state.y }
    await nextTick()
    // `end`: anchored by its right edge (the avatar menu under its button).
    const left = state.align === 'end' ? state.x - (root.value?.getBoundingClientRect().width ?? 0) : state.x
    pos.value = clamp(left, state.y, root.value)
    rows(root.value)[0]?.focus()
    document.addEventListener('pointerdown', onOutside, true)
  },
)
onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', onOutside, true)
  clearTimeout(hoverTimer)
})

function onOutside(event: Event) {
  const target = event.target as Node
  if (root.value?.contains(target) || subRoot.value?.contains(target)) return
  close()
}

async function openSub(item: ContextMenuItem, row: HTMLElement, focus: boolean) {
  clearTimeout(hoverTimer)
  if (sub.value?.item.key === item.key) {
    if (focus) rows(subRoot.value)[0]?.focus()
    return
  }
  const box = row.getBoundingClientRect()
  sub.value = { item, left: box.right + 4, top: box.top - MARGIN }
  subPos.value = { left: box.right + 4, top: box.top - MARGIN }
  await nextTick()
  const width = subRoot.value?.getBoundingClientRect().width ?? 0
  // No room on the right: open to the left of the menu.
  const left = box.right + 4 + width > window.innerWidth - MARGIN ? (root.value?.getBoundingClientRect().left ?? box.left) - 4 - width : box.right + 4
  subPos.value = clamp(left, box.top - MARGIN, subRoot.value)
  if (focus) rows(subRoot.value)[0]?.focus()
}

const keepSub = () => clearTimeout(hoverTimer)

function closeSub(focusParent: boolean) {
  const key = sub.value?.item.key
  sub.value = null
  if (focusParent && key) rows(root.value).find((r) => r.dataset.key === key)?.focus()
}

function finish() {
  const origin = close()
  if (origin && document.contains(origin)) origin.focus()
}

function choose(item: ContextMenuItem) {
  if (item.disabled) return
  const onSelect = state.onSelect
  finish()
  onSelect?.(item)
}

function hover(item: ContextMenuItem, event: MouseEvent) {
  clearTimeout(hoverTimer)
  const row = event.currentTarget as HTMLElement
  hoverTimer = setTimeout(() => {
    if (item.children?.length) void openSub(item, row, false)
    else if (sub.value) closeSub(false)
  }, HOVER_MS)
}

function move(list: HTMLElement[], by: number | 'first' | 'last') {
  const at = list.indexOf(document.activeElement as HTMLElement)
  const next = by === 'first' ? 0 : by === 'last' ? list.length - 1 : (at + by + list.length) % list.length
  list[next]?.focus()
}

function onKey(event: KeyboardEvent, inSub: boolean) {
  const list = rows(inSub ? subRoot.value : root.value)
  const items = inSub ? (sub.value?.item.children ?? []) : state.items
  const current = items.find((i) => i.key === (document.activeElement as HTMLElement | null)?.dataset.key)
  const handled = () => {
    event.preventDefault()
    event.stopPropagation()
  }
  if (event.key === 'ArrowDown') move(list, 1)
  else if (event.key === 'ArrowUp') move(list, -1)
  else if (event.key === 'Home') move(list, 'first')
  else if (event.key === 'End') move(list, 'last')
  else if (event.key === 'ArrowRight' && !inSub && current?.children?.length) void openSub(current, document.activeElement as HTMLElement, true)
  else if (event.key === 'ArrowLeft' && inSub) closeSub(true)
  else if (event.key === 'Escape') {
    if (inSub) closeSub(true)
    else finish()
  } else if ((event.key === 'Enter' || event.key === ' ') && current) {
    if (current.children?.length) void openSub(current, document.activeElement as HTMLElement, true)
    else choose(current)
  } else if (event.key === 'Tab') {
    close()
    return
  } else return
  handled()
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="state.open"
      ref="root"
      class="menu-surface ctx"
      role="menu"
      data-testid="context-menu"
      :aria-label="state.label ?? undefined"
      :style="{ left: `${pos.left}px`, top: `${pos.top}px` }"
      @keydown="onKey($event, false)"
      @contextmenu.prevent
    >
      <div v-if="state.header" class="ctx__header" role="presentation">
        <p class="menu-surface__heading ctx__title">{{ state.header.title }}</p>
        <p v-if="state.header.subtitle" class="ctx__subtitle">{{ state.header.subtitle }}</p>
        <VtBadge v-if="state.header.badge" tone="warning" dot class="ctx__badge" data-testid="context-menu-badge">{{ state.header.badge }}</VtBadge>
      </div>
      <template v-for="item in state.items" :key="item.key">
        <hr v-if="item.divider" class="menu-surface__divider" role="separator" />
        <p v-if="item.section" class="menu-surface__heading" aria-hidden="true">{{ item.section }}</p>
        <button
          type="button"
          role="menuitem"
          class="menu-surface__item"
          :class="{ 'is-danger': item.danger, 'is-disabled': item.disabled }"
          :aria-disabled="item.disabled ? 'true' : undefined"
          :data-key="item.key"
          :aria-haspopup="item.children?.length ? 'menu' : undefined"
          :aria-expanded="item.children?.length ? (sub?.item.key === item.key ? 'true' : 'false') : undefined"
          :aria-keyshortcuts="item.shortcut"
          :data-testid="item.testid"
          tabindex="-1"
          @click="item.children?.length ? openSub(item, $event.currentTarget as HTMLElement, true) : choose(item)"
          @mouseenter="hover(item, $event)"
        >
          <VtIcon v-if="item.icon" :name="item.icon" :size="16" />
          <span class="menu-surface__label">{{ item.label }}</span>
          <span v-if="item.meta" class="menu-surface__meta">{{ item.meta }}</span>
          <kbd v-if="item.shortcut" class="ctx__kbd" aria-hidden="true">{{ item.shortcut }}</kbd>
          <VtIcon v-if="item.children?.length" name="chevron-right" :size="14" />
        </button>
      </template>
    </div>
    <div
      v-if="state.open && sub"
      ref="subRoot"
      class="menu-surface ctx"
      role="menu"
      :aria-label="sub.item.heading ?? sub.item.label"
      data-testid="context-submenu"
      :style="{ left: `${subPos.left}px`, top: `${subPos.top}px` }"
      @keydown="onKey($event, true)"
      @mouseenter="keepSub"
      @contextmenu.prevent
    >
      <p v-if="sub.item.heading" class="menu-surface__heading" aria-hidden="true">{{ sub.item.heading }}</p>
      <template v-for="child in sub.item.children" :key="child.key">
        <hr v-if="child.divider" class="menu-surface__divider" role="separator" />
        <button
          type="button"
          :role="isChoice ? 'menuitemradio' : 'menuitem'"
          class="menu-surface__item"
          :class="{ 'is-danger': child.danger }"
          :data-key="child.key"
          :aria-checked="isChoice ? (child.checked ? 'true' : 'false') : undefined"
          :data-testid="child.testid"
          tabindex="-1"
          @click="choose(child)"
        >
          <VtIcon v-if="child.icon" :name="child.icon" :size="16" />
          <span class="menu-surface__label">{{ child.label }}</span>
          <VtIcon v-if="child.checked" name="check" :size="16" class="ctx__check" />
        </button>
      </template>
    </div>
  </Teleport>
</template>

<style scoped>
.ctx {
  position: fixed;
  /* M6.8: above the task panel (a modal layer) — a menu opened inside it must not hide behind it; toasts stay on top. */
  z-index: calc(var(--vt-z-modal) + 1);
  min-width: calc(var(--vt-space-14) * 4);
  max-width: calc(100vw - 2 * var(--vt-space-2));
  max-height: calc(100vh - 2 * var(--vt-space-2));
  overflow-y: auto;
}
.ctx__kbd {
  padding: 0 var(--vt-space-1);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
}
.ctx__check {
  color: var(--vt-accent);
}
.ctx__header {
  display: grid;
  justify-items: start;
  gap: var(--vt-space-1);
  padding: 0 0 var(--vt-space-2);
  border-bottom: 1px solid var(--vt-border-subtle);
  margin-bottom: var(--vt-space-1);
}
.ctx__title {
  padding-bottom: 0;
}
.ctx__subtitle {
  margin: 0;
  padding: 0 var(--vt-space-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ctx__badge {
  margin: var(--vt-space-1) var(--vt-space-3) 0;
}
</style>
