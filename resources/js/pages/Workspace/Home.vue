<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { useI18n } from '@/i18n'
import AppShell from '@/layouts/AppShell.vue'
import type { WorkspaceItem } from '@/shell'

defineProps<{ workspace: WorkspaceItem }>()

const { t } = useI18n()
</script>

<template>
  <Head :title="workspace.name" />
  <AppShell :workspace="workspace" :title="t('nav.myDay')" active="myDay">
    <section class="workspace-home">
      <h2 class="workspace-home__title">{{ t('workspace.home.title', { name: workspace.name }) }}</h2>
      <p class="workspace-home__role">{{ t('workspace.home.yourRole', { role: t(`workspace.role.${workspace.role}`) }) }}</p>
    </section>
  </AppShell>
</template>

<style scoped>
.workspace-home__title {
  margin: 0;
  font: var(--vt-type-heading-h1);
  font-family: var(--vt-font-display);
}
.workspace-home__role {
  margin: var(--vt-space-2) 0 0;
  color: var(--vt-text-secondary);
}
</style>
