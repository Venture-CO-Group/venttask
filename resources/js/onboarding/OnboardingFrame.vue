<script setup lang="ts">
import { useI18n } from '@/i18n'

/** The onboarding's own frame (Figma 119:8896–119:9133): the mark, four step dots, one card in the middle. */
defineProps<{ step: number }>()
const { t } = useI18n()
</script>

<template>
  <div class="ob">
    <header class="ob__top">
      <span class="ob__brand"><span class="ob__mark" aria-hidden="true">✓</span>{{ t('app.name') }}</span>
    </header>
    <main id="main" class="ob__main">
      <ol class="ob__dots" :aria-label="t('onboarding.steps', { step: step + 1, total: 4 })">
        <li v-for="i in 4" :key="i" class="ob__dot" :class="{ 'is-done': i - 1 < step, 'is-current': i - 1 === step }" :aria-current="i - 1 === step ? 'step' : undefined" />
      </ol>
      <div class="ob__cards"><slot /></div>
    </main>
  </div>
</template>

<style scoped>
.ob {
  min-height: 100vh;
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
}
.ob__top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--vt-space-4) var(--vt-space-6);
}
.ob__brand {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  font: var(--vt-type-body-m-medium);
}
.ob__mark {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-md);
  color: var(--vt-accent);
}
.ob__main {
  display: grid;
  justify-items: center;
  gap: var(--vt-space-6);
  padding: var(--vt-space-10) var(--vt-space-4);
}
.ob__dots {
  display: flex;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.ob__dot {
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-border-strong);
}
.ob__dot.is-done {
  background: var(--vt-accent);
}
.ob__dot.is-current {
  width: var(--vt-space-6);
  background: var(--vt-accent);
}
.ob__cards {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-4);
  width: 100%;
  max-width: calc(var(--vt-space-14) * 9);
}
</style>
