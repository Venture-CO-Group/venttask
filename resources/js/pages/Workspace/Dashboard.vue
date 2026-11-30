<script setup lang="ts">
import { computed, defineAsyncComponent, ref } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import AppShell from '@/layouts/AppShell.vue'
import ProjectFilter from '@/workload/ProjectFilter.vue'
import type { ShellProps, WorkspaceItem } from '@/shell'

// Its own chunk, as on the project tab (spec 19 first-visit budget).
const DashboardView = defineAsyncComponent(() => import('@/dashboard/DashboardView.vue'))

/** M6.3 — the workspace-level Dashboard: every project the viewer sees, or one of them (filter). */
defineProps<{ workspace: WorkspaceItem }>()
const { t, locale: displayLocale } = useI18n()
const page = usePage<{ shell: ShellProps | null }>()
const locale = computed(() => (displayLocale.value === PSEUDO_LOCALE ? 'en' : displayLocale.value))
const projects = computed(() => page.props.shell?.projects ?? [])
const project = ref<string | null>(null)
</script>

<template>
  <Head :title="t('nav.dashboard')" />
  <AppShell :workspace="workspace" :title="t('nav.dashboard')" active="dashboard">
    <header class="wp__head">
      <div>
        <p class="wp__scope">{{ workspace.name }}</p>
        <h2 class="wp__title">{{ t('nav.dashboard') }}</h2>
        <p class="wp__sub">{{ t('dashboard.subtitle') }}</p>
      </div>
      <ProjectFilter v-model="project" :projects="projects" />
    </header>
    <DashboardView :slug="workspace.slug" :project-id="project" :locale="locale"  />
  </AppShell>
</template>

<style scoped>
.wp__head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-4);
  align-items: flex-end;
  justify-content: space-between;
  margin-bottom: var(--vt-space-4);
}
.wp__scope {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-overline-size);
  text-transform: uppercase;
}
.wp__title {
  margin: var(--vt-space-1) 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.wp__sub {
  margin: 0;
  color: var(--vt-text-secondary);
}
</style>
