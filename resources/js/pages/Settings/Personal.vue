<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { useI18n } from '@/i18n'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import { forgetSettings, isSettingsTab, openStandaloneSettings } from '@/settings/modal'
import type { WorkspaceItem } from '@/shell'

/**
 * /w/{slug}/settings/{tab} visited directly (M6.1): the settings modal opens on that tab over the
 * workspace settings; closing it goes to the workspace (there is no page underneath to go back to).
 */
const props = defineProps<{ workspace: WorkspaceItem; tab: string }>()
const { t } = useI18n()
onMounted(() => {
  const home = props.workspace.role === 'guest' ? `/w/${props.workspace.slug}` : `/w/${props.workspace.slug}/settings/general`
  openStandaloneSettings(props.workspace.slug, isSettingsTab(props.tab) ? props.tab : 'profile', () => router.visit(home))
})
onBeforeUnmount(() => forgetSettings())
</script>

<template>
  <Head :title="t('settings.modal.title')" />
  <AppShell :workspace="workspace" :title="t('settings.modal.title')" active="settings">
    <div class="sl">
      <SettingsNav v-if="workspace.role !== 'guest'" :workspace="workspace" active="" />
    </div>
  </AppShell>
</template>

<style scoped>
.sl {
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 3.5) minmax(0, 1fr);
  gap: var(--vt-space-6);
}
@media (max-width: 1023.98px) {
  .sl {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
