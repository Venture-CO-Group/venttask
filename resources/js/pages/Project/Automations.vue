<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import AppShell from '@/layouts/AppShell.vue'
import AutomationsPanel from '@/project/automations/AutomationsPanel.vue'
import type { WorkspaceItem } from '@/shell'

/**
 * M7.8 /w/{slug}/p/{project}/automations (Figma 175:27535, 175:28072): a project's automations for
 * whoever sees the project — the project admin manages them here (and in Project settings →
 * Automations), everyone else reads the list and the run log with a lock note.
 */
defineProps<{ workspace: WorkspaceItem; project: { id: string; name: string }; canManage: boolean }>()
const { t } = useI18n()
</script>

<template>
  <Head :title="t('projectAutomations.title', { name: project.name })" />
  <AppShell :workspace="workspace" :title="t('projectAutomations.title', { name: project.name })" :active-project="project.id">
    <header class="pa__head">
      <div>
        <p class="pa__overline">{{ t('projectAutomations.overline') }}</p>
        <h2 class="pa__title">{{ project.name }}</h2>
      </div>
      <Link :href="`/w/${workspace.slug}/p/${project.id}`" class="pa__back"><VtIcon name="chevron-right" :size="16" />{{ t('projectSettings.back') }}</Link>
    </header>
    <AutomationsPanel :slug="workspace.slug" :project-id="project.id" />
  </AppShell>
</template>

<style scoped>
.pa__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--vt-space-4);
  margin-bottom: var(--vt-space-4);
}
.pa__overline {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.pa__title {
  margin: var(--vt-space-1) 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.pa__back {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  text-decoration: none;
}
.pa__back:hover {
  color: var(--vt-text-primary);
}
</style>
