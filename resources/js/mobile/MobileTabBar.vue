<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * Mobile tab bar (< 768 px, UI/UX plan §4, Figma 122:11405): My Day · Projects · + · Inbox · Me.
 * "Me" opens the workspace switcher as a sheet. A feature that has not shipped yet keeps its place
 * but is not a link (aria-disabled), so the bar never leads to a dead page.
 */
const props = defineProps<{ slug: string; active?: string }>()
const emit = defineEmits<{ me: [] }>()
const { t } = useI18n()

const tabs = [
  { key: 'myDay', icon: 'home', label: 'nav.myDay', href: () => `/w/${props.slug}` },
  { key: 'projects', icon: 'folder', label: 'nav.projects', href: () => null },
  { key: 'newTask', icon: 'plus', label: 'shell.newTask', href: () => null, primary: true },
  { key: 'inbox', icon: 'inbox', label: 'nav.inbox', href: () => `/w/${props.slug}/inbox` },
] as const
</script>

<template>
  <nav class="tabbar" :aria-label="t('shell.nav.tabs')">
    <template v-for="tab in tabs" :key="tab.key">
      <Link
        v-if="tab.href()"
        :href="tab.href()!"
        class="tabbar__tab"
        :aria-current="active === tab.key ? 'page' : undefined"
      >
        <VtIcon :name="tab.icon" :size="20" />
        <span class="tabbar__label">{{ t(tab.label) }}</span>
      </Link>
      <span
        v-else
        class="tabbar__tab is-unavailable"
        :class="{ 'tabbar__tab--primary': 'primary' in tab }"
        role="link"
        aria-disabled="true"
        :title="t('shell.nav.notYet')"
      >
        <VtIcon :name="tab.icon" :size="20" />
        <span class="tabbar__label">{{ t(tab.label) }}</span>
      </span>
    </template>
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
  color: var(--vt-app-task);
}
.tabbar__tab:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.tabbar__tab.is-unavailable {
  color: var(--vt-text-tertiary);
  cursor: default;
}
.tabbar__tab--primary :deep(svg) {
  padding: var(--vt-space-1);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
}
.tabbar__label {
  max-width: 100%;
  overflow: hidden;
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
