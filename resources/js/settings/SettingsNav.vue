<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { VtIcon, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { WorkspaceItem } from '@/shell'

/** The settings' own menu (Figma 116:6744): workspace pages, then my account. Only what exists. */
const props = defineProps<{ workspace: WorkspaceItem; active: string }>()
const { t } = useI18n()
const sections = computed(() => {
  const base = `/w/${props.workspace.slug}/settings`
  const workspace: { key: string; icon: VtIconName; href: string }[] =
    props.workspace.role === 'guest'
      ? []
      : [
          { key: 'members', icon: 'users', href: `${base}/members` },
          { key: 'labels', icon: 'tag', href: `${base}/labels` },
          // Import and export are for owners and admins (spec 5.3).
          ...(props.workspace.role === 'owner' || props.workspace.role === 'admin' ? [{ key: 'importExport', icon: 'download' as VtIconName, href: `${base}/import-export` }] : []),
          { key: 'trash', icon: 'trash', href: `${base}/trash` },
        ]
  const account: { key: string; icon: VtIconName; href: string }[] = [
    { key: 'notifications', icon: 'bell', href: `${base}/notifications` },
    { key: 'myData', icon: 'shield', href: `${base}/account` },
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
          <Link :href="item.href" class="sn__item" :aria-current="active === item.key ? 'page' : undefined">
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
