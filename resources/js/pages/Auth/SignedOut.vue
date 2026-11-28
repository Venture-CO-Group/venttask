<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtAppIcon, VtButton } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * After signing out (M5.6 security S1): ventSSO has ended its session too and sent the browser
 * here. Nothing signs in by itself — on a shared device the next person starts signed out.
 */
const { t } = useI18n()
const signIn = () => window.location.assign('/auth/redirect')
</script>

<template>
  <Head :title="t('auth.signedOut.title')" />
  <main id="main" class="out">
    <section class="card" aria-labelledby="out-title">
      <VtAppIcon app="task" :size="40" />
      <h1 id="out-title" class="title">{{ t('auth.signedOut.title') }}</h1>
      <p class="body">{{ t('auth.signedOut.body') }}</p>
      <VtButton icon="key" @click="signIn">{{ t('auth.signedOut.signIn') }}</VtButton>
    </section>
  </main>
</template>

<style scoped>
.out {
  display: grid;
  place-items: center;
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
