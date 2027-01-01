<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtChip, VtIcon, VtInput, useToast, type VtIconName } from '@venture-co-group/ui'
import { loadNamespace, useI18n, PSEUDO_LOCALE } from '@/i18n'
import { requestJson } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import type { WorkspaceItem } from '@/shell'
import { driveApi, type DriveAccount } from '@/files/drive/api'

/**
 * Settings · Integrations of a workspace (M6.8 G1, Figma 146:24278 + dev notes 1 and 3). Owners and
 * admins turn Google Drive on or off and may limit it to Google Workspace domains (empty = any account;
 * turning it off keeps the links as plain links). Members see the same cards read-only. The cards show
 * the drivers' live state: a "Waiting for …" badge is a HUMAN-QUEUE item, not an error. Changes are
 * saved at once and jump back with an error toast on a refusal (rule 6).
 *
 * M6.10 (Figma 161:26595 / 161:26638 / 161:26695 + dev note 2, in place of the Figma-less build): the
 * Google Workspace card — not connected (admin: an optional allowed domain, validated as a bare domain
 * with an inline error, and "Connect Google"); waiting for the Google admin's approval (requested at,
 * checked every 15 minutes, Check now, Copy admin instructions, Cancel); on. Members see it read-only
 * with a lock note and their own "My Google account · Link". The AI switch moved to Settings → AI.
 */
interface State {
  can_manage: boolean
  google_drive: {
    enabled: boolean
    allowed_domains: string[]
    available: boolean
    status: 'off' | 'pending' | 'on'
    requested_at: string | null
    enabled_by: string | null
    client_id: string | null
  }
  /** enabled: e-mail to task is switched on (venttask.features.mail_in; off: backlog M7 — no card) */
  email: { enabled: boolean; accepting: boolean }
  calendar: { ready: boolean }
  asana: { ready: boolean }
  monday: { ready: boolean }
}
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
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

// Saves run one after another and a reload never overwrites a newer local edit: an optimistic change made while
// an earlier save's reload is still in flight must not be lost to the older server snapshot.
let edits = 0
let queue: Promise<unknown> = Promise.resolve()
function saveDrive(change: { enabled?: boolean; allowed_domains?: string[] }): Promise<boolean> {
  edits++
  const run = queue.then(() => persistDrive(change))
  queue = run.catch(() => undefined)
  return run
}
async function persistDrive(change: { enabled?: boolean; allowed_domains?: string[] }): Promise<boolean> {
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

// ---- Google Workspace (161:26595 / 161:26638 / 161:26695) ----------------------------------------
const domain = ref('')
const domainError = ref(false)
const google = computed(() => state.value?.google_drive ?? null)
async function connectGoogle() {
  const raw = domain.value.trim().toLowerCase()
  if (raw !== '' && !DOMAIN.test(raw)) {
    domainError.value = true
    document.getElementById('wi-google-domain')?.focus()
    return
  }
  domainError.value = false
  const before = state.value!.google_drive
  state.value!.google_drive = { ...before, status: raw === '' ? 'on' : 'pending', requested_at: new Date().toISOString() }
  const ok = await saveDrive({ enabled: true, allowed_domains: raw === '' ? [] : [raw] })
  if (ok) await reload()
  else state.value!.google_drive = before
}
async function cancelGoogle() {
  if (await saveDrive({ enabled: false })) await reload()
}
const checking = ref(false)
async function checkNow() {
  checking.value = true
  try {
    const next = (await requestJson<{ data: { status: State['google_drive']['status']; requested_at: string | null } }>('POST', `${url.value}/google_drive/check`)).data
    state.value!.google_drive = { ...state.value!.google_drive, ...next }
    toast(next.status === 'on' ? { variant: 'success', title: t('integrations.admin.google.confirmed') } : { variant: 'info', title: t('integrations.admin.google.stillWaiting') })
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  } finally {
    checking.value = false
  }
}
async function copyInstructions() {
  const g = google.value
  try {
    await navigator.clipboard.writeText(t('integrations.admin.google.instructions', { domain: g?.allowed_domains.join(', ') ?? '', client: g?.client_id ?? t('integrations.admin.google.noClient') }))
    toast({ variant: 'success', title: t('integrations.copied') })
  } catch {
    toast({ variant: 'error', title: t('integrations.copyFailed') })
  }
}
async function reload() {
  const seen = edits
  try {
    const next = (await requestJson<{ data: State }>('GET', url.value)).data
    if (seen === edits) state.value = next
  } catch {
    // the optimistic state stays; the next visit reads it again
  }
}
const requested = computed(() => {
  const at = google.value?.requested_at
  return at ? new Intl.DateTimeFormat(locale.value === PSEUDO_LOCALE ? 'en' : locale.value, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(at)) : ''
})
const googleLine = computed(() => {
  const g = google.value
  if (!g || g.status === 'off') return t('integrations.admin.google.offBody')
  const domains = g.allowed_domains.join(', ')
  if (g.status === 'pending') return t('integrations.admin.google.pendingBody', { domain: domains })
  return g.enabled_by ? t('integrations.admin.google.onBody', { name: g.enabled_by, domains: domains || t('integrations.admin.domains.none') }) : t('integrations.admin.google.onPlain', { domains: domains || t('integrations.admin.domains.none') })
})

// My own Google account (161:26695): linking starts at Google and comes back here.
const drive = driveApi(props.workspace.slug)
const me = ref<DriveAccount | null>(null)
onMounted(async () => {
  try {
    me.value = (await drive.account()).data
  } catch {
    me.value = null
  }
})
const linkMine = () => window.location.assign(drive.connectUrl(window.location.pathname))

const others = computed<{ key: string; icon: VtIconName; ok: boolean; body: string; waiting: string }[]>(() => {
  const s = state.value
  if (!s) return []
  return [
    ...(s.email.enabled ? [{ key: 'email', icon: 'mail' as VtIconName, ok: s.email.accepting, body: t('integrations.admin.email.body'), waiting: t('integrations.admin.email.waiting') }] : []),
    { key: 'calendar', icon: 'calendar', ok: s.calendar.ready, body: t('integrations.admin.calendar.body'), waiting: '' },
    { key: 'asana', icon: 'plug', ok: s.asana.ready, body: t(s.asana.ready ? 'integrations.admin.asana.ready' : 'integrations.admin.asana.notReady'), waiting: t('integrations.admin.asana.waiting') },
    { key: 'monday', icon: 'plug', ok: s.monday.ready, body: t(s.monday.ready ? 'integrations.admin.monday.ready' : 'integrations.admin.monday.notReady'), waiting: t('integrations.admin.monday.waiting') },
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
          <!-- M6.10 · Google Workspace (161:26595 admin off, 161:26638 waiting, 161:26695 member) -->
          <section class="wi__google" data-integration="google_drive" aria-labelledby="wi-drive" :data-status="google!.status">
            <div class="wi__head">
              <span class="wi__icon wi__icon--sm" aria-hidden="true"><VtIcon name="drive" :size="16" /></span>
              <div class="wi__text">
                <h3 id="wi-drive" class="wi__name">{{ t('integrations.admin.google.title') }}</h3>
                <p class="wi__body" data-testid="wi-google-line">{{ googleLine }}</p>
              </div>
              <span v-if="!google!.available" class="wi__pill"><VtBadge tone="warning" dot data-testid="wi-drive-waiting">{{ t('integrations.admin.drive.waiting') }}</VtBadge></span>
              <span class="wi__pill">
                <VtBadge v-if="google!.status === 'on'" tone="success" dot data-testid="wi-google-badge">{{ t('integrations.admin.google.on') }}</VtBadge>
                <VtBadge v-else-if="google!.status === 'pending'" tone="warning" dot data-testid="wi-google-badge">{{ t('integrations.admin.google.pending') }}</VtBadge>
                <VtBadge v-else tone="neutral" dot data-testid="wi-google-badge">{{ t('integrations.admin.google.off') }}</VtBadge>
              </span>
            </div>

            <p v-if="!state.can_manage" class="wi__note" data-testid="wi-readonly"><VtIcon name="lock" :size="12" aria-hidden="true" />{{ t('integrations.admin.google.lock') }}</p>

            <!-- Not connected (admin): the allowed domain and Connect -->
            <form v-if="state.can_manage && google!.status === 'off'" class="wi__connect" novalidate @submit.prevent="connectGoogle">
              <label class="wi__label" for="wi-google-domain">{{ t('integrations.admin.google.domain') }}</label>
              <VtInput
                id="wi-google-domain"
                v-model="domain"
                :invalid="domainError"
                :placeholder="t('integrations.admin.domains.placeholder')"
                :aria-describedby="domainError ? 'wi-google-error' : 'wi-google-hint'"
                data-testid="wi-domain-input"
                @update:model-value="domainError = false"
              />
              <p v-if="domainError" id="wi-google-error" class="wi__error" role="alert" data-testid="wi-domain-error"><VtIcon name="alert" :size="12" aria-hidden="true" />{{ t('integrations.admin.google.domainInvalid') }}</p>
              <p v-else id="wi-google-hint" class="wi__hint">{{ t('integrations.admin.domains.hint') }}</p>
              <div><VtButton type="submit" icon="plug" data-testid="wi-google-connect">{{ t('integrations.admin.google.connect') }}</VtButton></div>
            </form>

            <!-- Waiting for the Google admin -->
            <template v-if="google!.status === 'pending'">
              <div class="wi__wait" data-testid="wi-google-pending">
                <p class="wi__wait-title"><VtIcon name="clock" :size="14" aria-hidden="true" />{{ t('integrations.admin.google.requested', { date: requested }) }}</p>
                <p class="wi__wait-text">{{ t('integrations.admin.google.pendingText') }}</p>
              </div>
              <div v-if="state.can_manage" class="wi__actions">
                <VtButton variant="secondary" icon="refresh" :loading="checking" data-testid="wi-google-check" @click="checkNow">{{ t('integrations.admin.google.checkNow') }}</VtButton>
                <VtButton variant="ghost" icon="copy" data-testid="wi-google-copy" @click="copyInstructions">{{ t('integrations.admin.google.copy') }}</VtButton>
                <VtButton variant="ghost" icon="x" data-testid="wi-google-cancel" @click="cancelGoogle">{{ t('integrations.admin.google.cancel') }}</VtButton>
              </div>
            </template>

            <!-- On (admin): the allowed domains and Turn off -->
            <template v-if="state.can_manage && google!.status === 'on'">
              <div class="wi__domains" role="group" aria-labelledby="wi-domains" data-testid="wi-domains">
                <p id="wi-domains" class="wi__label">{{ t('integrations.admin.domains.title') }}</p>
                <div class="wi__chips">
                  <VtChip v-for="d in domains" :key="d" selected :aria-label="t('integrations.admin.domains.remove', { domain: d })" data-testid="wi-domain" @update:selected="removeDomain(d)">@{{ d }}</VtChip>
                  <form v-if="adding" class="wi__add" @submit.prevent="addDomain" @keydown.esc="adding = false">
                    <label class="sr" for="wi-domain">{{ t('integrations.admin.domains.label') }}</label>
                    <VtInput id="wi-domain" v-model="draft" size="sm" :invalid="invalid" :placeholder="t('integrations.admin.domains.placeholder')" aria-describedby="wi-domain-error" data-testid="wi-domain-add-input" @update:model-value="invalid = false" />
                    <VtButton type="submit" size="sm" variant="secondary" data-testid="wi-domain-save">{{ t('integrations.admin.domains.save') }}</VtButton>
                    <VtButton type="button" size="sm" variant="ghost" @click="adding = false">{{ t('integrations.admin.domains.cancel') }}</VtButton>
                  </form>
                  <VtButton v-else variant="ghost" size="sm" icon="plus" data-testid="wi-domain-add" @click="openAdd">{{ t('integrations.admin.domains.add') }}</VtButton>
                </div>
                <p v-if="invalid" id="wi-domain-error" class="wi__error" role="alert"><VtIcon name="alert" :size="12" aria-hidden="true" />{{ t('integrations.admin.google.domainInvalid') }}</p>
              </div>
              <div class="wi__actions">
                <VtButton variant="ghost" icon="ban" data-testid="wi-google-off" @click="cancelGoogle">{{ t('integrations.admin.google.turnOff') }}</VtButton>
              </div>
            </template>

            <!-- My Google account (161:26695) -->
            <div v-if="google!.status === 'on' && google!.available && me" class="wi__mine" data-testid="wi-google-mine">
              <div class="wi__text">
                <p class="wi__label">{{ t('integrations.admin.google.mine') }}</p>
                <p class="wi__body">{{ me.connected ? (me.email ? t('integrations.google.connected', { email: me.email }) : t('integrations.google.connectedPlain')) : t('integrations.admin.google.notLinked') }}</p>
              </div>
              <VtButton v-if="!me.connected" variant="secondary" size="sm" data-testid="wi-google-link" @click="linkMine">{{ t('integrations.admin.google.link') }}</VtButton>
            </div>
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
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.wi__google {
  display: grid;
  gap: var(--vt-space-3);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.wi__head {
  flex-wrap: wrap;
}
.wi__head,
.wi__mine {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-width: 0;
}
.wi__icon--sm {
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
}
.wi__connect {
  display: grid;
  gap: var(--vt-space-2);
}
.wi__wait {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-status-warning-soft);
}
.wi__wait-title {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  margin: 0;
  color: var(--vt-status-warning);
  font: var(--vt-type-body-s-medium);
}
.wi__wait-text {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wi__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.wi__mine {
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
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

</style>
