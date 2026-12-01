<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { InvitationItem, ShellProps, WorkspaceItem } from '@/shell'

/**
 * The workspace list (Figma 112:1176): every membership with its role and unread count, pending
 * invitations, "Create workspace". Lands on the current workspace; ↑/↓, Home and End move.
 * Shown in a popover on desktop and in a bottom sheet on phones (UI/UX plan §4).
 */
withDefaults(
  defineProps<{
    current: WorkspaceItem
    workspaces: WorkspaceItem[]
    invitations?: InvitationItem[]
    unread?: Record<string, number>
  }>(),
  { invitations: () => [], unread: () => ({}) },
)
const emit = defineEmits<{ chosen: [] }>()
const { t } = useI18n()

const list = ref<HTMLElement>()
// M6.12: my deleted workspaces (export / restore for 30 days) — a way back to them, only when there are any.
const page = usePage()
const deletedCount = computed(() => (page?.props?.shell as ShellProps | null | undefined)?.deleted ?? 0)
const initial = (name: string) => Array.from(name.trim())[0]?.toUpperCase() ?? '?'
const roleLabel = (role: string) => t(`workspace.role.${role}`)

function items(): HTMLElement[] {
  return Array.from(list.value?.querySelectorAll<HTMLElement>('[data-switcher-item]') ?? [])
}

// Opening lands on the current workspace, not on the first row (after the container's own focus).
onMounted(() => {
  setTimeout(() => items().find((el) => el.getAttribute('aria-current') === 'page')?.focus(), 0)
})

function onKeydown(event: KeyboardEvent) {
  const all = items()
  if (all.length === 0) return
  const index = all.indexOf(document.activeElement as HTMLElement)
  const go = (next: number) => {
    event.preventDefault()
    all[(next + all.length) % all.length]?.focus()
  }
  if (event.key === 'ArrowDown') go(index + 1)
  else if (event.key === 'ArrowUp') go(index < 0 ? all.length - 1 : index - 1)
  else if (event.key === 'Home') go(0)
  else if (event.key === 'End') go(all.length - 1)
}
</script>

<template>
  <div ref="list" class="switcher__panel" @keydown="onKeydown">
    <p class="switcher__heading">{{ t('shell.switcher.title') }}</p>
    <ul class="switcher__list">
      <li v-for="workspace in workspaces" :key="workspace.id">
        <Link
          :href="`/w/${workspace.slug}`"
          class="switcher__item"
          :aria-current="workspace.id === current.id ? 'page' : undefined"
          data-switcher-item
          @click="emit('chosen')"
        >
          <span class="switcher__mark" aria-hidden="true">{{ initial(workspace.name) }}</span>
          <span class="switcher__text">
            <span class="switcher__name">{{ workspace.name }}</span>
            <span class="switcher__role">{{ roleLabel(workspace.role) }}</span>
          </span>
          <span v-if="(unread[workspace.id] ?? 0) > 0" class="switcher__unread" data-testid="switcher-unread">
            <span aria-hidden="true">{{ unread[workspace.id] }}</span>
            <span class="switcher__sr">{{ t('shell.switcher.unread', { count: unread[workspace.id] ?? 0 }) }}</span>
          </span>
        </Link>
      </li>
    </ul>

    <template v-if="invitations.length > 0">
      <p class="switcher__heading">{{ t('shell.switcher.invitations') }}</p>
      <ul class="switcher__list">
        <li v-for="invitation in invitations" :key="invitation.id">
          <Link :href="invitation.href" class="switcher__item" data-switcher-item>
            <span class="switcher__mark switcher__mark--pending" aria-hidden="true">{{ initial(invitation.name) }}</span>
            <span class="switcher__text">
              <span class="switcher__name">{{ invitation.name }}</span>
              <span class="switcher__role">{{ t('shell.switcher.pending') }}</span>
            </span>
          </Link>
        </li>
      </ul>
    </template>

    <Link href="/workspaces/new" class="switcher__item switcher__create" data-switcher-item @click="emit('chosen')">
      <span class="switcher__plus" aria-hidden="true">+</span>
      <span class="switcher__name">{{ t('shell.switcher.create') }}</span>
    </Link>
    <Link v-if="deletedCount > 0" href="/me/deleted-workspaces" class="switcher__item switcher__create" data-switcher-item data-testid="switcher-deleted" @click="emit('chosen')">
      <span class="switcher__plus" aria-hidden="true"><VtIcon name="trash" :size="14" /></span>
      <span class="switcher__name">{{ t('shell.switcher.deleted') }}</span>
    </Link>
  </div>
</template>

<style scoped>
.switcher {
  display: block;
}
.switcher :deep(.vt-popover__trigger) {
  display: flex;
  width: 100%;
}
.switcher__trigger {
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
