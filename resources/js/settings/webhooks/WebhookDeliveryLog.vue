<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { VtBadge, VtButton, VtChip, VtIcon, VtSkeleton, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { webhooksApi, type Delivery, type WebhookEndpoint } from './api'
import { deliveryBadge, reason, urlLabel } from './format'

/**
 * M7.7 Delivery log (Figma 174:27662, dev note 4): All / Failed, status (code, Timeout, Error), event,
 * delivery id, attempts n / 8, duration, time; a row expands to its next retry and last error (never a
 * response body — none is stored, ADR-0021). Retry now (a retrying one) / Resend (a delivered or given
 * up one, while its payload is kept: 7 days). Optimistic: the row shows "Queued" at once and jumps back
 * with an error toast if the server refuses.
 */
const props = defineProps<{ slug: string; endpoint: WebhookEndpoint; zone: string }>()
const emit = defineEmits<{ close: [] }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const api = computed(() => webhooksApi(props.slug))

const filter = ref<'all' | 'failed'>('all')
const items = ref<Delivery[]>([])
const failed = ref(0)
const cursor = ref<string | null>(null)
const loading = ref(true)
const error = ref(false)
const open = ref<string | null>(null)

async function load(more = false): Promise<void> {
  loading.value = true
  error.value = false
  try {
    const page = await api.value.deliveries(props.endpoint.id, filter.value, more ? cursor.value : null)
    items.value = more ? [...items.value, ...page.items] : page.items
    failed.value = page.failed
    cursor.value = page.next_cursor
  } catch {
    error.value = true
    toast({ variant: 'error', title: t('webhooks.log.loadFailed') })
  } finally {
    loading.value = false
  }
}
onMounted(() => void load())
watch([filter, () => props.endpoint.id], () => void load())

/** A ping the page just asked for: shown at once as "Queued" (optimistic); dropped if the server refused it. */
function addPending(id: string): void {
  const now = new Date().toISOString()
  items.value = [{ id, delivery_id: `dlv_${id}`, event_type: 'ping', status: 'pending', attempts: 0, max_attempts: 8, response_code: null, duration_ms: null, error_code: null, next_attempt_at: now, last_attempt_at: null, created_at: now, payload_kept: false }, ...items.value]
}
function drop(id: string): void {
  items.value = items.value.filter((d) => d.id !== id)
}
defineExpose({ addPending, drop, reload: () => load() })

const time = (iso: string) => new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit', timeZone: props.zone }).format(new Date(iso))
const when = (iso: string) => new Intl.DateTimeFormat(locale.value, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: props.zone }).format(new Date(iso))
const number = (n: number) => new Intl.NumberFormat(locale.value).format(n)
const retrying = (d: Delivery) => d.status === 'retrying' || (d.status === 'pending' && d.attempts > 0)

async function retry(d: Delivery): Promise<void> {
  const before = { ...d }
  Object.assign(d, retrying(d) ? { next_attempt_at: new Date().toISOString() } : { status: 'pending', attempts: 0, error_code: null })
  try {
    const res = await api.value.retry(props.endpoint.id, d.id)
    Object.assign(d, { status: res.status, attempts: res.attempts })
    toast({ variant: 'success', title: t('webhooks.toast.requeued') })
  } catch (e) {
    Object.assign(d, before)
    const code = e instanceof HttpError ? e.code : null
    const final = code === 'webhook_payload_expired' || code === 'webhook_owner_changed'
    const title = code === 'webhook_payload_expired' ? t('webhooks.log.expired') : code === 'webhook_owner_changed' ? t('webhooks.log.ownerChanged') : t('webhooks.log.retryFailed')
    toast({ variant: 'error', title, ...(final ? {} : { action: { label: t('webhooks.ping.retry'), onAction: () => void retry(d) } }) })
  }
}
</script>

<template>
  <section class="wl" :aria-label="t('webhooks.log.of', { url: urlLabel(endpoint.url) })" data-testid="webhook-log">
    <div class="wl__head">
      <h3 class="wl__title">{{ t('webhooks.log.of', { url: urlLabel(endpoint.url) }) }}</h3>
      <div class="wl__filters" role="group" :aria-label="t('webhooks.log.title')">
        <VtChip :selected="filter === 'all'" data-testid="webhook-log-all" @update:selected="filter = 'all'">{{ t('webhooks.log.all') }}</VtChip>
        <VtChip :selected="filter === 'failed'" data-testid="webhook-log-failed" @update:selected="filter = 'failed'">{{ t('webhooks.log.failed', { count: failed }) }}</VtChip>
      </div>
      <p class="wl__kept">{{ t('webhooks.log.kept') }}</p>
      <button type="button" class="wl__close" :aria-label="t('webhooks.log.close')" :title="t('webhooks.log.close')" @click="emit('close')"><VtIcon name="x" :size="16" /></button>
    </div>

    <div v-if="loading && items.length === 0" class="wl__skeleton" aria-busy="true">
      <VtSkeleton v-for="i in 3" :key="i" shape="text" />
    </div>
    <p v-else-if="error && items.length === 0" class="wl__empty" role="alert">{{ t('webhooks.log.loadFailed') }}</p>
    <p v-else-if="items.length === 0" class="wl__empty" data-testid="webhook-log-empty">{{ t('webhooks.log.empty') }}</p>
    <div v-else class="wl__table" role="table" :aria-label="t('webhooks.log.title')">
      <div class="wl__row wl__row--head" role="row">
        <span role="columnheader">{{ t('webhooks.log.columns.status') }}</span>
        <span role="columnheader">{{ t('webhooks.log.columns.event') }}</span>
        <span role="columnheader" class="wl__wide">{{ t('webhooks.log.columns.delivery') }}</span>
        <span role="columnheader">{{ t('webhooks.log.columns.attempts') }}</span>
        <span role="columnheader" class="wl__wide">{{ t('webhooks.log.columns.duration') }}</span>
        <span role="columnheader">{{ t('webhooks.log.columns.time') }}</span>
        <span role="columnheader"><span class="wl__sr">{{ t('webhooks.columns.actions') }}</span></span>
      </div>
      <template v-for="d in items" :key="d.id">
        <div class="wl__row" :class="{ 'wl__row--open': open === d.id }" role="row" :data-testid="`webhook-delivery-${d.id}`">
          <span role="cell"><VtBadge :tone="deliveryBadge(d, t).tone" dot>{{ deliveryBadge(d, t).label }}</VtBadge></span>
          <span role="cell" class="wl__mono">{{ d.event_type }}</span>
          <span role="cell" class="wl__mono wl__muted wl__wide">
            <button type="button" class="wl__expand" :aria-expanded="open === d.id" :aria-label="t('webhooks.log.details')" @click="open = open === d.id ? null : d.id">{{ d.delivery_id.slice(0, 12) }}…</button>
          </span>
          <span role="cell" :class="{ wl__warn: d.status !== 'succeeded' && d.attempts > 1 }">{{ t('webhooks.log.attempts', { attempts: d.attempts, max: d.max_attempts }) }}</span>
          <span role="cell" class="wl__wide" :class="{ wl__warn: d.error_code === 'timeout' }">{{ d.duration_ms === null ? '—' : t('webhooks.log.duration', { ms: number(d.duration_ms) }) }}</span>
          <span role="cell">{{ time(d.last_attempt_at ?? d.created_at) }}</span>
          <span role="cell" class="wl__action">
            <VtButton
              v-if="d.payload_kept"
              size="sm"
              :variant="retrying(d) ? 'secondary' : 'ghost'"
              :icon="retrying(d) || d.status === 'failed' ? 'refresh' : 'send'"
              :data-testid="`webhook-retry-${d.id}`"
              @click="retry(d)"
            >{{ retrying(d) || d.status === 'failed' ? t('webhooks.log.retry') : t('webhooks.log.resend') }}</VtButton>
          </span>
        </div>
        <div v-if="open === d.id" class="wl__details" role="row">
          <p role="cell">{{ d.next_attempt_at && retrying(d) ? t('webhooks.log.next', { when: when(d.next_attempt_at) }) : t('webhooks.log.noNext') }}</p>
          <p v-if="d.error_code" class="wl__mono wl__muted">{{ t('webhooks.log.reason', { reason: reason(d.error_code, t) }) }}</p>
          <p class="wl__mono wl__muted">{{ d.delivery_id }}</p>
        </div>
      </template>
    </div>
    <VtButton v-if="cursor" variant="ghost" :loading="loading" @click="load(true)">{{ t('webhooks.log.more') }}</VtButton>
  </section>
</template>

<style scoped>
.wl {
  display: grid;
  gap: var(--vt-space-3);
  min-width: 0;
}
.wl__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
}
.wl__title {
  flex: 1 1 100%;
  margin: 0;
  font: var(--vt-type-body-s-medium);
  overflow-wrap: anywhere;
}
.wl__filters {
  display: flex;
  gap: var(--vt-space-2);
}
.wl__kept {
  flex: 1;
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-align: end;
}
.wl__close {
  display: grid;
  place-items: center;
  padding: var(--vt-space-1);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.wl__table {
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  overflow: hidden;
}
.wl__row {
  display: grid;
  grid-template-columns: minmax(0, 0.8fr) minmax(0, 1.2fr) minmax(0, 1.2fr) minmax(0, 0.7fr) minmax(0, 0.7fr) minmax(0, 0.5fr) minmax(0, 1fr);
  align-items: center;
  gap: var(--vt-space-2);
  min-height: calc(var(--vt-space-10) + var(--vt-space-1));
  padding: 0 var(--vt-space-3);
  border-bottom: 1px solid var(--vt-border-subtle);
  font: var(--vt-type-body-s);
  color: var(--vt-text-secondary);
}
.wl__row--head {
  min-height: calc(var(--vt-space-8) + var(--vt-space-1));
  background: var(--vt-surface-2);
  font: var(--vt-type-caption);
}
.wl__row--open {
  background: var(--vt-surface-2);
}
.wl__mono {
  font: var(--vt-type-mono-s);
  color: var(--vt-text-primary);
  overflow-wrap: anywhere;
}
.wl__muted {
  color: var(--vt-text-secondary);
}
.wl__warn {
  color: var(--vt-status-warning);
}
.wl__expand {
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font: inherit;
  cursor: pointer;
  text-decoration: underline dotted;
}
.wl__action {
  display: flex;
  justify-content: flex-end;
}
.wl__details {
  display: grid;
  gap: var(--vt-space-1);
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wl__details p {
  margin: 0;
}
.wl__empty {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.wl__skeleton {
  display: grid;
  gap: var(--vt-space-2);
}
.wl__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
@media (max-width: 767.98px) {
  .wl__row {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 0.8fr) minmax(0, 1.2fr);
    padding: var(--vt-space-2) var(--vt-space-3);
  }
  .wl__wide,
  .wl__row > span:nth-child(6) {
    display: none;
  }
  .wl__kept {
    flex-basis: 100%;
    text-align: start;
  }
}
</style>
