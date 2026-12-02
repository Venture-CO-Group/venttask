<script setup lang="ts">
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { VtIcon, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { relativeAgo } from '@/i18n/relativeAgo'
import type { RecentItem } from '@/sidebar/api'

/**
 * My Day's "Jump back in" (M6.1 U2; M6.10 — Figma 152:25696 + dev note 1 of 152:25876): a card in the
 * right column (320 px) — what I opened last in this workspace, newest first, at most five, from the
 * same list as ⌘K's recents. Each row: type icon, name, "type · when". A row is a real link: a click
 * opens it, ⌘ / Ctrl-click (or the middle button) opens a new tab. Empty: the host does not render it.
 * M7.2 (a), Figma 167:26654: a project doc too — book icon, "Doc · project", opens the page in the Docs tab.
 */
const props = defineProps<{ slug: string; items: RecentItem[]; locale: string }>()
const { t } = useI18n()
const mod = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘' : 'Ctrl+'

const rows = computed(() =>
  props.items.slice(0, 5).map((item) => {
    const ago = relativeAgo(props.locale, item.opened_at)
    if (item.type === 'doc') {
      return {
        key: `doc:${item.id}`,
        href: `/w/${props.slug}/p/${item.project?.id ?? ''}/docs?doc=${item.id}`,
        icon: 'book' as VtIconName,
        title: item.title,
        meta: t('search.recent.docProject', { project: item.project?.name ?? '' }),
      }
    }
    const icon: VtIconName = item.type === 'task' ? 'target' : 'layout'
    return {
      key: `${item.type}:${item.id}`,
      href: item.type === 'task' ? `/w/${props.slug}?task=${item.id}` : `/w/${props.slug}/p/${item.id}`,
      icon,
      title: item.title,
      meta: item.type === 'task' ? t('search.recent.privateTaskMeta', { ago }) : t('search.recent.projectMeta', { ago }),
    }
  }),
)
</script>

<template>
  <section class="jb" data-testid="jump-back" aria-labelledby="jump-back-title">
    <div class="jb__head">
      <VtIcon name="history" :size="14" class="jb__head-icon" />
      <h2 id="jump-back-title" class="jb__title">{{ t('myDay.jumpBack') }}</h2>
      <span class="jb__kbd" aria-hidden="true">{{ t('search.shortcut', { mod }) }}</span>
    </div>
    <ul class="jb__list">
      <li v-for="row in rows" :key="row.key">
        <Link :href="row.href" class="jb__row" :data-recent="row.key">
          <VtIcon :name="row.icon" :size="14" class="jb__icon" />
          <span class="jb__name">{{ row.title }}</span>
          <span class="jb__meta">{{ row.meta }}</span>
        </Link>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.jb {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  box-sizing: border-box;
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.jb__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.jb__head-icon,
.jb__icon {
  flex: none;
  color: var(--vt-text-secondary);
}
.jb__title {
  flex: 1;
  min-width: 0;
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.jb__kbd,
.jb__meta {
  flex: none;
  /* H43: Figma draws text/tertiary; on surface/1 that is 3.5:1 — a text token that keeps AA. */
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.jb__list {
  display: flex;
  flex-direction: column;
  margin: 0;
  padding: 0;
  list-style: none;
}
.jb__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: calc(var(--vt-space-1) + var(--vt-space-1) / 2) var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  text-decoration: none;
}
.jb__row:hover {
  background: var(--vt-surface-hover);
}
.jb__row:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: -2px;
}
.jb__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
