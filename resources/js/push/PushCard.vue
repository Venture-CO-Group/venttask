<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtIcon, VtToggle, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { deviceName, dropPush, enablePush, pushApi, pushState, pushSupported, type PushState, type PushStatus } from './device'

/**
 * Settings → Notifications, this device's row (M6.10, Figma 160:26506 + 160:26652, dev note 2):
 * "Browser notifications · This device · Chrome on macOS" with a toggle — on asks the browser (only
 * after the click) and subscribes this device; off unsubscribes it (the server forgets it too). Blocked
 * by the browser → the toggle stays off and a warning says how to allow it; not supported / not set
 * up on this server → the toggle is off and disabled, the line says why. The test lives in "More".
 */
const { t } = useI18n()
const { toast } = useToast()
const state = ref<PushState | null>(null)
const status = ref<PushStatus | null>(null)
const busy = ref(false)
const device = deviceName(typeof navigator === 'undefined' ? '' : navigator.userAgent)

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

const sub = computed(() => {
  if (state.value === 'unsupported') return t('notifsettings.push.unsupported')
  if (state.value === 'unavailable') return t('notifsettings.push.unavailable')
  return device ? t('notifsettings.push.device', device) : t('notifsettings.push.thisDevice')
})
const usable = computed(() => state.value === 'default' || state.value === 'on')

async function toggle(on: boolean): Promise<void> {
  if (busy.value || !usable.value) return
  const before = state.value
  busy.value = true
  state.value = on ? 'on' : 'default' // at once (rule 6)
  try {
    if (on) {
      if (!status.value?.public_key) throw new Error('no key')
      state.value = await enablePush(status.value.public_key)
    } else {
      await dropPush()
    }
  } catch {
    state.value = before
    toast({ variant: 'error', title: t('notifsettings.push.failed') })
  } finally {
    busy.value = false
  }
}

defineExpose({ state })
</script>

<template>
  <div class="pc" data-testid="push-card" :data-state="state ?? 'loading'">
    <div class="pc__row">
      <div class="pc__text">
        <p id="pc-title" class="pc__title">{{ t('notifsettings.push.title') }}</p>
        <p class="pc__sub" data-testid="push-device">{{ sub }}</p>
      </div>
      <VtToggle
        :model-value="state === 'on'"
        :disabled="!usable || busy"
        :label="t('notifsettings.push.toggle')"
        data-testid="push-toggle"
        @update:model-value="toggle"
      />
    </div>
    <div v-if="state === 'denied'" class="pc__denied" role="status" data-testid="push-blocked">
      <p class="pc__denied-title"><VtIcon name="pause" :size="14" aria-hidden="true" />{{ t('notifsettings.push.deniedTitle') }}</p>
      <p class="pc__denied-text">{{ t('notifsettings.push.deniedText') }}</p>
    </div>
  </div>
</template>

<style scoped>
.pc {
  display: grid;
  gap: var(--vt-space-3);
}
.pc__row {
  display: flex;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  align-items: center;
}
.pc__text {
  flex: 1 1 auto;
  min-width: 0;
}
.pc__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.pc__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.pc__denied {
  display: grid;
  gap: var(--vt-space-2);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-md);
  background: var(--vt-status-warning-soft);
}
.pc__denied-title {
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
  margin: 0;
  color: var(--vt-status-warning);
  font: var(--vt-type-body-s-medium);
}
.pc__denied-text {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
