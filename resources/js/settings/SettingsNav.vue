<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { openSettings, type SettingsTab } from './modal'
import { VtIcon, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { WorkspaceItem } from '@/shell'

/**
 * The settings' own menu (Figma 116:6744): workspace pages, then my account. Only what exists.
 * M6.1: "My account" opens the settings modal (its tabs keep their own URLs).
 */
const props = defineProps<{ workspace: WorkspaceItem; active: string }>()
const { t } = useI18n()
const sections = computed(() => {
  const base = `/w/${props.workspace.slug}/settings`
  const workspace: { key: string; icon: VtIconName; href: string; tab?: SettingsTab }[] =
    props.workspace.role === 'guest'
      ? []
      : [
          // M6.12 (Figma 116:8766): General first — the workspace itself, and the owner's Danger zone.
          { key: 'general', icon: 'building', href: `${base}/general` },
          { key: 'members', icon: 'users', href: `${base}/members` },
          { key: 'labels', icon: 'tag', href: `${base}/labels` },
          // Import and export are for owners and admins (spec 5.3).
          ...(props.workspace.role === 'owner' || props.workspace.role === 'admin' ? [{ key: 'importExport', icon: 'download' as VtIconName, href: `${base}/import-export` }] : []),
          { key: 'trash', icon: 'trash', href: `${base}/trash` },
          // M6.8 G1 / M6.9: the workspace's own integrations (members read, owners and admins change).
          { key: 'workspaceIntegrations', icon: 'plug', href: `${base}/workspace-integrations` },
          // Extra 7: Workspace settings → AI (the Claude assistant's switch and its limits).
          { key: 'ai', icon: 'sparkle', href: `${base}/ai` },
          // M7.6 (Figma 167:26622): my personal API keys (owners and admins see everyone's).
          { key: 'apiKeys', icon: 'key', href: `${base}/api-keys` },
          // M7.7 (ADR-0021): outgoing webhooks — owners and admins only (anyone else: 404).
          ...(props.workspace.role === 'owner' || props.workspace.role === 'admin' ? [{ key: 'webhooks', icon: 'webhook' as VtIconName, href: `${base}/webhooks` }] : []),
          // M5.1 (spec 16): the plan and its payment — the owner only (anyone else: 404).
          ...(props.workspace.role === 'owner' ? [{ key: 'billing', icon: 'wallet' as VtIconName, href: `${base}/billing` }] : []),
        ]
  const account: { key: string; icon: VtIconName; href: string; tab?: SettingsTab }[] = [
    { key: 'profile', icon: 'user', href: `${base}/profile`, tab: 'profile' },
    { key: 'notifications', icon: 'bell', href: `${base}/notifications`, tab: 'notifications' },
    { key: 'myData', icon: 'shield', href: `${base}/my-data`, tab: 'my-data' },
  ]
  return [
    { key: 'workspace', items: workspace },
    { key: 'account', items: account },
  ].filter((s) => s.items.length > 0)
})
</script>

<template>
  <nav class="sn" :aria-label="t('settings.nav.label')">
    <template v-for="section in sections" :key="section.key">
      <p class="sn__heading">{{ t(`settings.nav.${section.key}`) }}</p>
      <ul class="sn__list">
        <li v-for="item in section.items" :key="item.key">
          <a v-if="item.tab" :href="item.href" class="sn__item" @click.prevent="openSettings(workspace.slug, item.tab)">
            <VtIcon :name="item.icon" :size="16" />
            <span>{{ t(`settings.nav.${item.key}`) }}</span>
          </a>
          <Link v-else :href="item.href" class="sn__item" :aria-current="active === item.key ? 'page' : undefined">
            <VtIcon :name="item.icon" :size="16" />
            <span>{{ t(`settings.nav.${item.key}`) }}</span>
          </Link>
        </li>
      </ul>
    </template>
  </nav>
</template>

<style scoped>
.sn {
  display: grid;
  align-content: start;
  gap: var(--vt-space-1);
}
.sn__heading {
  margin: var(--vt-space-3) 0 var(--vt-space-1);
  padding: 0 var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.sn__list {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.sn__item {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}
.sn__item:hover {
  background: var(--vt-surface-hover);
}
.sn__item[aria-current='page'] {
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
}
</style>
