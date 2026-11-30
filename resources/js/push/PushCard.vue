<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { VtBadge, VtButton, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { enablePush, pushApi, pushState, pushSupported, testPush, type PushState, type PushStatus } from './device'

/**
 * Settings → Notifications, the browser card (Figma 136:16693 pin 1 + dev note 1): Not set → "Allow"
 * (the browser asks only now), Allowed → "Send test", Blocked by the browser → how to unblock, Not
 * supported. The card is about this device; the channel matrix below is the account's.
 */
const { t } = useI18n()
const { toast } = useToast()
const state = ref<PushState | null>(null)
const status = ref<PushStatus | null>(null)
const busy = ref(false)

onMounted(async () => {
  if (!pushSupported()) {
    state.value = 'unsupported'
    return
  }
  try {
    status.value = (await pushApi.status()).data
    state.value = await pushState(status.value)
  } catch {
    state.value = 'unavailable'
  }
})

async function allow(): Promise<void> {
  if (!status.value?.public_key) return
  busy.value = true
  try {
    state.value = await enablePush(status.value.public_key)
  } catch {
    toast({ variant: 'error', title: t('notifsettings.push.failed') })
  } finally {
    busy.value = false
  }
}

async function test(): Promise<void> {
  busy.value = true
  try {
    const sent = await testPush()
    toast(sent ? { variant: 'success', title: t('notifsettings.push.testSent') } : { variant: 'error', title: t('notifsettings.push.testFailed') })
  } catch {
    toast({ variant: 'error', title: t('notifsettings.push.testFailed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="pc" aria-labelledby="pc-title" data-testid="push-card" :data-state="state ?? 'loading'">
    <div class="pc__text">
      <h3 id="pc-title" class="pc__title">{{ t('notifsettings.push.title') }}</h3>
      <p class="pc__sub">{{ t('notifsettings.push.text') }}</p>
      <details v-if="state === 'denied'" class="pc__help">
        <summary>{{ t('notifsettings.push.unblock') }}</summary>
        <p>{{ t('notifsettings.push.unblockText') }}</p>
      </details>
    </div>
    <div class="pc__actions">
      <VtButton v-if="state === 'default'" size="sm" :loading="busy" data-testid="push-allow" @click="allow">{{ t('notifsettings.push.allow') }}</VtButton>
      <template v-else-if="state === 'on'">
        <VtBadge tone="success" dot data-testid="push-allowed">{{ t('notifsettings.push.allowed') }}</VtBadge>
        <VtButton variant="ghost" size="sm" :loading="busy" data-testid="push-test" @click="test">{{ t('notifsettings.push.test') }}</VtButton>
      </template>
      <VtBadge v-else-if="state === 'denied'" tone="warning" dot data-testid="push-blocked">{{ t('notifsettings.push.blocked') }}</VtBadge>
      <VtBadge v-else-if="state === 'unsupported'" tone="neutral">{{ t('notifsettings.push.unsupported') }}</VtBadge>
      <VtBadge v-else-if="state === 'unavailable'" tone="neutral">{{ t('notifsettings.push.unavailable') }}</VtBadge>
    </div>
  </section>
</template>

<style scoped>
.pc {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3) var(--vt-space-4);
  align-items: center;
  justify-content: space-between;
  padding: var(--vt-space-3) var(--vt-space-4);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.pc__text {
  flex: 1 1 calc(var(--vt-space-14) * 5);
  min-width: 0;
}
.pc__title {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-medium);
}
.pc__sub,
.pc__help {
  margin: var(--vt-space-1) 0 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
.pc__help summary {
  min-height: var(--vt-space-6);
  color: var(--vt-text-primary);
  text-decoration: underline;
  cursor: pointer;
}
.pc__help p {
  margin: var(--vt-space-1) 0 0;
}
.pc__actions {
  display: flex;
  gap: var(--vt-space-3);
  align-items: center;
}
</style>
