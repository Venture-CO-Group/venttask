<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtBadge, VtButton, VtChip, VtIcon, VtModal, VtSelect, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n, PSEUDO_LOCALE } from '@/i18n'
import { useUndo } from '@/composables/useUndo'
import type { WorkspaceItem } from '@/shell'
import { integrationsApi, maskFeedUrl, type IntegrationKind, type Integrations } from '../integrations/api'
import { driveApi, type DriveAccount } from '@/files/drive/api'

/**
 * Settings · Integrations (M6.1 places, M6.8 I1 / I2 — Figma 136:17085 + dev notes 1–2): my calendar
 * feed (a secret URL: copy, regenerate — the old one stops at once, with Undo — what it includes) and
 * my e-mail-to-task address (copy, where new tasks land; "Waiting for ventMail inbound" while ventMail's
 * inbound routing is not live). G1 (dev note 3): my Google account for the Drive picker — connected on
 * first use from a task; Disconnect stops it at once (Undo), linked items stay as links.
 * Choices are saved at once and jump back with an error toast on a refusal (rule 6).
 * M6.10 (Figma 161:26408 + dev note 1): the feed card's states — off ("Turn on"), on ("On · 34 tasks ·
 * last fetched 12 min ago", the URL with a copy button, Regenerate link and Turn off, both after a
 * confirm; the old URL is 404 at once). The e-mail card (161:26479) stays hidden while mail-in is off.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = integrationsApi(props.workspace.slug)

const ready = ref(false)
const state = ref<Integrations | null>(null)
const busy = ref<IntegrationKind | null>(null)

async function load(): Promise<void> {
  try {
    state.value = (await api.load()).data
  } catch {
    toast({ variant: 'error', title: t('integrations.loadFailed') })
  }
}

// ---- G1 Google account -------------------------------------------------------------------------
const drive = driveApi(props.workspace.slug)
const google = ref<DriveAccount | null>(null)
async function loadGoogle(): Promise<void> {
  try {
    google.value = (await drive.account()).data
  } catch {
    google.value = null
  }
}
async function disconnectGoogle(): Promise<void> {
  const before = google.value
  if (!before) return
  google.value = { ...before, connected: false, email: null } // at once (rule 6)
  try {
    const res = await drive.disconnect()
    google.value = res.data
    undo.offer({ token: res.undo_token, title: t('integrations.google.disconnected'), onUndone: () => void loadGoogle() })
  } catch {
    google.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

onMounted(async () => {
  await loadNamespace('integrations').catch(() => undefined)
  ready.value = true
  await Promise.all([load(), loadGoogle()])
})

const several = computed(() => (state.value?.workspaces.length ?? 0) > 1)
const projectName = (id: string): string | null => {
  for (const w of state.value?.workspaces ?? []) {
    const p = w.projects.find((x) => x.id === id)
    if (p) return several.value ? t('integrations.calendar.projectIn', { project: p.name, workspace: w.name }) : p.name
  }
  return null
}

// ---- I1 calendar feed ---------------------------------------------------------------------------
const feed = computed(() => state.value?.calendar ?? null)
const chosen = computed(() => (feed.value?.project_ids ?? []).filter((id) => projectName(id) !== null))
const addable = computed(() =>
  (state.value?.workspaces ?? []).flatMap((w) =>
    w.projects
      .filter((p) => !chosen.value.includes(p.id))
      .map((p) => ({ value: p.id, label: several.value ? t('integrations.calendar.projectIn', { project: p.name, workspace: w.name }) : p.name })),
  ),
)

async function saveCalendar(change: { project_ids?: string[]; include_description?: boolean }): Promise<void> {
  const s = state.value
  if (!s?.calendar) return
  const before = JSON.parse(JSON.stringify(s)) as Integrations
  s.calendar = { ...s.calendar, ...change }
  try {
    state.value = (await api.saveCalendar(change)).data
  } catch {
    state.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
const addProject = (id: string | number) => {
  if (id) void saveCalendar({ project_ids: [...chosen.value, String(id)] })
}
const removeProject = (id: string) => void saveCalendar({ project_ids: chosen.value.filter((x) => x !== id) })

// ---- I2 e-mail to task --------------------------------------------------------------------------
const email = computed(() => state.value?.email ?? null)
const targets = computed(() =>
  (state.value?.workspaces ?? []).flatMap((w) => [
    { value: `${w.id}:`, label: several.value ? t('integrations.email.privateIn', { workspace: w.name }) : t('integrations.email.private') },
    ...w.projects
      .filter((p) => p.can_add)
      .map((p) => ({ value: `${w.id}:${p.id}`, label: several.value ? t('integrations.email.projectIn', { project: p.name, workspace: w.name }) : p.name })),
  ]),
)
const target = computed(() => (email.value?.workspace_id ? `${email.value.workspace_id}:${email.value.project_id ?? ''}` : ''))

async function chooseTarget(value: string | number): Promise<void> {
  const s = state.value
  if (!s?.email) return
  const [workspaceId, projectId] = String(value).split(':')
  if (!workspaceId) return
  const before = JSON.parse(JSON.stringify(s)) as Integrations
  s.email = { ...s.email, workspace_id: workspaceId, project_id: projectId || null }
  try {
    state.value = (await api.saveEmailTarget(workspaceId, projectId || null)).data
  } catch {
    state.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

// ---- both ---------------------------------------------------------------------------------------
async function issue(kind: IntegrationKind): Promise<void> {
  busy.value = kind
  try {
    const res = await api.issue(kind)
    state.value = res.data
    if (res.undo_token) undo.offer({ token: res.undo_token, title: t(`integrations.${kind}.regenerated`), onUndone: () => void load() })
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  } finally {
    busy.value = null
  }
}

async function turnOff(kind: IntegrationKind): Promise<void> {
  busy.value = kind
  try {
    const res = await api.turnOff(kind)
    state.value = res.data
    if (res.undo_token) undo.offer({ token: res.undo_token, title: t(`integrations.${kind}.turnedOff`), onUndone: () => void load() })
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  } finally {
    busy.value = null
  }
}

// M6.10 (161:26408): Regenerate and Turn off ask first.
const confirming = ref<'regenerate' | 'off' | null>(null)
async function confirmed() {
  const what = confirming.value
  confirming.value = null
  if (what === 'regenerate') await issue('calendar')
  else if (what === 'off') await turnOff('calendar')
}
const fetched = computed(() => {
  const at = feed.value?.last_fetched_at
  if (!at) return null
  const minutes = Math.round((new Date(at).getTime() - Date.now()) / 60000)
  const rtf = new Intl.RelativeTimeFormat(locale.value === PSEUDO_LOCALE ? 'en' : locale.value, { numeric: 'auto' })
  return Math.abs(minutes) < 60 ? rtf.format(minutes, 'minute') : Math.abs(minutes) < 1440 ? rtf.format(Math.round(minutes / 60), 'hour') : rtf.format(Math.round(minutes / 1440), 'day')
})

async function copy(text: string | null | undefined): Promise<void> {
  try {
    if (!text) throw new Error('nothing to copy')
    await navigator.clipboard.writeText(text)
    toast({ variant: 'success', title: t('integrations.copied') })
  } catch {
    toast({ variant: 'error', title: t('integrations.copyFailed') })
  }
}
</script>

<template>
  <div class="ig" data-testid="settings-integrations">
    <p v-if="!ready || !state" class="ig__state">{{ t('project.loading') }}</p>
    <template v-else>
      <!-- I1 · calendar feed (Figma 161:26408) -->
      <section class="ig__card" data-integration="calendar" aria-labelledby="ig-calendar" :data-state="feed ? 'on' : 'off'">
        <div class="ig__head">
          <span class="ig__icon" aria-hidden="true"><VtIcon name="calendar" :size="16" /></span>
          <div class="ig__text">
            <h3 id="ig-calendar" class="ig__title">{{ t('integrations.calendar.title') }}</h3>
            <p class="ig__body" data-testid="ics-state">
              {{ feed ? (fetched ? t('integrations.calendar.onFetched', { count: feed.tasks ?? 0, when: fetched }) : t('integrations.calendar.onNever', { count: feed.tasks ?? 0 })) : t('integrations.calendar.off') }}
            </p>
          </div>
          <span v-if="feed" class="ig__pill"><VtBadge tone="success" dot data-testid="ics-on">{{ t('integrations.calendar.on') }}</VtBadge></span>
          <VtButton v-else size="sm" :loading="busy === 'calendar'" data-testid="ics-create" @click="issue('calendar')">{{ t('integrations.calendar.turnOn') }}</VtButton>
        </div>
        <template v-if="feed">
          <div class="ig__row ig__row--nowrap">
            <div class="ig__field" role="group" :aria-label="t('integrations.calendar.urlLabel')" data-testid="ics-url">
              <span class="ig__value">{{ feed.url ? maskFeedUrl(feed.url) : '—' }}</span>
            </div>
            <VtButton variant="ghost" size="sm" icon="copy" :disabled="!feed.url" :aria-label="t('integrations.copy')" :title="t('integrations.copy')" data-testid="ics-copy" @click="copy(feed.url)" />
          </div>
          <div class="ig__actions">
            <VtButton variant="ghost" size="sm" icon="refresh" :loading="busy === 'calendar'" data-testid="ics-regenerate" @click="confirming = 'regenerate'">{{ t('integrations.calendar.regenerate') }}</VtButton>
            <VtButton variant="ghost" size="sm" icon="ban" :disabled="busy === 'calendar'" data-testid="ics-turn-off" @click="confirming = 'off'">{{ t('integrations.turnOff') }}</VtButton>
          </div>
          <div class="ig__row ig__row--wrap" data-testid="ics-include">
            <span class="ig__label">{{ t('integrations.calendar.include') }}</span>
            <VtChip selected disabled>{{ t('integrations.calendar.assigned') }}</VtChip>
            <VtChip
              v-for="id in chosen"
              :key="id"
              selected
              :aria-label="t('integrations.calendar.removeProject', { project: projectName(id) ?? '' })"
              data-testid="ics-project"
              @update:selected="removeProject(id)"
            >{{ projectName(id) }}</VtChip>
            <VtChip :selected="feed.include_description" data-testid="ics-descriptions" @update:selected="(v: boolean) => saveCalendar({ include_description: v })">{{ t('integrations.calendar.descriptions') }}</VtChip>
            <div v-if="addable.length" class="ig__add">
              <VtSelect
                :model-value="''"
                :options="addable"
                size="sm"
                icon="plus"
                :placeholder="t('integrations.calendar.addProject')"
                :aria-label="t('integrations.calendar.addProject')"
                data-testid="ics-add-project"
                @update:model-value="addProject"
              />
            </div>
          </div>
        </template>
        <VtModal
          :open="confirming !== null"
          :title="confirming === 'off' ? t('integrations.calendar.confirmOffTitle') : t('integrations.calendar.confirmRegenerateTitle')"
          :close-label="t('integrations.admin.domains.cancel')"
          @update:open="(v: boolean) => { if (!v) confirming = null }"
        >
          <p class="ig__body" data-testid="ics-confirm">{{ confirming === 'off' ? t('integrations.calendar.confirmOffText') : t('integrations.calendar.confirmRegenerateText') }}</p>
          <template #footer>
            <VtButton variant="ghost" @click="confirming = null">{{ t('integrations.admin.domains.cancel') }}</VtButton>
            <VtButton :variant="confirming === 'off' ? 'danger' : 'primary'" data-testid="ics-confirm-yes" @click="confirmed">{{ confirming === 'off' ? t('integrations.turnOff') : t('integrations.calendar.regenerate') }}</VtButton>
          </template>
        </VtModal>
      </section>

      <!-- I2 · e-mail to task (dev note 2) -->
      <!-- E-mail to task is behind a flag (venttask.features.mail_in, off: backlog M7) — no card at all then. -->
      <section v-if="state.email_enabled" class="ig__card" data-integration="email" aria-labelledby="ig-email">
        <div class="ig__head">
          <span class="ig__icon" aria-hidden="true"><VtIcon name="mail" :size="16" /></span>
          <div class="ig__text">
            <h3 id="ig-email" class="ig__title">{{ t('integrations.email.title') }}</h3>
            <p class="ig__body">{{ t('integrations.email.body') }}</p>
          </div>
        </div>
        <template v-if="email">
          <div class="ig__row">
            <div class="ig__field" role="group" :aria-label="t('integrations.email.addressLabel')" data-testid="email-address">
              <VtIcon name="mail" :size="16" class="ig__lead" />
              <span class="ig__value">{{ email.address ?? '—' }}</span>
            </div>
            <div class="ig__actions">
              <VtButton variant="secondary" size="sm" icon="copy" :disabled="!email.address" data-testid="email-copy" @click="copy(email.address)">{{ t('integrations.copy') }}</VtButton>
              <VtButton variant="ghost" size="sm" icon="refresh" :loading="busy === 'email'" data-testid="email-regenerate" @click="issue('email')">{{ t('integrations.regenerate') }}</VtButton>
              <VtButton variant="ghost" size="sm" :disabled="busy === 'email'" data-testid="email-turn-off" @click="turnOff('email')">{{ t('integrations.turnOff') }}</VtButton>
            </div>
          </div>
          <div class="ig__row ig__row--wrap">
            <label class="ig__label" for="ig-email-target">{{ t('integrations.email.landIn') }}</label>
            <div class="ig__target">
              <VtSelect id="ig-email-target" :model-value="target" :options="targets" data-testid="email-target" @update:model-value="chooseTarget" />
            </div>
            <span v-if="!state.email_live" class="ig__pill"><VtBadge tone="warning" dot data-testid="email-waiting">{{ t('integrations.email.waiting') }}</VtBadge></span>
          </div>
        </template>
        <div v-else class="ig__row ig__row--wrap">
          <p class="ig__body ig__grow">{{ t('integrations.email.empty') }}</p>
          <span v-if="!state.email_live" class="ig__pill"><VtBadge tone="warning" dot>{{ t('integrations.email.waiting') }}</VtBadge></span>
          <VtButton variant="secondary" size="sm" icon="mail" :loading="busy === 'email'" data-testid="email-create" @click="issue('email')">{{ t('integrations.email.create') }}</VtButton>
        </div>
      </section>

      <!-- G1 · Google account (dev note 3) -->
      <section class="ig__card" data-integration="google" aria-labelledby="ig-google">
        <div class="ig__head">
          <span class="ig__icon" aria-hidden="true"><VtIcon name="drive" :size="16" /></span>
          <div class="ig__text">
            <h3 id="ig-google" class="ig__title">{{ t('integrations.google.title') }}</h3>
            <p class="ig__body">{{ t('integrations.google.body') }}</p>
          </div>
        </div>
        <div class="ig__row" data-testid="google-state">
          <template v-if="google && !google.available">
            <span class="ig__pill"><VtBadge tone="warning" dot data-testid="google-waiting">{{ t('integrations.google.waiting') }}</VtBadge></span>
          </template>
          <template v-else-if="google?.connected">
            <span class="ig__pill"><VtBadge tone="success" dot data-testid="google-connected">{{ google.email ? t('integrations.google.connected', { email: google.email }) : t('integrations.google.connectedPlain') }}</VtBadge></span>
            <span class="ig__grow" />
            <VtButton variant="ghost" size="sm" data-testid="google-disconnect" @click="disconnectGoogle">{{ t('integrations.google.disconnect') }}</VtButton>
          </template>
          <p v-else class="ig__body" data-testid="google-not-connected">{{ t('integrations.google.notConnected') }}</p>
        </div>
      </section>
    </template>
  </div>
</template>

<style scoped>
.ig {
  display: grid;
  align-content: start;
  gap: var(--vt-space-5);
}
.ig__state {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.ig__card {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.ig__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
}
.ig__icon {
  display: inline-flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-app-task);
}
.ig__text {
  display: grid;
  flex: 1 1 auto;
  min-width: 0;
}
.ig__title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
  color: var(--vt-text-primary);
}
.ig__body {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ig__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.ig__row--wrap {
  flex-wrap: wrap;
}
.ig__row--nowrap {
  flex-wrap: nowrap;
}
.ig__grow {
  flex: 1 1 auto;
}
.ig__field {
  display: flex;
  flex: 1 1 auto;
  align-items: center;
  gap: var(--vt-space-2);
  flex-basis: calc(var(--vt-space-14) * 5);
  min-width: 0;
  height: var(--vt-space-10);
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.ig__lead {
  flex: none;
  color: var(--vt-text-secondary);
}
.ig__value {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.ig__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.ig__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ig__target {
  width: calc(var(--vt-space-14) * 4.6);
  max-width: 100%;
}
.ig__add {
  flex: 0 1 calc(var(--vt-space-14) * 3.5);
  min-width: calc(var(--vt-space-14) * 3);
}
/* The soft badge is see-through: on surface-2 its amber text falls under AA in the light theme
   (4.42:1), on surface-1 it passes — the same look, one step lighter underneath (H60). */
.ig__pill {
  display: inline-flex;
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-1);
}
@media (max-width: 767.98px) {
  .ig__field {
    flex-basis: 100%;
  }
  .ig__target {
    width: 100%;
  }
}
</style>
