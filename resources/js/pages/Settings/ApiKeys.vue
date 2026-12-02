<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { VtAvatar, VtBadge, VtButton, VtEmptyState, VtIcon, VtModal, VtSkeleton, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { useFormat } from '@/composables/useFormat'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useUndo } from '@/composables/useUndo'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import ApiKeyCreateDialog from '@/settings/apikeys/ApiKeyCreateDialog.vue'
import ApiKeyRevealDialog from '@/settings/apikeys/ApiKeyRevealDialog.vue'
import { apiKeysApi, type ApiKey, type CreatedKey } from '@/settings/apikeys/api'
import { expiresSoon, lastUsed } from '@/settings/apikeys/expiry'
import type { WorkspaceItem } from '@/shell'

/**
 * Workspace settings → API keys (M7.6, ADR-0020; Figma 167:26622 + dev notes 1–5). A member manages
 * their own keys; an owner / admin sees every member's (with whose it is) and revokes any; a guest has
 * no page (404). The list shows the prefix only. Create → one-time reveal; Revoke → confirm (danger) →
 * the key is gone at once, with a 10-second Undo (rule 4). Optimistic: the row dims at once and jumps
 * back with an error toast if the server refuses (rule 6). Empty, loading and error states.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const fmt = useFormat()
const { toast } = useToast()
const undo = useUndo()
const api = apiKeysApi(props.workspace.slug)
const narrow = useMediaQuery('(max-width: 767.98px)')

const ready = ref(false)
const loading = ref(true)
const failed = ref(false)
const keys = ref<ApiKey[]>([])
const seesAll = ref(false)
const creating = ref(false)
const revealed = ref<string | null>(null)
const confirmRevoke = ref<ApiKey | null>(null)

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    const res = await api.list()
    keys.value = res.data
    seesAll.value = res.can_see_all
  } catch {
    failed.value = true
    toast({ variant: 'error', title: t('apikeys.loadFailed'), action: { label: t('actions.retry'), onAction: () => void load() } })
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  await loadNamespace('apikeys').catch(() => undefined)
  ready.value = true
  await load()
})

function created(key: CreatedKey): void {
  keys.value = [key.data, ...keys.value.filter((k) => k.id !== key.data.id)]
  revealed.value = key.token
}

function closeReveal(): void {
  revealed.value = null // the secret leaves memory with the dialog
}

async function revoke(key: ApiKey): Promise<void> {
  confirmRevoke.value = null
  const before = { ...key }
  // By id, not by a position taken before the await: a reload may have reordered the list since (review N1).
  const put = (row: ApiKey) => {
    const at = keys.value.findIndex((k) => k.id === row.id)
    if (at >= 0) keys.value[at] = row
  }
  put({ ...key, status: 'revoked', can_revoke: false, revoked_at: new Date().toISOString() }) // at once (rule 6)
  try {
    const res = await api.revoke(key.id)
    put(res.data)
    undo.offer({
      token: res.undo_token,
      title: t('apikeys.revoked.title'),
      description: t('apikeys.revoked.body', { name: key.name }),
      duration: 10_000,
      onUndone: () => void load(),
    })
  } catch {
    put(before)
    toast({ variant: 'error', title: t('apikeys.revokeFailed') })
  }
}

const now = ref(new Date())
const ownerName = (k: ApiKey) => k.owner.name ?? t('apikeys.deletedUser')
const used = (k: ApiKey) => (k.last_used_at ? lastUsed(k.last_used_at, now.value, fmt.value.locale, undefined) : t('apikeys.never'))
const date = (iso: string) => fmt.value.date(new Date(iso))
function expiryText(k: ApiKey): string {
  if (k.status === 'revoked' && k.revoked_at) {
    const by = k.revoked_by
    return by?.system ? t('apikeys.revokedBySystem', { date: date(k.revoked_at) }) : t('apikeys.revokedBy', { name: by?.name ?? t('apikeys.deletedUser'), date: date(k.revoked_at) })
  }
  return date(k.expires_at)
}
const soon = (k: ApiKey) => k.status === 'active' && expiresSoon(k.expires_at, now.value)
const badge = (k: ApiKey): { tone: 'accent' | 'neutral' | 'danger'; label: string; dot: boolean } =>
  k.status === 'expired'
    ? { tone: 'danger', label: t('apikeys.status.expired'), dot: true }
    : k.status === 'revoked'
      ? { tone: 'neutral', label: t('apikeys.status.revoked'), dot: false }
      : { tone: k.scope === 'write' ? 'accent' : 'neutral', label: t(`apikeys.scope.${k.scope}`), dot: false }
// Owners and admins (and a phone) get the Figma's card list (173:27323); a member on a desktop the table.
const asCards = computed(() => seesAll.value || narrow.value)
</script>

<template>
  <Head :title="t('settings.nav.apiKeys')" />
  <AppShell :workspace="workspace" :title="t('settings.nav.apiKeys')" active="settings">
    <div class="st">
      <SettingsNav :workspace="workspace" active="apiKeys" />
      <section class="st__main" data-testid="api-keys">
        <div class="ak">
          <header class="ak__head">
            <span class="ak__icon" aria-hidden="true"><VtIcon name="key" :size="16" /></span>
            <div class="ak__text">
              <h2 class="ak__title">{{ t('settings.nav.apiKeys') }}</h2>
              <p v-if="ready" class="ak__sub">{{ t('apikeys.subtitle') }}</p>
            </div>
            <VtButton v-if="ready && keys.length > 0" icon="plus" data-testid="api-key-new" @click="creating = true">{{ t('apikeys.create') }}</VtButton>
          </header>

          <!-- Loading (dev note 5): skeleton rows -->
          <div v-if="!ready || loading" class="ak__skeleton" role="status" :aria-label="ready ? t('apikeys.loading') : undefined" data-testid="api-keys-loading">
            <div v-for="i in 3" :key="i" class="ak__skeleton-row">
              <VtSkeleton shape="text" width="calc(var(--vt-space-10) * 2.25)" />
              <VtSkeleton shape="text" :width="`${40 + ((i * 13) % 25)}%`" />
            </div>
          </div>

          <!-- Error: the toast offers Retry; the page offers it too -->
          <div v-else-if="failed" class="ak__error" data-testid="api-keys-error">
            <p class="ak__sub">{{ t('apikeys.loadFailed') }}</p>
            <VtButton variant="secondary" size="sm" icon="refresh" @click="load">{{ t('actions.retry') }}</VtButton>
          </div>

          <!-- Empty (173:27563) -->
          <div v-else-if="keys.length === 0" class="ak__empty" data-testid="api-keys-empty">
            <VtEmptyState icon="key" :title="t('apikeys.empty.title')" :text="t('apikeys.empty.body')" :heading-level="3">
              <template #action>
                <VtButton icon="plus" data-testid="api-key-new" @click="creating = true">{{ t('apikeys.create') }}</VtButton>
              </template>
            </VtEmptyState>
          </div>

          <!-- Owners / admins and phones: cards (173:27323) -->
          <ul v-else-if="asCards" class="ak__cards" data-testid="api-keys-list">
            <li v-for="k in keys" :key="k.id" class="ak__card" :class="{ 'ak__card--dim': k.status !== 'active' }" :data-status="k.status" data-testid="api-key-row">
              <VtAvatar v-if="seesAll" :name="ownerName(k)" size="sm" />
              <div class="ak__card-text">
                <p class="ak__name">{{ k.name }} <span class="ak__prefix">{{ k.prefix }}…</span></p>
                <p class="ak__meta">
                  {{ seesAll ? (k.last_used_at ? t('apikeys.ownerUsed', { name: ownerName(k), when: used(k) }) : t('apikeys.ownerNever', { name: ownerName(k) })) : used(k) }}
                </p>
                <p class="ak__meta" :class="{ 'ak__meta--warn': soon(k) }">
                  {{ expiryText(k) }}<VtIcon v-if="soon(k)" name="clock" :size="12" :aria-label="t('apikeys.expiresSoon')" />
                </p>
              </div>
              <span class="ak__pill"><VtBadge :tone="badge(k).tone" :dot="badge(k).dot">{{ badge(k).label }}</VtBadge></span>
              <VtButton v-if="k.can_revoke" variant="ghost" size="sm" :aria-label="t('apikeys.revokeNamed', { name: k.name })" data-testid="api-key-revoke" @click="confirmRevoke = k">{{ t('apikeys.revoke') }}</VtButton>
            </li>
          </ul>

          <!-- A member on a desktop: the table (173:27212) -->
          <div v-else class="ak__table-wrap">
            <table class="ak__table" data-testid="api-keys-list">
              <thead>
                <tr>
                  <th scope="col">{{ t('apikeys.columns.name') }}</th>
                  <th scope="col">{{ t('apikeys.columns.key') }}</th>
                  <th scope="col">{{ t('apikeys.columns.scope') }}</th>
                  <th scope="col">{{ t('apikeys.columns.lastUsed') }}</th>
                  <th scope="col">{{ t('apikeys.columns.expires') }}</th>
                  <th scope="col"><span class="ak__sr">{{ t('apikeys.columns.actions') }}</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="k in keys" :key="k.id" :class="{ 'ak__row--dim': k.status !== 'active' }" :data-status="k.status" data-testid="api-key-row">
                  <td class="ak__name">{{ k.name }}</td>
                  <td class="ak__prefix">{{ k.prefix }}…</td>
                  <td><span class="ak__pill"><VtBadge :tone="badge(k).tone" :dot="badge(k).dot">{{ badge(k).label }}</VtBadge></span></td>
                  <td class="ak__cell">{{ used(k) }}</td>
                  <td class="ak__cell" :class="{ 'ak__meta--warn': soon(k) }">
                    {{ expiryText(k) }}<VtIcon v-if="soon(k)" name="clock" :size="12" :aria-label="t('apikeys.expiresSoon')" />
                  </td>
                  <td>
                    <VtButton v-if="k.can_revoke" variant="ghost" size="sm" icon="ban" :aria-label="t('apikeys.revokeNamed', { name: k.name })" data-testid="api-key-revoke" @click="confirmRevoke = k">{{ t('apikeys.revoke') }}</VtButton>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <p v-if="ready && seesAll && keys.length > 0" class="ak__note"><VtIcon name="lock" :size="12" />{{ t('apikeys.adminNote') }}</p>
          <p v-if="ready && keys.length > 0" class="ak__note">{{ t('apikeys.footnote') }}</p>
        </div>
      </section>
    </div>

    <ApiKeyCreateDialog v-model:open="creating" :slug="workspace.slug" @created="created" />
    <ApiKeyRevealDialog :token="revealed" :slug="workspace.slug" @close="closeReveal" />
    <VtModal
      :open="confirmRevoke !== null"
      :title="confirmRevoke ? t('apikeys.revokeDialog.title', { name: confirmRevoke.name }) : ''"
      :close-label="t('apikeys.dialog.close')"
      @update:open="(v: boolean) => { if (!v) confirmRevoke = null }"
    >
      <p class="ak__sub" data-testid="api-key-revoke-confirm">{{ t('apikeys.revokeDialog.body') }}</p>
      <template #footer>
        <VtButton variant="ghost" @click="confirmRevoke = null">{{ t('apikeys.revokeDialog.cancel') }}</VtButton>
        <VtButton variant="danger" icon="ban" data-testid="api-key-revoke-yes" @click="confirmRevoke && revoke(confirmRevoke)">{{ t('apikeys.revokeDialog.confirm') }}</VtButton>
      </template>
    </VtModal>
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
  min-width: 0;
}
.ak {
  display: grid;
  gap: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  min-width: 0;
}
.ak__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.ak__icon {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-status-warning);
}
.ak__text {
  display: grid;
  flex: 1 1 calc(var(--vt-space-14) * 4);
  min-width: 0;
}
.ak__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.ak__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ak__skeleton {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.ak__skeleton-row {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-1) * 1.5) 0;
}
.ak__error {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
}
.ak__empty {
  border: 1px dashed var(--vt-border);
  border-radius: var(--vt-radius-md);
}
.ak__table-wrap {
  overflow-x: auto;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
}
.ak__table {
  width: 100%;
  border-collapse: collapse;
}
.ak__table th {
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-bottom: 1px solid var(--vt-border-subtle);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-align: start;
  white-space: nowrap;
}
.ak__table td {
  padding: var(--vt-space-1) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-10) + var(--vt-space-1));
  border-bottom: 1px solid var(--vt-border-subtle);
  vertical-align: middle;
}
.ak__table tbody tr:last-child td {
  border-bottom: 0;
}
/* Figma dims expired / revoked rows (55 % opacity); here only their name steps down — the text stays AA. */
.ak__row--dim .ak__name,
.ak__card--dim .ak__name {
  color: var(--vt-text-secondary);
}
.ak__card--dim {
  background: var(--vt-surface-1);
}
.ak__name {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  overflow-wrap: anywhere;
}
.ak__prefix {
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
  white-space: nowrap;
}
.ak__cell {
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  white-space: nowrap;
}
.ak__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ak__meta--warn {
  color: var(--vt-status-warning);
}
.ak__meta--warn :deep(svg),
.ak__cell :deep(svg) {
  margin-inline-start: calc(var(--vt-space-1) * 1.5);
  vertical-align: middle;
}
/* The soft badge is see-through: surface-1 under it keeps its text readable on the light theme (H60). */
.ak__pill {
  display: inline-flex;
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-1);
}
.ak__cards {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.ak__card {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.ak__card-text {
  display: grid;
  flex: 1 1 calc(var(--vt-space-14) * 2.5);
  min-width: 0;
}
.ak__note {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ak__sr {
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
