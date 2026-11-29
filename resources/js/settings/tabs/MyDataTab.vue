<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { VtButton } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { WorkspaceItem } from '@/shell'
import { settingsApi } from '../api'

/**
 * Settings · My data (spec 18, H33; M6.1 moves it into the settings modal): download everything
 * ventTask holds about me; deleting the account happens in ventSSO (it owns identity), which then
 * tells ventTask to forget me.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const privacy = ref<string | null>(null)
onMounted(async () => {
  try {
    privacy.value = (await settingsApi.profile(`/w/${props.workspace.slug}/settings/my-data`)).data.sso.privacy
  } catch {
    privacy.value = null // the button stays disabled; the export still works
  }
})
const download = () => window.location.assign('/me/export')
const openSso = () => privacy.value && window.open(privacy.value, '_blank', 'noopener')
</script>

<template>
  <div class="md" data-testid="settings-my-data">
    <section class="card" aria-labelledby="acc-export">
      <h3 id="acc-export" class="card__title">{{ t('settings.account.export.title') }}</h3>
      <p class="muted">{{ t('settings.account.export.body') }}</p>
      <div><VtButton variant="secondary" icon="download" @click="download">{{ t('settings.account.export.action') }}</VtButton></div>
    </section>
    <section class="card" aria-labelledby="acc-delete">
      <h3 id="acc-delete" class="card__title">{{ t('settings.account.delete.title') }}</h3>
      <p class="muted">{{ t('settings.account.delete.body') }}</p>
      <div><VtButton variant="ghost" icon="external" :disabled="!privacy" @click="openSso">{{ t('settings.account.delete.action') }}</VtButton></div>
    </section>
  </div>
</template>

<style scoped>
.md {
  display: grid;
  align-content: start;
  gap: var(--vt-space-4);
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
