<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtButton } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import type { WorkspaceItem } from '@/shell'

/**
 * Settings · My data (spec 18, H33): download everything ventTask holds about me; deleting the
 * account happens in ventSSO (it owns identity), which then tells ventTask to forget me.
 */
const props = defineProps<{ workspace: WorkspaceItem; ssoPrivacyUrl: string }>()
const { t } = useI18n()
const download = () => window.location.assign('/me/export')
const openSso = () => window.open(props.ssoPrivacyUrl, '_blank', 'noopener')
</script>

<template>
  <Head :title="t('settings.account.title')" />
  <AppShell :workspace="workspace" :title="t('settings.account.title')" active="settings">
    <div class="sl">
      <SettingsNav :workspace="workspace" active="account" />
      <div class="sl__main">
        <header class="head">
          <h2 class="title">{{ t('settings.account.title') }}</h2>
          <p class="muted">{{ t('settings.account.subtitle') }}</p>
        </header>
        <section class="card" aria-labelledby="acc-export">
          <h3 id="acc-export" class="card__title">{{ t('settings.account.export.title') }}</h3>
          <p class="muted">{{ t('settings.account.export.body') }}</p>
          <div><VtButton variant="secondary" icon="download" @click="download">{{ t('settings.account.export.action') }}</VtButton></div>
        </section>
        <section class="card" aria-labelledby="acc-delete">
          <h3 id="acc-delete" class="card__title">{{ t('settings.account.delete.title') }}</h3>
          <p class="muted">{{ t('settings.account.delete.body') }}</p>
          <div><VtButton variant="ghost" icon="external" @click="openSso">{{ t('settings.account.delete.action') }}</VtButton></div>
        </section>
      </div>
    </div>
  </AppShell>
</template>

<style scoped>
.sl {
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 3.5) minmax(0, 1fr);
  gap: var(--vt-space-6);
}
.sl__main {
  display: grid;
  align-content: start;
  gap: var(--vt-space-4);
  min-width: 0;
}
@media (max-width: 1023.98px) {
  .sl {
    grid-template-columns: minmax(0, 1fr);
  }
}
.title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.muted {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.card {
  box-sizing: border-box;
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.card__title {
  margin: 0;
  font: var(--vt-type-body-m-medium);
}
</style>
