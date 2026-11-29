<script setup lang="ts">
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import { VtButton, VtIcon, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * M5.5 (Figma 121:10462): a page that cannot be shown says why, in the reader's language, and
 * offers the way on. Another workspace's resource is always "not found", never "forbidden".
 */
// status 0: no network (M5.4) — the service worker's offline page.
const props = defineProps<{ status: 0 | 403 | 404 | 429 | 500 | 503; reference?: string | null }>()
const { t } = useI18n()
const kind = computed(() => ({ 0: 'offline', 403: 'forbidden', 404: 'notFound', 429: 'tooMany', 500: 'broken', 503: 'unavailable' })[props.status] ?? 'broken')
const icon = computed<VtIconName>(() => ({ forbidden: 'lock', notFound: 'search', broken: 'alert', unavailable: 'key', offline: 'refresh', tooMany: 'clock' } as Record<string, VtIconName>)[kind.value] ?? 'alert')
const retry = () => window.location.reload()
const home = () => window.location.assign('/app')
</script>

<template>
  <Head :title="t(`errorPages.${kind}.title`)" />
  <main id="main" class="err">
    <section class="card" :aria-labelledby="'err-title'">
      <span class="icon" :class="`icon--${kind}`"><VtIcon :name="icon" :size="20" /></span>
      <p class="kicker">{{ t(`errorPages.${kind}.kicker`, { status }) }}</p>
      <h1 id="err-title" class="title">{{ t(`errorPages.${kind}.title`) }}</h1>
      <p class="body">{{ t(`errorPages.${kind}.body`) }}</p>
      <div class="actions">
        <VtButton v-if="kind === 'broken' || kind === 'unavailable' || kind === 'offline' || kind === 'tooMany'" @click="retry">{{ t('errorPages.retry') }}</VtButton>
        <VtButton :variant="kind === 'broken' || kind === 'unavailable' || kind === 'offline' || kind === 'tooMany' ? 'ghost' : 'primary'" @click="home">{{ t('errorPages.home') }}</VtButton>
      </div>
      <p v-if="reference && (kind === 'broken' || kind === 'unavailable')" class="ref">{{ t('errorPages.reference', { reference }) }}</p>
    </section>
  </main>
</template>

<style scoped>
.err {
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
.icon {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-10);
  height: var(--vt-space-10);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.icon--broken {
  color: var(--vt-status-danger);
}
.icon--forbidden {
  color: var(--vt-status-warning);
}
.icon--unavailable {
  color: var(--vt-accent);
}
.kicker {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.title {
  margin: 0;
  font: var(--vt-type-heading-h3-size) / 1.3 var(--vt-font-display);
}
.body,
.ref {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: var(--vt-space-2);
}
</style>
