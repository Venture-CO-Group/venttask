<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtEmptyState, VtIcon, VtMenu, VtSkeleton, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import WebhookEndpointDialog from '@/settings/webhooks/WebhookEndpointDialog.vue'
import WebhookSecretCard from '@/settings/webhooks/WebhookSecretCard.vue'
import WebhookDeliveryLog from '@/settings/webhooks/WebhookDeliveryLog.vue'
import { projectOptions, webhooksApi, type EndpointInput, type ProjectOption, type WebhookEndpoint, type WebhooksState } from '@/settings/webhooks/api'
import { eventsLabel, fieldErrors, reason, statusTone, urlLabel, type FieldErrors } from '@/settings/webhooks/format'
import type { WorkspaceItem } from '@/shell'

/**
 * M7.7 Workspace settings → Webhooks (ADR-0021, Figma 167:26626 + dev notes 1–5). Owners and admins
 * only (the server answers 404 to anyone else). The endpoints list (URL in mono, events, project,
 * Active / Failing / Disabled, last delivery), the row menu (Edit, Send test ping, Delivery log,
 * Rotate secret, Disable / Re-enable, Delete with Undo), the add / edit dialog, the signing secret,
 * the auto-disabled card and the delivery log. Empty, loading and error states; optimistic writes
 * (delete, switch, retry) jump back with an error toast (rule 6).
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const page = usePage()
const zone = computed(() => (page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC')
const api = computed(() => webhooksApi(props.workspace.slug))

const ready = ref(false)
const loading = ref(true)
const failed = ref(false)
const state = ref<WebhooksState | null>(null)
const projects = ref<ProjectOption[]>([])
const selected = ref<string | null>(null)
/** The whole secret, only in this page's memory, right after it was created or rotated. */
const secrets = reactive<Record<string, string>>({})
const busy = ref<string | null>(null)
const log = ref<InstanceType<typeof WebhookDeliveryLog> | null>(null)

const dialog = reactive<{ open: boolean; endpoint: WebhookEndpoint | null; busy: boolean; errors: FieldErrors }>({ open: false, endpoint: null, busy: false, errors: {} })

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    state.value = await api.value.list()
  } catch {
    failed.value = true
    toast({ variant: 'error', title: t('webhooks.loadFailed') })
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  await loadNamespace('webhooks').catch(() => undefined)
  ready.value = true
  await load()
  try {
    projects.value = await projectOptions(props.workspace.slug)
  } catch {
    toast({ variant: 'error', title: t('webhooks.projectsFailed') })
  }
})

const endpoints = computed(() => state.value?.endpoints ?? [])
const current = computed(() => endpoints.value.find((e) => e.id === selected.value) ?? null)
const atLimit = computed(() => (state.value ? endpoints.value.length >= state.value.max_endpoints : false))
const canAdd = computed(() => Boolean(state.value?.entitled) && !atLimit.value)

function replace(endpoint: WebhookEndpoint): void {
  if (!state.value) return
  const i = state.value.endpoints.findIndex((e) => e.id === endpoint.id)
  if (i >= 0) state.value.endpoints.splice(i, 1, endpoint)
  else state.value.endpoints.push(endpoint)
}

const relative = (iso: string): string => {
  const seconds = Math.round((new Date(iso).getTime() - Date.now()) / 1000)
  const rtf = new Intl.RelativeTimeFormat(locale.value, { numeric: 'auto' })
  const abs = Math.abs(seconds)
  if (abs < 60) return rtf.format(seconds, 'second')
  if (abs < 3600) return rtf.format(Math.round(seconds / 60), 'minute')
  if (abs < 86400) return rtf.format(Math.round(seconds / 3600), 'hour')
  return rtf.format(Math.round(seconds / 86400), 'day')
}
const day = (iso: string) => new Intl.DateTimeFormat(locale.value, { month: 'short', day: 'numeric', timeZone: zone.value }).format(new Date(iso))

function lastDelivery(e: WebhookEndpoint): { text: string; warn: boolean } {
  if (e.status === 'disabled' && e.disabled_at) return { text: t('webhooks.last.since', { date: day(e.disabled_at) }), warn: false }
  const d = e.last_delivery
  if (!d) return { text: t('webhooks.last.none'), warn: false }
  const code = d.response_code !== null ? String(d.response_code) : d.error_code === 'timeout' ? t('webhooks.log.timeout') : d.status === 'pending' && d.attempts === 0 ? t('webhooks.log.queued') : t('webhooks.log.error')
  if (d.status === 'retrying' || d.status === 'failed') return { text: t('webhooks.last.retry', { code, attempts: d.attempts, max: 8 }), warn: true }
  return { text: t('webhooks.last.code', { code, when: relative(d.at) }), warn: false }
}

function menu(e: WebhookEndpoint): VtMenuItem[] {
  const off = e.status === 'disabled'
  return [
    { key: 'edit', label: t('webhooks.menu.edit'), disabled: !state.value?.entitled },
    { key: 'ping', label: t('webhooks.menu.ping') },
    { key: 'log', label: t('webhooks.menu.log') },
    { key: 'rotate', label: t('webhooks.menu.rotate'), disabled: !state.value?.entitled },
    off ? { key: 'enable', label: t('webhooks.menu.enable'), disabled: !state.value?.entitled } : { key: 'disable', label: t('webhooks.menu.disable') },
    { key: 'delete', label: t('webhooks.menu.delete'), danger: true },
  ]
}

function onMenu(e: WebhookEndpoint, key: string): void {
  if (key === 'edit') openDialog(e)
  else if (key === 'ping') void ping(e)
  else if (key === 'log') selected.value = e.id
  else if (key === 'rotate') void rotate(e)
  else if (key === 'enable' || key === 'disable') void setActive(e, key === 'enable')
  else if (key === 'delete') void remove(e)
}

function openDialog(endpoint: WebhookEndpoint | null): void {
  Object.assign(dialog, { open: true, endpoint, busy: false, errors: {} })
}

async function save(input: EndpointInput): Promise<void> {
  dialog.busy = true
  dialog.errors = {}
  try {
    if (dialog.endpoint) {
      replace(await api.value.update(dialog.endpoint.id, dialog.endpoint.version, input))
      toast({ variant: 'success', title: t('webhooks.toast.saved') })
    } else {
      const { secret, ...created } = await api.value.create(input)
      replace(created)
      secrets[created.id] = secret
      selected.value = created.id
      toast({ variant: 'success', title: t('webhooks.toast.created') })
    }
    dialog.open = false
  } catch (error) {
    dialog.errors = fieldErrors(error)
    if (error instanceof HttpError && error.status === 409) {
      const fresh = (error.body?.current ?? null) as WebhookEndpoint | null
      if (fresh) {
        replace(fresh)
        dialog.endpoint = fresh
      }
      toast({ variant: 'info', title: t('webhooks.toast.conflict') })
    } else if (Object.keys(dialog.errors).length === 0) {
      toast({ variant: 'error', title: error instanceof HttpError && error.code === 'webhook_limit' ? t('webhooks.limit', { max: state.value?.max_endpoints ?? 20 }) : t('webhooks.dialog.saveFailed') })
    }
  } finally {
    dialog.busy = false
  }
}

/**
 * "Send test ping": queued on the `webhooks` queue (only the firewalled worker sends it). Optimistic: the
 * log opens with a "Queued" ping row at once and the toast says where the result will be; the log reloads
 * a little later. If the server refuses to queue it, the row goes and an error toast offers Retry.
 */
async function ping(e: WebhookEndpoint): Promise<void> {
  selected.value = e.id
  await nextTick()
  const temp = `pending-${Date.now()}`
  log.value?.addPending(temp)
  toast({ variant: 'success', title: t('webhooks.ping.queued'), description: t('webhooks.ping.queuedBody') })
  try {
    await api.value.ping(e.id)
    for (const ms of [2500, 8000]) setTimeout(() => void log.value?.reload(), ms)
    void log.value?.reload()
  } catch {
    log.value?.drop(temp)
    toast({ variant: 'error', title: t('webhooks.ping.failed'), action: { label: t('webhooks.ping.retry'), onAction: () => void ping(e) } })
  }
}

async function rotate(e: WebhookEndpoint): Promise<void> {
  busy.value = `rotate:${e.id}`
  selected.value = e.id
  try {
    const { secret, ...rotated } = await api.value.rotate(e.id)
    replace(rotated)
    secrets[e.id] = secret
  } catch {
    toast({ variant: 'error', title: t('webhooks.secret.rotateFailed') })
  } finally {
    busy.value = null
  }
}

async function setActive(e: WebhookEndpoint, active: boolean): Promise<void> {
  const before = { ...e }
  Object.assign(e, active ? { active: true, status: 'active', disabled_reason: null, disabled_at: null, failing_since: null } : { active: false, status: 'disabled', disabled_at: new Date().toISOString() })
  try {
    replace(await api.value.setActive(e.id, before.version, active))
    toast({ variant: 'success', title: active ? t('webhooks.toast.enabled') : t('webhooks.toast.disabled') })
  } catch (error) {
    Object.assign(e, before)
    if (error instanceof HttpError && error.status === 409 && error.body?.current) {
      replace(error.body.current as WebhookEndpoint)
      toast({ variant: 'info', title: t('webhooks.toast.conflict') })
    } else {
      toast({ variant: 'error', title: t('webhooks.toast.failed') })
    }
  }
}

async function remove(e: WebhookEndpoint): Promise<void> {
  if (!state.value) return
  const list = state.value.endpoints
  const index = list.findIndex((x) => x.id === e.id)
  list.splice(index, 1)
  if (selected.value === e.id) selected.value = null
  try {
    const { undo_token } = await api.value.remove(e.id)
    undo.offer({ token: undo_token, title: t('webhooks.toast.deleted'), onUndone: () => void load() })
  } catch {
    list.splice(index, 0, e)
    toast({ variant: 'error', title: t('webhooks.toast.failed') })
  }
}

function disabledText(e: WebhookEndpoint): string {
  const url = urlLabel(e.url)
  if (e.disabled_reason === 'failing') {
    const code = e.last_delivery?.response_code
    return code ? t('webhooks.disabled.failing', { url, code }) : t('webhooks.disabled.failingNoAnswer', { url })
  }
  if (e.disabled_reason) return t(`webhooks.disabled.${e.disabled_reason}`, { url })
  return t('webhooks.disabled.manual', { url })
}
</script>

<template>
  <Head :title="t('settings.nav.webhooks')" />
  <AppShell :workspace="workspace" :title="t('settings.nav.webhooks')" active="settings">
    <div class="st">
      <SettingsNav :workspace="workspace" active="webhooks" />
      <section class="st__main" data-testid="webhooks-settings">
        <div class="wh__card">
          <header class="wh__head">
            <span class="wh__icon" aria-hidden="true"><VtIcon name="webhook" :size="16" /></span>
            <div class="wh__text">
              <h2 class="wh__title">{{ t('settings.nav.webhooks') }}</h2>
              <p v-if="ready" class="wh__sub">{{ t('webhooks.subtitle') }}</p>
            </div>
            <VtButton v-if="ready && endpoints.length > 0" icon="plus" :disabled="!canAdd" data-testid="webhook-add" @click="openDialog(null)">{{ t('webhooks.add') }}</VtButton>
          </header>

          <p v-if="ready && state && !state.available" class="wh__note" role="status" data-testid="webhooks-waiting"><VtIcon name="info" :size="14" />{{ t('webhooks.waiting') }}</p>
          <p v-if="ready && state && !state.entitled" class="wh__note" role="status"><VtIcon name="lock" :size="14" />{{ t('webhooks.notInPlan') }}</p>
          <p v-if="ready && atLimit" class="wh__note" role="status">{{ t('webhooks.limit', { max: state?.max_endpoints ?? 20 }) }}</p>

          <div v-if="!ready || (loading && !state)" class="wh__skeleton" aria-busy="true" data-testid="webhooks-loading">
            <div v-for="i in 2" :key="i" class="wh__skeleton-row"><VtSkeleton shape="text" width="15%" /><VtSkeleton shape="text" width="70%" /></div>
          </div>
          <div v-else-if="failed && !state" class="wh__error" role="alert">
            <p>{{ t('webhooks.loadFailed') }}</p>
            <VtButton variant="secondary" icon="refresh" @click="load">{{ t('actions.retry') }}</VtButton>
          </div>
          <VtEmptyState v-else-if="endpoints.length === 0" icon="webhook" :title="t('webhooks.empty.title')" :text="t('webhooks.empty.body')" :heading-level="3" class="wh__empty" data-testid="webhooks-empty">
            <template #action>
              <VtButton icon="plus" :disabled="!canAdd" data-testid="webhook-add" @click="openDialog(null)">{{ t('webhooks.add') }}</VtButton>
            </template>
          </VtEmptyState>
          <div v-else class="wh__table" role="table" :aria-label="t('settings.nav.webhooks')">
            <div class="wh__row wh__row--head" role="row">
              <span role="columnheader">{{ t('webhooks.columns.endpoint') }}</span>
              <span role="columnheader">{{ t('webhooks.columns.events') }}</span>
              <span role="columnheader">{{ t('webhooks.columns.project') }}</span>
              <span role="columnheader">{{ t('webhooks.columns.status') }}</span>
              <span role="columnheader">{{ t('webhooks.columns.lastDelivery') }}</span>
              <span role="columnheader"><span class="wh__sr">{{ t('webhooks.columns.actions') }}</span></span>
            </div>
            <div
              v-for="e in endpoints"
              :key="e.id"
              class="wh__row"
              :class="{ 'wh__row--off': e.status === 'disabled', 'wh__row--selected': selected === e.id }"
              role="row"
              :data-testid="`webhook-row-${e.id}`"
            >
              <span role="cell" class="wh__url">
                <button type="button" class="wh__link" :title="e.url" @click="selected = selected === e.id ? null : e.id">{{ urlLabel(e.url) }}</button>
              </span>
              <span role="cell" class="wh__muted">{{ eventsLabel(e, state?.events.tasks ?? [], t) }}</span>
              <span role="cell" class="wh__muted">{{ e.project ? e.project.name : t('webhooks.allProjects') }}</span>
              <span role="cell"><VtBadge :tone="statusTone(e.status)" dot :data-testid="`webhook-status-${e.id}`">{{ t(`webhooks.status.${e.status}`) }}</VtBadge></span>
              <span role="cell" :class="lastDelivery(e).warn ? 'wh__warn' : 'wh__muted'">{{ lastDelivery(e).text }}</span>
              <span role="cell" class="wh__menu">
                <VtMenu :items="menu(e)" :label="t('webhooks.menu.label', { url: urlLabel(e.url) })" align="end" @select="(item: VtMenuItem) => onMenu(e, item.key)">
                  <template #trigger="slot">
                    <button type="button" class="wh__more" v-bind="slot" :aria-label="t('webhooks.menu.label', { url: urlLabel(e.url) })" :data-testid="`webhook-menu-${e.id}`"><VtIcon name="more" :size="16" /></button>
                  </template>
                </VtMenu>
              </span>
            </div>
          </div>
        </div>

        <template v-if="current">
          <div v-if="current.status === 'disabled'" class="wh__disabled" role="status" data-testid="webhook-disabled">
            <p class="wh__disabled-title"><VtIcon name="ban" :size="14" />{{ t('webhooks.disabled.title') }}</p>
            <p class="wh__disabled-body">{{ disabledText(current) }}</p>
            <div class="wh__disabled-actions">
              <VtButton variant="secondary" icon="send" data-testid="webhook-disabled-ping" @click="ping(current)">{{ t('webhooks.menu.ping') }}</VtButton>
              <VtButton icon="refresh" :disabled="!state?.entitled" data-testid="webhook-reenable" @click="setActive(current, true)">{{ t('webhooks.disabled.reenable') }}</VtButton>
            </div>
          </div>
          <WebhookSecretCard :endpoint="current" :secret="secrets[current.id] ?? null" :busy="busy === `rotate:${current.id}`" :zone="zone" @rotate="rotate(current)" />
          <WebhookDeliveryLog ref="log" :slug="workspace.slug" :endpoint="current" :zone="zone" @close="selected = null" />
        </template>
      </section>
    </div>

    <WebhookEndpointDialog
      v-if="state"
      v-model:open="dialog.open"
      :endpoint="dialog.endpoint"
      :groups="state.events"
      :projects="projects"
      :busy="dialog.busy"
      :errors="dialog.errors"
      @save="save"
      @ping="dialog.endpoint && ping(dialog.endpoint)"
    />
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
.wh__card {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  min-width: 0;
}
.wh__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
}
.wh__icon {
  display: grid;
  place-items: center;
  flex: none;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-status-warning);
}
.wh__text {
  flex: 1 1 calc(var(--vt-space-14) * 3);
  min-width: 0;
}
.wh__title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.wh__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wh__note {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wh__skeleton {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3);
}
.wh__skeleton-row {
  display: flex;
  gap: var(--vt-space-3);
}
.wh__error {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.wh__error p {
  margin: 0;
}
.wh__empty {
  border: 1px dashed var(--vt-border-strong);
  border-radius: var(--vt-radius-md);
}
.wh__table {
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  overflow: hidden;
}
.wh__row {
  display: grid;
  grid-template-columns: minmax(0, 1.8fr) minmax(0, 1fr) minmax(0, 1.2fr) minmax(0, 0.9fr) minmax(0, 1.3fr) calc(var(--vt-space-10));
  align-items: center;
  gap: var(--vt-space-2);
  min-height: calc(var(--vt-space-10) + var(--vt-space-1));
  padding: 0 var(--vt-space-3);
  border-bottom: 1px solid var(--vt-border-subtle);
  font: var(--vt-type-body-s);
}
.wh__row:last-child {
  border-bottom: 0;
}
.wh__row--head {
  min-height: calc(var(--vt-space-8) + var(--vt-space-1));
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.wh__row--off {
  opacity: 0.55;
}
/* The open row is marked with an accent edge, not a tint: a tinted row would push the status badge's
   text under 4.5:1 in the light theme. */
.wh__row--selected {
  box-shadow: inset calc(var(--vt-space-1) / 2) 0 0 var(--vt-accent-line);
}
.wh__url {
  min-width: 0;
}
.wh__link {
  max-width: 100%;
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-mono-s);
  text-align: start;
  overflow-wrap: anywhere;
  cursor: pointer;
}
.wh__link:hover {
  text-decoration: underline;
}
.wh__muted {
  color: var(--vt-text-secondary);
}
.wh__warn {
  color: var(--vt-status-warning);
}
.wh__menu {
  display: flex;
  justify-content: flex-end;
}
.wh__more {
  display: grid;
  place-items: center;
  padding: var(--vt-space-1);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.wh__more:hover {
  background: var(--vt-surface-hover);
}
.wh__disabled {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-status-danger-soft);
}
.wh__disabled-title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-body-s-medium);
}
.wh__disabled-body {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  overflow-wrap: anywhere;
}
.wh__disabled-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.wh__sr {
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
  .wh__row--head {
    display: none;
  }
  .wh__row {
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas: 'url menu' 'status status' 'events events' 'project project' 'last last';
    gap: var(--vt-space-1) var(--vt-space-2);
    padding: var(--vt-space-3);
  }
  .wh__row > :nth-child(1) { grid-area: url; }
  .wh__row > :nth-child(2) { grid-area: events; }
  .wh__row > :nth-child(3) { grid-area: project; }
  .wh__row > :nth-child(4) { grid-area: status; }
  .wh__row > :nth-child(5) { grid-area: last; }
  .wh__row > :nth-child(6) { grid-area: menu; }
}
</style>
