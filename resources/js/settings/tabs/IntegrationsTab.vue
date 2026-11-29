<script setup lang="ts">
import { VtBadge, VtIcon, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { WorkspaceItem } from '@/shell'

/**
 * Settings · Integrations (M6.1, Figma 136:17085): the places of the personal connections — the
 * calendar feed (I1) and e-mail to task (I2) come with M6.8, the Google account with the Drive picker
 * (M6.8). Until then each card says so; no address, link or button pretends to work.
 */
defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const CARDS: { key: string; icon: VtIconName }[] = [
  { key: 'calendar', icon: 'calendar' },
  { key: 'email', icon: 'mail' },
  { key: 'google', icon: 'drive' },
]
</script>

<template>
  <div class="ig" data-testid="settings-integrations">
    <section v-for="card in CARDS" :key="card.key" class="ig__card" :data-integration="card.key" :aria-labelledby="`ig-${card.key}`">
      <span class="ig__icon" aria-hidden="true"><VtIcon :name="card.icon" :size="16" /></span>
      <div class="ig__text">
        <h3 :id="`ig-${card.key}`" class="ig__title">{{ t(`settings.integrations.${card.key}.title`) }}</h3>
        <p class="ig__body">{{ t(`settings.integrations.${card.key}.body`) }}</p>
        <VtBadge tone="neutral" dot>{{ t('settings.integrations.later') }}</VtBadge>
      </div>
    </section>
  </div>
</template>

<style scoped>
.ig {
  display: grid;
  align-content: start;
  gap: var(--vt-space-4);
}
.ig__card {
  display: flex;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-2);
}
.ig__icon {
  display: inline-flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-3);
}
.ig__text {
  display: grid;
  justify-items: start;
  gap: var(--vt-space-2);
  min-width: 0;
}
.ig__title {
  margin: 0;
  font: var(--vt-type-body-m-medium);
}
.ig__body {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
