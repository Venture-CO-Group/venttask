<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtChip, VtIcon, VtInput, VtToggle, useToast, type VtIconName } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { requestJson } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import type { WorkspaceItem } from '@/shell'

/**
 * Settings · Integrations of a workspace (M6.8 G1, Figma 146:24278 + dev notes 1 and 3). Owners and
 * admins turn Google Drive on or off and may limit it to Google Workspace domains (empty = any account;
 * turning it off keeps the links as plain links). Members see the same cards read-only. The cards show
 * the drivers' live state: a "Waiting for …" badge is a HUMAN-QUEUE item, not an error. Changes are
 * saved at once and jump back with an error toast on a refusal (rule 6).
 *
 * M6.9 (dev note 2): the Claude AI switch with this month's requests against the quota (from config);
 * off → the ⌘J / ✨ / ⌘K entries disappear for everyone in the workspace (the next page load).
 */
interface State {
  can_manage: boolean
  google_drive: { enabled: boolean; allowed_domains: string[]; available: boolean }
  ai: { enabled: boolean; available: boolean; used: number; quota: number }
  /** enabled: e-mail to task is switched on (venttask.features.mail_in; off: backlog M7 — no card) */
  email: { enabled: boolean; accepting: boolean }
  calendar: { ready: boolean }
  asana: { ready: boolean }
}
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const { toast } = useToast()
const url = computed(() => `/api/v1/w/${encodeURIComponent(props.workspace.slug)}/workspace-integrations`)

const ready = ref(false)
const state = ref<State | null>(null)
const adding = ref(false)
const draft = ref('')
const invalid = ref(false)
const DOMAIN = /^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/

onMounted(async () => {
  await loadNamespace('integrations').catch(() => undefined)
  ready.value = true
  try {
    state.value = (await requestJson<{ data: State }>('GET', url.value)).data
  } catch {
    toast({ variant: 'error', title: t('integrations.admin.loadFailed') })
  }
})

async function saveDrive(change: { enabled?: boolean; allowed_domains?: string[] }): Promise<boolean> {
  const s = state.value
  if (!s) return false
  const before = { ...s.google_drive, allowed_domains: [...s.google_drive.allowed_domains] }
  s.google_drive = { ...s.google_drive, ...change }
  try {
    const saved = (await requestJson<{ data: { enabled: boolean; allowed_domains: string[] } }>('PATCH', `${url.value}/google_drive`, change)).data
    s.google_drive = { ...s.google_drive, ...saved }
    return true
  } catch {
    s.google_drive = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
    return false
  }
}

async function saveAi(enabled: boolean): Promise<void> {
  const s = state.value
  if (!s) return
  const before = s.ai.enabled
  s.ai = { ...s.ai, enabled }
  try {
    const saved = (await requestJson<{ data: { enabled: boolean } }>('PATCH', `${url.value}/ai`, { enabled })).data
    s.ai = { ...s.ai, enabled: saved.enabled }
  } catch {
    s.ai = { ...s.ai, enabled: before }
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const domains = computed(() => state.value?.google_drive.allowed_domains ?? [])
const removeDomain = (domain: string) => void saveDrive({ allowed_domains: domains.value.filter((d) => d !== domain) })
async function openAdd() {
  adding.value = true
  draft.value = ''
  invalid.value = false
  await nextTick()
  document.getElementById('wi-domain')?.focus()
}
async function addDomain() {
  const domain = draft.value.trim().toLowerCase().replace(/^@/, '')
  if (!DOMAIN.test(domain)) {
    invalid.value = true
    return
  }
  adding.value = false
  if (!domains.value.includes(domain)) await saveDrive({ allowed_domains: [...domains.value, domain] })
}

const others = computed<{ key: string; icon: VtIconName; ok: boolean; body: string; waiting: string }[]>(() => {
  const s = state.value
  if (!s) return []
  return [
    ...(s.email.enabled ? [{ key: 'email', icon: 'mail' as VtIconName, ok: s.email.accepting, body: t('integrations.admin.email.body'), waiting: t('integrations.admin.email.waiting') }] : []),
    { key: 'calendar', icon: 'calendar', ok: s.calendar.ready, body: t('integrations.admin.calendar.body'), waiting: '' },
    { key: 'asana', icon: 'plug', ok: s.asana.ready, body: t(s.asana.ready ? 'integrations.admin.asana.ready' : 'integrations.admin.asana.notReady'), waiting: t('integrations.admin.asana.waiting') },
  ]
})
</script>

<template>
  <Head :title="t('settings.nav.workspaceIntegrations')" />
  <AppShell :workspace="workspace" :title="t('settings.nav.workspaceIntegrations')" active="settings">
    <div class="st">
      <SettingsNav :workspace="workspace" active="workspaceIntegrations" />
      <section class="st__main" data-testid="workspace-integrations">
        <header>
          <h2 class="wi__title">{{ t('settings.nav.workspaceIntegrations') }}</h2>
          <p v-if="ready" class="wi__sub">{{ t('integrations.admin.subtitle') }}</p>
        </header>
        <p v-if="!ready || !state" class="wi__sub">{{ t('project.loading') }}</p>
        <template v-else>
          <p v-if="!state.can_manage" class="wi__note" role="status" data-testid="wi-readonly"><VtIcon name="lock" :size="14" />{{ t('integrations.admin.readOnly') }}</p>

          <!-- G1 · Google Drive (dev note 1) -->
          <section class="wi__card" data-integration="google_drive" aria-labelledby="wi-drive">
            <span class="wi__icon" aria-hidden="true"><VtIcon name="drive" :size="20" /></span>
            <div class="wi__text">
              <h3 id="wi-drive" class="wi__name">{{ t('integrations.admin.drive.title') }}</h3>
              <p class="wi__body">{{ t('integrations.admin.drive.body') }}</p>
            </div>
            <span v-if="!state.google_drive.available" class="wi__pill"><VtBadge tone="warning" dot data-testid="wi-drive-waiting">{{ t('integrations.admin.drive.waiting') }}</VtBadge></span>
            <VtToggle
              data-testid="wi-drive-toggle"
              :model-value="state.google_drive.enabled"
              :disabled="!state.can_manage"
              :label="t('integrations.admin.drive.toggle')"
              @update:model-value="(v: boolean) => saveDrive({ enabled: v })"
            />
          </section>
          <div v-if="state.google_drive.enabled" class="wi__domains" role="group" aria-labelledby="wi-domains" data-testid="wi-domains">
            <p id="wi-domains" class="wi__label">{{ t('integrations.admin.domains.title') }}</p>
            <div class="wi__chips">
              <VtChip
                v-for="d in domains"
                :key="d"
                selected
                :disabled="!state.can_manage"
                :aria-label="t('integrations.admin.domains.remove', { domain: d })"
                data-testid="wi-domain"
                @update:selected="removeDomain(d)"
              >@{{ d }}</VtChip>
              <span v-if="!domains.length && !state.can_manage" class="wi__body">{{ t('integrations.admin.domains.none') }}</span>
              <template v-if="state.can_manage">
                <form v-if="adding" class="wi__add" @submit.prevent="addDomain" @keydown.esc="adding = false">
                  <label class="sr" for="wi-domain">{{ t('integrations.admin.domains.label') }}</label>
                  <VtInput id="wi-domain" v-model="draft" size="sm" :invalid="invalid" :placeholder="t('integrations.admin.domains.placeholder')" aria-describedby="wi-domain-error" data-testid="wi-domain-input" @update:model-value="invalid = false" />
                  <VtButton type="submit" size="sm" variant="secondary" data-testid="wi-domain-save">{{ t('integrations.admin.domains.save') }}</VtButton>
                  <VtButton type="button" size="sm" variant="ghost" @click="adding = false">{{ t('integrations.admin.domains.cancel') }}</VtButton>
                </form>
                <VtButton v-else variant="ghost" size="sm" icon="plus" data-testid="wi-domain-add" @click="openAdd">{{ t('integrations.admin.domains.add') }}</VtButton>
              </template>
            </div>
            <p v-if="invalid" id="wi-domain-error" class="wi__error" role="alert">{{ t('integrations.admin.domains.invalid') }}</p>
            <p class="wi__hint">{{ t('integrations.admin.domains.hint') }}</p>
          </div>

          <!-- M6.9 · the Claude AI assistant (Figma 146:24278 pin 2, dev note 2). -->
          <section class="wi__card" data-integration="ai" aria-labelledby="wi-ai">
            <span class="wi__icon" aria-hidden="true"><VtIcon name="sparkle" :size="20" /></span>
            <div class="wi__text">
              <h3 id="wi-ai" class="wi__name">{{ t('integrations.admin.ai.title') }}</h3>
              <p class="wi__body">{{ t('integrations.admin.ai.body') }}</p>
            </div>
            <span class="wi__pill">
              <VtBadge v-if="!state.ai.available" tone="warning" dot data-testid="wi-ai-waiting">{{ t('integrations.admin.ai.waiting') }}</VtBadge>
              <VtBadge v-else tone="neutral" :dot="false" data-testid="wi-ai-usage">{{ t('integrations.admin.ai.usage', { used: state.ai.used, quota: state.ai.quota }) }}</VtBadge>
            </span>
            <VtToggle
              data-testid="wi-ai-toggle"
              :model-value="state.ai.enabled"
              :disabled="!state.can_manage"
              :label="t('integrations.admin.ai.toggle')"
              @update:model-value="(v: boolean) => saveAi(v)"
            />
          </section>

          <section v-for="o in others" :key="o.key" class="wi__card" :data-integration="o.key" :aria-labelledby="`wi-${o.key}`">
            <span class="wi__icon" aria-hidden="true"><VtIcon :name="o.icon" :size="20" /></span>
            <div class="wi__text">
              <h3 :id="`wi-${o.key}`" class="wi__name">{{ t(`integrations.admin.${o.key}.title`) }}</h3>
              <p class="wi__body">{{ o.body }}</p>
            </div>
            <span class="wi__pill">
              <VtBadge v-if="o.ok" tone="success" dot>{{ t('integrations.admin.ready') }}</VtBadge>
              <VtBadge v-else tone="warning" dot :data-testid="`wi-${o.key}-waiting`">{{ o.waiting }}</VtBadge>
            </span>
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
.wi__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.wi__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.wi__note {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wi__card {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.wi__icon {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-10);
  height: var(--vt-space-10);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
}
.wi__text {
  display: grid;
  flex: 1 1 calc(var(--vt-space-14) * 4);
  gap: var(--vt-space-1);
  min-width: 0;
}
.wi__name {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m-medium);
}
.wi__body,
.wi__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wi__pill {
  display: inline-flex;
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-1);
}
.wi__domains {
  display: grid;
  gap: var(--vt-space-2);
  padding: 0 var(--vt-space-4) var(--vt-space-1) calc(var(--vt-space-14) + var(--vt-space-4));
}
.wi__label {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.wi__chips {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.wi__add {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.wi__error {
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
@media (max-width: 1023.98px) {
  .st {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 767.98px) {
  .wi__domains {
    padding-left: 0;
    padding-right: 0;
  }
}
</style>
