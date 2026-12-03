<script setup lang="ts">
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import { VtAppIcon, VtButton } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * M8.0: ventSSO sent the browser back without a sign-in — the person cancelled ("denied"), or the
 * sign-in went stale twice in a row ("expired"). Try again starts a fresh sign-in, with the same
 * hint; where the person was going is still kept. (Figma frame to draw — the Signed out card's look.)
 */
const props = defineProps<{ reason: 'denied' | 'expired'; retryUrl: string }>()
const { t } = useI18n()
const title = computed(() => (props.reason === 'denied' ? t('auth.failed.deniedTitle') : t('auth.failed.expiredTitle')))
const body = computed(() => (props.reason === 'denied' ? t('auth.failed.deniedBody') : t('auth.failed.expiredBody')))
const retry = () => window.location.assign(props.retryUrl)
</script>

<template>
  <Head :title="title" />
  <main id="main" class="out">
    <section class="card" aria-labelledby="failed-title" data-testid="sign-in-failed">
      <VtAppIcon app="task" :size="40" />
      <h1 id="failed-title" class="title">{{ title }}</h1>
      <p class="body">{{ body }}</p>
      <VtButton icon="key" data-testid="sign-in-retry" @click="retry">{{ t('auth.failed.retry') }}</VtButton>
    </section>
  </main>
</template>

<style scoped>
.out {
  display: grid;
  place-items: center;
  align-content: center;
  gap: var(--vt-space-4);
  min-height: 100vh;
  padding: var(--vt-space-6) var(--vt-space-4);
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
}
.card {
  box-sizing: border-box;
  display: grid;
  justify-items: center;
  gap: var(--vt-space-3);
  width: 100%;
  max-width: calc(var(--vt-space-14) * 8);
  padding: var(--vt-space-8) var(--vt-space-6);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
  text-align: center;
}
.title {
  margin: 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.body {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
</style>
