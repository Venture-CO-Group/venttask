<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtIcon, VtSegmented, useToast, type VtBadgeTone } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError, idempotencyKey, requestJson } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import type { WorkspaceItem } from '@/shell'

/**
 * Workspace settings → Billing (M5.1, spec 16; Figma 117:6997 is M5.2's full plan screen). The owner
 * sees the plan as ventPay last said it and starts ventPay's hosted checkout or its card page — both
 * open on ventPay's (its gateway's) own pages. No price here: the checkout shows it (the frontend
 * never computes money). Everyone else has no such page (404).
 */
interface Overview {
  connected: boolean
  plan: string | null
  status: string | null
  access: 'full' | 'read_only' | 'revoked' | null
  valid_until: string | null
  cancel_at_period_end: boolean
  subscription_state: string | null
  has_account: boolean
  synced_at: string | null
  stale: boolean
  plans: { key: string; available: boolean }[]
  currencies: string[]
}
const KNOWN_PLANS = ['free', 'team', 'business']
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const base = computed(() => `/api/v1/w/${encodeURIComponent(props.workspace.slug)}/billing`)

const ready = ref(false)
const state = ref<Overview | null>(null)
const currency = ref('EUR')
const busy = ref<string | null>(null)

onMounted(async () => {
  await loadNamespace('billing').catch(() => undefined)
  ready.value = true
  const back = new URLSearchParams(window.location.search).get('checkout')
  if (back === 'done') toast({ variant: 'success', title: t('billing.checkoutDone') })
  if (back === 'cancelled') toast({ variant: 'info', title: t('billing.checkoutCancelled') })
  await load()
})

async function load(): Promise<void> {
  try {
    state.value = (await requestJson<{ data: Overview }>('GET', base.value)).data
    if (state.value.currencies.length && !state.value.currencies.includes(currency.value)) currency.value = state.value.currencies[0]
  } catch {
    toast({ variant: 'error', title: t('billing.loadFailed') })
  }
}

const currencies = computed(() => (state.value?.currencies ?? []).map((c) => ({ value: c, label: c })))
const planName = (key: string | null) => (key === null ? t('billing.plans.none') : KNOWN_PLANS.includes(key) ? t(`billing.plans.${key}`) : key)
const holding = computed(() => !!state.value && (state.value.plan !== null || ['trialing', 'active', 'past_due', 'unpaid', 'paused'].includes(state.value.subscription_state ?? '')))
const tone = computed<VtBadgeTone>(() => (state.value?.access === 'full' ? 'success' : state.value?.access === 'read_only' ? 'warning' : 'neutral'))
const until = computed(() => {
  const iso = state.value?.valid_until
  if (!iso) return ''
  try {
    return new Intl.DateTimeFormat(locale.value, { year: 'numeric', month: 'short', day: 'numeric' }).format(new Date(iso))
  } catch {
    return ''
  }
})

function failure(error: unknown): string {
  const code = error instanceof HttpError ? error.code : null
  return code && ['billing_not_connected', 'billing_unreachable', 'plan_unavailable', 'subscription_exists', 'no_billing_account'].includes(code) ? t(`billing.errors.${code}`) : t('billing.errors.generic')
}

/** Off to ventPay's hosted page: the answer's address is used once, never stored. */
async function go(kind: 'checkout' | 'portal', plan?: string): Promise<void> {
  if (busy.value) return
  busy.value = plan ?? kind
  try {
    const body = kind === 'checkout' ? { plan, currency: currency.value } : {}
    const { data } = await requestJson<{ data: { url: string } }>('POST', `${base.value}/${kind}`, body, idempotencyKey())
    window.location.assign(data.url)
  } catch (error) {
    busy.value = null
    toast({ variant: 'error', title: failure(error) })
  }
}
</script>

<template>
  <Head :title="t('settings.nav.billing')" />
  <AppShell :workspace="workspace" :title="t('settings.nav.billing')" active="settings">
    <div class="st">
      <SettingsNav :workspace="workspace" active="billing" />
      <section class="st__main" data-testid="billing-settings">
        <header>
          <h2 class="bl__title">{{ t('settings.nav.billing') }}</h2>
          <p v-if="ready" class="bl__sub">{{ t('billing.subtitle') }}</p>
        </header>
        <p v-if="!ready || !state" class="bl__sub">{{ t('project.loading') }}</p>
        <template v-else>
          <p v-if="!state.connected" class="bl__note" role="status" data-testid="billing-not-connected"><VtIcon name="info" :size="14" />{{ t('billing.notConnected') }}</p>

          <section class="bl__card" aria-labelledby="bl-current" data-testid="billing-current">
            <div class="bl__head">
              <span class="bl__icon" aria-hidden="true"><VtIcon name="wallet" :size="20" /></span>
              <div class="bl__text">
                <h3 id="bl-current" class="bl__name">{{ t('billing.current', { plan: planName(state.plan) }) }}</h3>
                <p v-if="state.plan && until" class="bl__body">{{ state.cancel_at_period_end ? t('billing.endsOn', { date: until }) : t('billing.renewsOn', { date: until }) }}</p>
                <p v-else-if="!state.plan" class="bl__body">{{ t('billing.defaults') }}</p>
              </div>
              <VtBadge v-if="state.plan && state.access" :tone="tone" dot data-testid="billing-access">{{ t(`billing.access.${state.access}`) }}</VtBadge>
            </div>
            <p v-if="state.stale" class="bl__note" role="status" data-testid="billing-stale"><VtIcon name="alert" :size="14" />{{ t('billing.stale') }}</p>
            <p v-if="state.subscription_state === 'incomplete' && !state.plan" class="bl__note" role="status">{{ t('billing.pending') }}</p>
            <div v-if="state.connected && state.has_account" class="bl__actions">
              <VtButton variant="secondary" icon="card" :loading="busy === 'portal'" data-testid="billing-portal" @click="go('portal')">{{ t('billing.portal') }}</VtButton>
            </div>
          </section>

          <section v-if="!holding" class="bl__card" aria-labelledby="bl-choose" data-testid="billing-choose">
            <div class="bl__row">
              <h3 id="bl-choose" class="bl__name">{{ t('billing.choose') }}</h3>
              <VtSegmented v-if="currencies.length" v-model="currency" :options="currencies" :label="t('billing.currency')" :disabled="!state.connected" />
            </div>
            <ul class="bl__plans">
              <li v-for="p in state.plans" :key="p.key" class="bl__plan" :data-testid="`billing-plan-${p.key}`">
                <h4 class="bl__name">{{ planName(p.key) }}</h4>
                <p class="bl__body">{{ KNOWN_PLANS.includes(p.key) ? t(`billing.planBody.${p.key}`) : '' }}</p>
                <VtButton icon="external" :disabled="!p.available" :loading="busy === p.key" :data-testid="`billing-checkout-${p.key}`" @click="go('checkout', p.key)">{{ t('billing.subscribe') }}</VtButton>
              </li>
            </ul>
            <p class="bl__hint">{{ t('billing.priceOnCheckout') }}</p>
          </section>
        </template>
      </section>
    </div>
  </AppShell>
</template>

<style scoped>
.st {
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 3.5) minmax(0, 1fr);
  gap: var(--vt-space-6);
}
.st__main {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-4);
  min-width: 0;
}
.bl__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.bl__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.bl__note {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.bl__card {
  display: grid;
  gap: var(--vt-space-4);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.bl__head,
.bl__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
}
.bl__row {
  justify-content: space-between;
  flex-wrap: wrap;
}
.bl__icon {
  display: inline-flex;
  color: var(--vt-text-secondary);
}
.bl__text {
  flex: 1;
  min-width: 0;
}
.bl__name {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m-medium);
}
.bl__body,
.bl__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.bl__actions {
  display: flex;
  gap: var(--vt-space-2);
}
.bl__plans {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 3.5), 1fr));
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}
.bl__plan {
  display: grid;
  align-content: start;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
}
@media (max-width: 1023.98px) {
  .st {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
