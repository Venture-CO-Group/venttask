<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { VtButton, VtIcon, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { dismissOptIn, enablePush, pushApi, pushState } from './device'

/**
 * M6.7 E5 — the opt-in card in My Day (Figma 146:25502 pin 2 + dev note 2): shown once, never an
 * automatic browser prompt — the browser asks only after "Allow". "Not now" hides it for 30 days;
 * allowed or refused, it never comes back (Settings → Notifications has the same switch).
 */
const { t } = useI18n()
const { toast } = useToast()
const key = ref<string | null>(null)
const busy = ref(false)

onMounted(async () => {
  try {
    const [status] = await Promise.all([pushApi.status(), loadNamespace('notifsettings')])
    if ((await pushState(status.data)) === 'default') key.value = status.data.public_key
  } catch {
    // not offered now: nothing to show
  }
})

function later(): void {
  dismissOptIn(false)
  key.value = null
}

async function allow(): Promise<void> {
  if (!key.value) return
  busy.value = true
  try {
    const state = await enablePush(key.value)
    if (state !== 'default') {
      dismissOptIn(true)
      key.value = null
    }
  } catch {
    toast({ variant: 'error', title: t('notifsettings.push.failed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section v-if="key" class="po" aria-labelledby="po-title" data-testid="push-optin">
    <VtIcon name="bell" :size="18" class="po__icon" />
    <div class="po__text">
      <p id="po-title" class="po__title">{{ t('notifsettings.optIn.title') }}</p>
      <p class="po__sub">{{ t('notifsettings.optIn.text') }}</p>
    </div>
    <div class="po__actions">
      <VtButton variant="ghost" size="sm" data-testid="push-optin-later" @click="later">{{ t('notifsettings.optIn.later') }}</VtButton>
      <VtButton size="sm" :loading="busy" data-testid="push-optin-allow" @click="allow">{{ t('notifsettings.optIn.allow') }}</VtButton>
    </div>
  </section>
</template>

<style scoped>
.po {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3) var(--vt-space-4);
  align-items: center;
  margin-bottom: var(--vt-space-4);
  padding: var(--vt-space-3) var(--vt-space-4);
  border: 1px solid var(--vt-accent-line);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.po__icon {
  flex: none;
  color: var(--vt-accent);
}
.po__text {
  flex: 1 1 calc(var(--vt-space-14) * 4);
  min-width: 0;
}
.po__title,
.po__sub {
  margin: 0;
}
.po__sub {
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
.po__actions {
  display: flex;
  gap: var(--vt-space-2);
  margin-left: auto;
}
</style>
