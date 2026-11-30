<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { VtIcon, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * Mobile tab bar (< 768 px, UI/UX plan §4, Figma 122:11405): My Day · Projects · + · Inbox · Me.
 * + opens quick add as a bottom sheet; Me opens the workspace switcher as a sheet.
 */
const props = defineProps<{ slug: string; active?: string; unread?: number }>()
const emit = defineEmits<{ me: []; add: [] }>()
const { t } = useI18n()

const links: { key: string; icon: VtIconName; label: string; href: () => string }[] = [
  { key: 'myDay', icon: 'home', label: 'nav.myDay', href: () => `/w/${props.slug}` },
  { key: 'projects', icon: 'folder', label: 'nav.projects', href: () => `/w/${props.slug}/projects` },
]
</script>

<template>
  <nav class="tabbar" :aria-label="t('shell.nav.tabs')">
    <Link v-for="tab in links" :key="tab.key" :href="tab.href()" class="tabbar__tab" :aria-current="active === tab.key ? 'page' : undefined">
      <VtIcon :name="tab.icon" :size="20" />
      <span class="tabbar__label">{{ t(tab.label) }}</span>
    </Link>
    <button type="button" class="tabbar__tab tabbar__tab--primary" data-testid="tab-add" aria-keyshortcuts="Q" @click="emit('add')">
      <span class="tabbar__fab"><VtIcon name="plus" :size="22" /></span>
      <span class="tabbar__sr">{{ t('shell.newTask') }}</span>
    </button>
    <Link :href="`/w/${slug}/inbox`" class="tabbar__tab" :aria-current="active === 'inbox' ? 'page' : undefined">
      <span class="tabbar__icon">
        <VtIcon name="inbox" :size="20" />
        <span v-if="(unread ?? 0) > 0" class="tabbar__badge" :aria-label="t('inbox.unreadCount', { count: unread ?? 0 })">{{ (unread ?? 0) > 99 ? '99+' : unread }}</span>
      </span>
      <span class="tabbar__label">{{ t('nav.inbox') }}</span>
    </Link>
    <button type="button" class="tabbar__tab" @click="emit('me')">
      <VtIcon name="user" :size="20" />
      <span class="tabbar__label">{{ t('shell.me') }}</span>
    </button>
  </nav>
</template>

<style scoped>
.tabbar {
  display: grid;
  grid-template-columns: repeat(5, 1fr);
  align-items: center;
  padding: var(--vt-space-2) var(--vt-space-2) calc(var(--vt-space-2) + env(safe-area-inset-bottom));
  border-top: 1px solid var(--vt-border-subtle);
  background: var(--vt-bg-raised);
}
.tabbar__tab {
  all: unset;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--vt-space-1);
  min-width: 0;
  padding: var(--vt-space-1) 0;
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.tabbar__tab[aria-current='page'] {
  /* H43: Figma draws app/task here; the accent keeps AA in both themes (app/* is for AppIcon / GlowLine). */
  color: var(--vt-accent);
}
.tabbar__tab:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.tabbar__fab {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-12);
  height: var(--vt-space-12);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent);
  color: var(--vt-text-on-accent);
}
.tabbar__icon {
  position: relative;
  display: inline-grid;
}
.tabbar__badge {
  position: absolute;
  top: calc(var(--vt-space-1) * -1);
  left: 60%;
  padding: 0 var(--vt-space-1);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent);
  color: var(--vt-text-on-accent);
  font: var(--vt-type-caption);
}
.tabbar__label {
  max-width: 100%;
  overflow: hidden;
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tabbar__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}
</style>
