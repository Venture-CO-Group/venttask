<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtIcon, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { WebhookEndpoint } from './api'

/**
 * M7.7 Signing secret (Figma 174:27616, dev note 3): masked with an eye and Copy; the whole secret only
 * exists in this page's memory right after it was created or rotated (the server keeps it sealed and
 * shows its prefix only). Rotate → the warning box "old secret valid until …": for 24 h both v1
 * signatures go. The example headers show the scheme to verify.
 */
const props = defineProps<{ endpoint: WebhookEndpoint; secret: string | null; busy: boolean; zone: string }>()
const emit = defineEmits<{ rotate: [] }>()
const { t, locale } = useI18n()
const { toast } = useToast()

const shown = ref(false)
watch(() => props.secret, () => (shown.value = false))
const masked = computed(() => `${props.endpoint.secret_prefix}${'•'.repeat(16)}`)
const value = computed(() => (shown.value && props.secret ? props.secret : masked.value))
const until = computed(() => {
  if (!props.endpoint.previous_secret_until) return null
  try {
    return new Intl.DateTimeFormat(locale.value, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: props.zone }).format(new Date(props.endpoint.previous_secret_until))
  } catch {
    return props.endpoint.previous_secret_until
  }
})
const example = computed(() => [
  `X-VentTask-Signature: t=1733150000,v1=5c1e…${props.endpoint.previous_secret_until ? ',v1=9ab2…' : ''}`,
  'X-VentTask-Event: task.created',
  'X-VentTask-Delivery: dlv_01JE…',
])

async function copy(): Promise<void> {
  if (!props.secret) return
  try {
    await navigator.clipboard.writeText(props.secret)
    toast({ variant: 'success', title: t('webhooks.secret.copied') })
  } catch {
    toast({ variant: 'error', title: t('webhooks.secret.copyFailed') })
  }
}
</script>

<template>
  <section class="ws" :aria-labelledby="`ws-${endpoint.id}`" data-testid="webhook-secret">
    <div class="ws__head">
      <span class="ws__icon" aria-hidden="true"><VtIcon name="key" :size="16" /></span>
      <div class="ws__text">
        <h3 :id="`ws-${endpoint.id}`" class="ws__title">{{ t('webhooks.secret.title') }}</h3>
        <p class="ws__sub">{{ t('webhooks.secret.subtitle') }}</p>
      </div>
    </div>
    <div class="ws__row">
      <div class="ws__value">
        <code class="ws__code" data-testid="webhook-secret-value">{{ value }}</code>
        <button
          type="button"
          class="ws__eye"
          :disabled="!secret"
          :aria-pressed="shown"
          :aria-label="shown ? t('webhooks.secret.hide') : t('webhooks.secret.show')"
          :title="shown ? t('webhooks.secret.hide') : t('webhooks.secret.show')"
          data-testid="webhook-secret-eye"
          @click="shown = !shown"
        ><VtIcon :name="shown ? 'eye-off' : 'eye'" :size="14" /></button>
      </div>
      <VtButton variant="secondary" icon="copy" :disabled="!secret" data-testid="webhook-secret-copy" @click="copy">{{ t('webhooks.secret.copy') }}</VtButton>
      <VtButton variant="ghost" icon="refresh" :loading="busy" data-testid="webhook-secret-rotate" @click="emit('rotate')">{{ t('webhooks.secret.rotate') }}</VtButton>
    </div>
    <p class="ws__hint" role="status">{{ secret ? t('webhooks.secret.onlyOnce') : t('webhooks.secret.hidden') }}</p>
    <div v-if="until" class="ws__warn" role="status" data-testid="webhook-secret-rotated">
      <p class="ws__warn-title"><VtIcon name="clock" :size="14" />{{ t('webhooks.secret.rotated', { date: until }) }}</p>
      <p class="ws__warn-body">{{ t('webhooks.secret.overlap') }}</p>
    </div>
    <pre class="ws__example" :aria-label="t('webhooks.secret.example')">{{ example.join('\n') }}</pre>
  </section>
</template>

<style scoped>
.ws {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  min-width: 0;
}
.ws__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
}
.ws__icon {
  display: grid;
  place-items: center;
  flex: none;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-status-warning);
}
.ws__title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.ws__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ws__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.ws__value {
  display: flex;
  flex: 1 1 calc(var(--vt-space-14) * 3);
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-bg-base);
}
.ws__code {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
  font: var(--vt-type-mono-s);
}
.ws__eye {
  display: grid;
  place-items: center;
  padding: var(--vt-space-1);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.ws__eye:disabled {
  cursor: not-allowed;
  opacity: 0.5;
}
.ws__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ws__warn {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-status-warning-soft);
}
.ws__warn-title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-warning);
  font: var(--vt-type-body-s-medium);
}
.ws__warn-body {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ws__example {
  margin: 0;
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
