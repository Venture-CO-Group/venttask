<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { VtDropdown, VtKbd } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import WorkspaceList from './WorkspaceList.vue'
import type { InvitationItem, WorkspaceItem } from '@/shell'

/**
 * Workspace switcher on desktop and tablet (Figma 112:1176, UI/UX plan §4): the current workspace
 * on the trigger, the WorkspaceList in a panel. The shell toggles it with G then W (H16); closing it from
 * the keyboard returns focus to the trigger (§9).
 * M6.0 B8 (Figma 131:13400): the panel is teleported to <body> (VtDropdown) on the overlay layer, so the
 * sticky sidebar never clips it and nothing covers it; 320 px, 8 px offset, flips upward near the edge.
 */
const props = withDefaults(
  defineProps<{
    current: WorkspaceItem
    workspaces: WorkspaceItem[]
    invitations?: InvitationItem[]
    unread?: Record<string, number>
    open?: boolean
    /** Narrow trigger (tablet rail): the mark only. */
    compact?: boolean
  }>(),
  { invitations: () => [], unread: () => ({}), open: false, compact: false },
)
const emit = defineEmits<{ 'update:open': [open: boolean] }>()
const { t } = useI18n()

const isOpen = computed({
  get: () => props.open,
  set: (value: boolean) => emit('update:open', value),
})

const root = ref<HTMLElement>()
const initial = (name: string) => Array.from(name.trim())[0]?.toUpperCase() ?? '?'

// Closed from outside (G W) while focus was in the panel: the panel is gone, so focus would drop
// to <body>. Put it back on the trigger.
watch(
  () => props.open,
  async (open, was) => {
    if (open || !was) return
    const el = root.value
    const panel = document.querySelector('[data-testid="switcher-panel"]')
    const active = document.activeElement
    await nextTick()
    if (!el) return
    if (active === document.body || !document.contains(active) || el.contains(active) || panel?.contains(active)) {
      el.querySelector<HTMLElement>('[data-vt-dropdown-trigger]')?.focus()
    }
  },
)
</script>

<template>
  <div ref="root" class="switcher">
    <VtDropdown
      v-model:open="isOpen"
      :panel-label="t('shell.switcher.title')"
      width="320px"
      :offset="8"
      panel-class="switcher__dropdown"
      panel-testid="switcher-panel"
    >
      <template #trigger="slot">
        <button type="button" class="switcher__trigger" :class="{ 'is-compact': compact }" data-testid="switcher-trigger" v-bind="slot">
          <span class="switcher__mark" aria-hidden="true">{{ initial(current.name) }}</span>
          <span v-if="!compact" class="switcher__current">
            <span class="switcher__name">{{ current.name }}</span>
            <span class="switcher__role">{{ t(`workspace.role.${current.role}`) }}</span>
          </span>
          <span v-else class="switcher__sr">{{ t('shell.switcher.label', { name: current.name }) }}</span>
          <!-- A visual hint: G then W (H16). VtKbd's spoken key names are English, so it is hidden from AT. -->
          <span v-if="!compact" class="switcher__kbd" aria-hidden="true"><VtKbd :keys="['G', 'W']" /></span>
        </button>
      </template>

      <WorkspaceList
        v-if="isOpen"
        :current="current"
        :workspaces="workspaces"
        :invitations="invitations"
        :unread="unread"
        @chosen="isOpen = false"
      />
    </VtDropdown>
  </div>
</template>

<style>
/* B8: the teleported panel sits on the overlay layer — above the sticky sidebar, topbar and content. */
body > .vt-dropdown__panel.switcher__dropdown {
  z-index: var(--vt-z-overlay);
}
</style>

<style scoped>
.switcher {
  display: block;
}
.switcher :deep(.vt-dropdown) {
  display: flex;
  width: 100%;
}
.switcher__trigger {
  all: unset;
  box-sizing: border-box;
  cursor: pointer;
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  width: 100%;
  min-width: 0;
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
  transition: background var(--vt-motion-instant-duration) var(--vt-motion-instant-easing);
}
.switcher__trigger:hover {
  background: var(--vt-surface-hover);
}
.switcher__trigger:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.switcher__trigger.is-compact {
  justify-content: center;
  padding: var(--vt-space-1);
}
.switcher__current,
.switcher__text {
  display: flex;
  flex-direction: column;
  min-width: 0;
  flex: 1;
}
.switcher__name {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.switcher__role {
  overflow: hidden;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.switcher__mark,
.switcher__plus {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-3);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.switcher__mark--pending {
  border: 1px dashed var(--vt-border-strong);
  background: transparent;
}
.switcher__kbd {
  flex: none;
  color: var(--vt-text-secondary);
}
.switcher__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-width: calc(var(--vt-space-14) * 5);
}
.switcher__heading {
  margin: var(--vt-space-2) var(--vt-space-2) 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.switcher__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.switcher__item {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-md);
  color: inherit;
  text-decoration: none;
  transition: background var(--vt-motion-instant-duration) var(--vt-motion-instant-easing);
}
.switcher__item:hover,
.switcher__item:focus-visible {
  background: var(--vt-surface-hover);
}
.switcher__item:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.switcher__item[aria-current='page'] {
  background: var(--vt-accent-soft);
}
.switcher__create {
  border-top: 1px solid var(--vt-border-subtle);
  border-radius: 0 0 var(--vt-radius-md) var(--vt-radius-md);
}
.switcher__unread {
  flex: none;
  min-width: var(--vt-space-5);
  padding: 0 var(--vt-space-1);
  border-radius: var(--vt-radius-full);
  background: var(--vt-app-task);
  /* Dark text on the yellow (contrast.spec): text/on-accent is white and fails on app/task. */
  color: var(--vt-bg-base);
  font: var(--vt-type-caption);
  text-align: center;
}
.switcher__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  margin: -1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
