<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { VtAvatar, VtButton, VtIcon, VtInput, VtMenu, VtModal, VtSegmented, VtSelect, VtTabs, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { HttpError } from '@/http'
import { useI18n } from '@/i18n'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import InviteModal from '@/members/InviteModal.vue'
import RemoveDialog from '@/members/RemoveDialog.vue'
import { membersApi, type InviteResult, type MemberRow, type MembersOverview } from '@/members/api'
import { useUndo } from '@/composables/useUndo'
import type { ShellProps, WorkspaceItem } from '@/shell'

/**
 * Settings · Members (Figma 116:6744, 116:7630): members with role, projects, language and last
 * activity; for owners and admins pending invitations and the invite link. Role changes show at
 * once and jump back on a refusal; revoking is undoable; removing asks (rule 4).
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const page = usePage()
const me = computed(() => ((page.props as { shell?: ShellProps }).shell?.user.sub ?? ''))
const shellProjects = computed(() => ((page.props as { shell?: ShellProps }).shell?.projects ?? []).map((p) => ({ id: p.id, name: p.name })))
const api = computed(() => membersApi(props.workspace.slug))

const data = ref<MembersOverview | null>(null)
const tab = ref('members')
const query = ref('')
const roleFilter = ref('all')
const inviteOpen = ref(false)
const removing = ref<MemberRow | null>(null)
const leaving = ref(false)
const transferTo = ref<MemberRow | null>(null)
const domain = ref('')

async function load() {
  try {
    data.value = (await api.value.overview()).data
    domain.value = data.value.invite_link?.allowed_domain ?? ''
  } catch {
    toast({ variant: 'error', title: t('members.loadFailed') })
  }
}
onMounted(load)

const tabs = computed(() => [
  { id: 'members', label: t('members.tabs.members', { count: data.value?.members.length ?? 0 }) },
  ...(data.value?.can.manage ? [{ id: 'invitations', label: t('members.tabs.invitations', { count: data.value.invitations.length }) }] : []),
])
const shown = computed(() => {
  const needle = query.value.trim().toLocaleLowerCase(locale.value)
  return (data.value?.members ?? []).filter((m) =>
    (roleFilter.value === 'all' || m.role === roleFilter.value || (roleFilter.value === 'admin' && m.role === 'owner'))
    && (needle === '' || m.name.toLocaleLowerCase(locale.value).includes(needle) || (m.email ?? '').toLocaleLowerCase(locale.value).includes(needle)))
})
const roleOptions = computed(() => ['admin', 'member', 'guest'].map((r) => ({ value: r, label: t(`members.role.${r}`) })))
const filters = computed(() => ['all', 'admin', 'member', 'guest'].map((r) => ({ value: r, label: t(`members.filter.${r}`) })))
const canEditRole = (m: MemberRow) => !!data.value?.can.manage && m.role !== 'owner' && m.sub !== me.value
const owners = computed(() => (data.value?.members ?? []).filter((m) => m.role === 'owner').length)

const relative = computed(() => new Intl.RelativeTimeFormat(locale.value, { numeric: 'auto' }))
function lastSeen(iso: string | null): string {
  if (!iso) return t('members.never')
  const minutes = Math.round((Date.parse(iso) - Date.now()) / 60000)
  if (minutes > -5) return t('members.activeNow')
  if (minutes > -60) return relative.value.format(minutes, 'minute')
  if (minutes > -1440) return relative.value.format(Math.round(minutes / 60), 'hour')
  return relative.value.format(Math.round(minutes / 1440), 'day')
}

async function changeRole(member: MemberRow, role: string) {
  const before = member.role
  member.role = role as MemberRow['role']
  try {
    await api.value.role(member.sub, role)
    toast({ variant: 'success', title: t('members.roleChanged', { name: member.name }) })
  } catch {
    member.role = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

function menuFor(member: MemberRow): VtMenuItem[] {
  const items: VtMenuItem[] = []
  if (data.value?.can.transfer && member.sub !== me.value && (member.role === 'admin' || member.role === 'member')) items.push({ key: 'transfer', label: t('members.menu.transfer') })
  if (member.sub === me.value) items.push({ key: 'leave', label: t('members.menu.leave'), danger: true, disabled: member.role === 'owner' && owners.value <= 1 })
  else if (data.value?.can.manage && (member.role !== 'owner' || data.value.can.transfer)) items.push({ key: 'remove', label: t('members.menu.remove'), danger: true })
  return items
}
function onMenu(member: MemberRow, key: string) {
  if (key === 'transfer') transferTo.value = member
  else if (key === 'leave') { leaving.value = true; removing.value = member }
  else if (key === 'remove') { leaving.value = false; removing.value = member }
}
async function transfer() {
  const to = transferTo.value
  if (!to) return
  try {
    await api.value.transfer(to.sub)
    transferTo.value = null
    toast({ variant: 'success', title: t('members.transferred', { name: to.name }) })
    router.reload()
    await load()
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
function onRemoved() {
  const gone = removing.value
  removing.value = null
  if (leaving.value) {
    router.visit('/app')
    return
  }
  toast({ variant: 'success', title: t('members.removed', { name: gone?.name ?? '' }) })
  void load()
}
function onSent(result: InviteResult) {
  toast({ variant: 'success', title: t('members.invite.sent', { count: result.invited.length }) })
  for (const skip of result.skipped) toast({ variant: 'info', title: t(`members.invite.skipped.${skip.reason}`, { email: skip.email }) })
  void load()
  tab.value = 'invitations'
}

// ---- invitations and the invite link -----------------------------------------------------------
async function resend(id: string) {
  try {
    await api.value.resend(id)
    toast({ variant: 'success', title: t('members.invitations.resent') })
    void load()
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'invitations_limit' ? t('members.invitations.limit') : t('toast.saveFailed') })
  }
}
async function revoke(id: string) {
  const before = data.value!.invitations
  data.value!.invitations = before.filter((i) => i.id !== id)
  try {
    const res = (await api.value.revoke(id)) as { undo_token: string }
    undo.offer({ token: res.undo_token, title: t('members.invitations.revoked'), onUndone: load })
  } catch {
    data.value!.invitations = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function renewLink() {
  try {
    await api.value.renewLink(domain.value.trim() === '' ? null : domain.value.trim())
    await load()
    toast({ variant: 'success', title: t('members.link.renewed') })
  } catch {
    toast({ variant: 'error', title: t('members.link.failed') })
  }
}
async function setLink(on: boolean) {
  if (on) return renewLink()
  try {
    const res = (await api.value.revokeLink()) as { undo_token: string }
    await load()
    undo.offer({ token: res.undo_token, title: t('members.link.off'), onUndone: load })
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function copyLink() {
  if (!data.value?.invite_link?.url) await renewLink()
  const url = data.value?.invite_link?.url
  if (!url) return
  try {
    await navigator.clipboard.writeText(url)
    toast({ variant: 'success', title: t('members.link.copied') })
  } catch {
    toast({ variant: 'error', title: t('members.link.copyFailed') })
  }
}
const dateTime = computed(() => new Intl.DateTimeFormat(locale.value, { month: 'short', day: 'numeric' }))
function status(i: { sent_at: string | null; expires_at: string; expired: boolean }): string {
  if (i.expired) return t('members.invitations.expired')
  const days = Math.max(1, Math.ceil((Date.parse(i.expires_at) - Date.now()) / 86400000))
  return t('members.invitations.expiresIn', { count: days })
}
</script>

<template>
  <Head :title="t('members.title')" />
  <AppShell :workspace="workspace" :title="t('members.title')" active="members">
    <div class="st">
      <SettingsNav :workspace="workspace" active="members" class="st__nav" />
      <section class="st__main">
        <header class="mb__head">
          <div>
            <h2 class="mb__title">{{ t('members.title') }}</h2>
            <p v-if="data" class="mb__sub">{{ t('members.seats', { used: data.seats.used, max: data.seats.max, guests: data.seats.guests, guestsMax: data.seats.guests_max }) }}</p>
          </div>
          <div class="mb__actions">
            <VtButton v-if="data?.can.manage" variant="secondary" icon="link" @click="copyLink">{{ t('members.link.copy') }}</VtButton>
            <VtButton v-if="data?.can.invite" variant="primary" icon="plus" @click="inviteOpen = true">{{ t('members.invite.open') }}</VtButton>
          </div>
        </header>

        <p v-if="!data" class="mb__state">{{ t('project.loading') }}</p>
        <template v-else>
          <div class="mb__scroll"><VtTabs v-model="tab" :tabs="tabs" :label="t('members.title')" /></div>

          <template v-if="tab === 'members'">
            <div class="mb__tools">
              <VtInput v-model="query" icon="search" size="sm" :placeholder="t('members.search')" :aria-label="t('members.search')" />
              <div class="mb__scroll"><VtSegmented v-model="roleFilter" :options="filters" :label="t('members.filter.label')" /></div>
            </div>
            <div class="mb__table" role="table" :aria-label="t('members.title')">
              <div class="mb__row mb__row--head" role="row">
                <span role="columnheader">{{ t('members.columns.person') }}</span>
                <span role="columnheader">{{ t('members.columns.role') }}</span>
                <span role="columnheader" class="mb__opt">{{ t('members.columns.projects') }}</span>
                <span role="columnheader" class="mb__opt">{{ t('members.columns.language') }}</span>
                <span role="columnheader" class="mb__opt">{{ t('members.columns.lastActive') }}</span>
                <span role="columnheader"><span class="mb__sr">{{ t('members.columns.actions') }}</span></span>
              </div>
              <div v-for="member in shown" :key="member.sub" class="mb__row" role="row" :data-sub="member.sub">
                <span role="cell" class="mb__person">
                  <VtAvatar :name="member.name" size="sm" alt="" />
                  <span class="mb__who"><span class="mb__name">{{ member.name }}<span v-if="member.sub === me" class="mb__you"> · {{ t('members.you') }}</span></span><span class="mb__email">{{ member.email }}</span></span>
                </span>
                <span role="cell">
                  <VtSelect v-if="canEditRole(member)" :model-value="member.role" :options="roleOptions" size="sm" :aria-label="t('members.roleOf', { name: member.name })" @update:model-value="(v) => changeRole(member, String(v))" />
                  <span v-else class="mb__role" :class="`mb__role--${member.role}`">{{ t(`members.role.${member.role}`) }}</span>
                </span>
                <span role="cell" class="mb__opt mb__muted">{{ t('members.projectCount', { count: member.projects }) }}</span>
                <span role="cell" class="mb__opt"><span class="mb__lang">{{ member.locale.toUpperCase() }}</span></span>
                <span role="cell" class="mb__opt mb__muted">{{ lastSeen(member.last_seen_at) }}</span>
                <span role="cell" class="mb__end">
                  <VtMenu v-if="menuFor(member).length > 0" :items="menuFor(member)" :label="t('members.menu.label', { name: member.name })" align="end" @select="(item) => onMenu(member, item.key)">
                    <template #trigger="slot">
                      <button type="button" class="mb__more" v-bind="slot" :aria-label="t('members.menu.label', { name: member.name })"><VtIcon name="more" :size="16" /></button>
                    </template>
                  </VtMenu>
                </span>
              </div>
              <p v-if="shown.length === 0" class="mb__state">{{ t('members.none') }}</p>
            </div>
          </template>

          <template v-else>
            <section class="link" :aria-label="t('members.link.title')">
              <div class="link__head">
                <VtIcon name="link" :size="18" />
                <div class="link__text">
                  <h3 class="link__title">{{ t('members.link.title') }}</h3>
                  <p class="link__sub">{{ t('members.link.lead') }}</p>
                </div>
                <label class="link__switch">
                  <input type="checkbox" :checked="data.invite_link?.active" :aria-label="t('members.link.title')" @change="setLink(($event.target as HTMLInputElement).checked)" />
                </label>
              </div>
              <template v-if="data.invite_link?.active">
                <div class="link__url">
                  <VtInput :model-value="data.invite_link.url ?? ''" size="sm" readonly :aria-label="t('members.link.title')" />
                  <VtButton variant="secondary" icon="copy" @click="copyLink">{{ t('members.link.copyShort') }}</VtButton>
                  <VtButton variant="ghost" icon="refresh" @click="renewLink">{{ t('members.link.reset') }}</VtButton>
                </div>
                <div class="link__fields">
                  <label class="link__field"><span>{{ t('members.link.domain') }}</span>
                    <VtInput v-model="domain" size="sm" :placeholder="t('members.link.domainPlaceholder')" @keydown.enter.prevent="renewLink" />
                  </label>
                  <p class="link__field"><span>{{ t('members.link.used') }}</span>{{ t('members.link.uses', { count: data.invite_link.uses, last: data.invite_link.last_used_at ? dateTime.format(new Date(data.invite_link.last_used_at)) : '–' }) }}</p>
                </div>
              </template>
            </section>

            <div class="mb__table" role="table" :aria-label="t('members.tabs.invitationsLabel')">
              <div class="mb__row mb__row--inv mb__row--head" role="row">
                <span role="columnheader">{{ t('members.columns.invited') }}</span>
                <span role="columnheader">{{ t('members.columns.role') }}</span>
                <span role="columnheader" class="mb__opt">{{ t('members.columns.invitedBy') }}</span>
                <span role="columnheader">{{ t('members.columns.status') }}</span>
                <span role="columnheader"><span class="mb__sr">{{ t('members.columns.actions') }}</span></span>
              </div>
              <div v-for="inv in data.invitations" :key="inv.id" class="mb__row mb__row--inv" role="row">
                <span role="cell" class="mb__person"><VtIcon name="mail" :size="16" /><span class="mb__email mb__email--main">{{ inv.email }}</span></span>
                <span role="cell" class="mb__muted">{{ t(`members.role.${inv.role}`) }}</span>
                <span role="cell" class="mb__opt mb__muted">{{ inv.invited_by.name }}</span>
                <span role="cell"><span class="mb__status" :class="{ 'is-expired': inv.expired }">{{ status(inv) }}</span></span>
                <span role="cell" class="mb__end">
                  <VtButton variant="ghost" icon="refresh" size="sm" :aria-label="t('members.invitations.resendTo', { email: inv.email })" @click="resend(inv.id)">{{ t('members.invitations.resend') }}</VtButton>
                  <VtButton variant="ghost" icon="x" size="sm" :aria-label="t('members.invitations.revokeFor', { email: inv.email })" @click="revoke(inv.id)">{{ t('members.invitations.revoke') }}</VtButton>
                </span>
              </div>
              <p v-if="data.invitations.length === 0" class="mb__state">{{ t('members.invitations.none') }}</p>
            </div>
          </template>
        </template>
      </section>
    </div>

    <InviteModal
      v-if="data"
      v-model:open="inviteOpen"
      :slug="workspace.slug"
      :workspace-name="workspace.name"
      :seats="data.seats"
      :can-invite-admins="data.can.manage"
      :projects="shellProjects"
      @sent="onSent"
    />
    <RemoveDialog
      :slug="workspace.slug"
      :workspace-name="workspace.name"
      :member="removing"
      :self="leaving"
      :others="data?.members ?? []"
      @close="removing = null"
      @done="onRemoved"
    />
    <VtModal :open="transferTo !== null" :title="t('members.transfer.title', { name: transferTo?.name ?? '' })" :close-label="t('shell.dismiss')" @update:open="(v) => !v && (transferTo = null)">
      <p class="mb__sub">{{ t('members.transfer.lead', { name: transferTo?.name ?? '' }) }}</p>
      <template #footer>
        <VtButton variant="ghost" @click="transferTo = null">{{ t('actions.cancel') }}</VtButton>
        <VtButton variant="primary" @click="transfer">{{ t('members.transfer.confirm') }}</VtButton>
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
  /* One column that never grows past its track, whatever is inside (tabs, filters, long buttons). */
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-4);
  min-width: 0;
}
.mb__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--vt-space-4);
}
.mb__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.mb__sub,
.mb__state {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.mb__actions,
.mb__tools {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
/* Tabs and filters never make the page wider than the screen: they scroll on their own. */
.mb__scroll {
  max-width: 100%;
  overflow-x: auto;
}
.mb__tools > * {
  max-width: 100%;
}
.mb__table {
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.mb__row {
  display: grid;
  grid-template-columns: minmax(0, 2.2fr) minmax(0, 1.4fr) minmax(0, 1fr) minmax(0, 0.8fr) minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--vt-space-3);
  min-height: calc(var(--vt-space-10) + var(--vt-space-1));
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.mb__row--inv {
  grid-template-columns: minmax(0, 2.2fr) minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 1.2fr) auto;
}
.mb__row:last-child {
  border-bottom: 0;
}
.mb__row--head {
  min-height: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.mb__person {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.mb__who {
  display: grid;
  min-width: 0;
}
.mb__name {
  overflow: hidden;
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.mb__you,
.mb__email,
.mb__muted {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.mb__email {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.mb__email--main {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.mb__role,
.mb__lang,
.mb__status {
  display: inline-block;
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.mb__role--owner {
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.mb__status.is-expired {
  background: var(--vt-status-danger-soft);
  color: var(--vt-status-danger);
}
.mb__end {
  display: flex;
  justify-content: flex-end;
  gap: var(--vt-space-1);
}
.mb__more {
  display: inline-grid;
  place-items: center;
  padding: var(--vt-space-1);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: none;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.mb__more:hover {
  background: var(--vt-surface-hover);
}
.mb__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
.link {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.link__head {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
}
.link__text {
  flex: 1;
}
.link__title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.link__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.link__switch input {
  width: var(--vt-space-4);
  height: var(--vt-space-4);
  accent-color: var(--vt-accent);
}
.link__url {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto auto;
  gap: var(--vt-space-2);
}
.link__fields {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--vt-space-3);
}
.link__field {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.link__field > span {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
@media (max-width: 1023.98px) {
  .st {
    grid-template-columns: minmax(0, 1fr);
  }
  .mb__opt {
    display: none;
  }
  .mb__row {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1.2fr) auto;
  }
  .mb__row--inv {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr) auto;
  }
  .link__url,
  .link__fields {
    grid-template-columns: 1fr;
  }
}
</style>
