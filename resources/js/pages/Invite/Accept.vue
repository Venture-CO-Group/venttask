<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtAppIcon, VtButton, VtGlowLine, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { invitationApi } from '@/members/api'
import type { ShellProps } from '@/shell'

/**
 * Accept invitation (Figma 119:8841): who invited me to what, as which role; Accept and open, or
 * Decline. Expired, revoked or taken: says so and whom to ask. Addressed to another account:
 * says so, without showing anything of it.
 */
interface InvitationView {
  id: string
  for_me: boolean
  state: string
  workspace: { name: string; slug: string }
  role: string
  invited_by: { sub: string; name: string }
  expires_at: string
}
/**
 * M8.0: emailUnverified — ventSSO has not confirmed this account's address, so no invitation can be
 * matched to it: "confirm, then sign in again", never "another account". signInAgainUrl (token links
 * only) signs out here and back in through ventSSO, returning to this link.
 */
const props = defineProps<{ invitation: InvitationView | null; emailUnverified?: boolean; signInAgainUrl?: string | null }>()
const { t } = useI18n()
const { toast } = useToast()
const page = usePage()
const me = computed(() => (page.props as { shell?: ShellProps }).shell?.user.name ?? '')
const busy = ref(false)
const days = computed(() => (props.invitation ? Math.max(1, Math.ceil((Date.parse(props.invitation.expires_at) - Date.now()) / 86400000)) : 0))

async function accept() {
  if (!props.invitation) return
  busy.value = true
  try {
    const { data } = await invitationApi.accept(props.invitation.id)
    router.visit(`/w/${data.slug}`)
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'membership_not_confirmed' ? t('invite.notConfirmed') : t('invite.failed') })
    busy.value = false
  }
}
/** The server answers with a full visit to ventSSO (409 + location); anything else says so. */
function signInAgain(prompt: 'login' | 'select_account') {
  if (!props.signInAgainUrl) return
  busy.value = true
  const failed = () => {
    toast({ variant: 'error', title: t('invite.failed') })
    busy.value = false
  }
  router.post(props.signInAgainUrl, { prompt }, { onError: failed, onHttpException: () => { failed(); return false }, onNetworkError: () => { failed(); return false } })
}
async function decline() {
  if (!props.invitation) return
  busy.value = true
  try {
    await invitationApi.decline(props.invitation.id)
    router.visit('/app')
  } catch {
    toast({ variant: 'error', title: t('invite.failed') })
    busy.value = false
  }
}
</script>

<template>
  <Head :title="t('invite.title')" />
  <div class="inv-page">
    <VtGlowLine app="task" class="inv-page__glow" />
    <header class="inv-page__top"><VtAppIcon app="task" :size="28" /><span>{{ t('app.name') }}</span></header>
    <main class="card">
      <template v-if="invitation && invitation.for_me && invitation.state === 'pending'">
        <h1 class="card__title">{{ t('invite.join', { workspace: invitation.workspace.name }) }}</h1>
        <p class="card__lead">{{ t('invite.by', { name: invitation.invited_by.name || t('realtime.someone'), role: invitation.role }) }}</p>
        <p class="card__me">{{ t('invite.signedInAs', { name: me }) }}</p>
        <div class="card__actions">
          <VtButton variant="primary" :disabled="busy" @click="accept">{{ t('invite.accept') }}</VtButton>
          <VtButton variant="ghost" :disabled="busy" @click="decline">{{ t('invite.decline') }}</VtButton>
        </div>
        <p class="card__foot">{{ t('invite.expires', { count: days }) }}</p>
      </template>
      <template v-else-if="invitation && invitation.for_me">
        <p class="card__overline">{{ t('invite.goneState') }}</p>
        <h1 class="card__title">{{ t('invite.gone') }}</h1>
        <p class="card__lead">{{ t('invite.askAgain', { name: invitation.invited_by.name || t('realtime.someone') }) }}</p>
        <Link href="/app" class="card__link">{{ t('invite.home') }}</Link>
      </template>
      <template v-else-if="emailUnverified">
        <h1 class="card__title" data-testid="invite-unverified">{{ t('invite.unverified') }}</h1>
        <p class="card__lead">{{ t('invite.unverifiedLead') }}</p>
        <div v-if="signInAgainUrl" class="card__actions">
          <VtButton variant="primary" icon="key" :disabled="busy" data-testid="invite-sign-in-again" @click="signInAgain('login')">{{ t('invite.signInAgain') }}</VtButton>
        </div>
        <Link href="/app" class="card__link">{{ t('invite.home') }}</Link>
      </template>
      <template v-else>
        <h1 class="card__title">{{ invitation ? t('invite.otherAccount') : t('invite.gone') }}</h1>
        <p class="card__lead">{{ invitation ? t('invite.otherAccountLead', { name: me }) : t('invite.unknownLead') }}</p>
        <div v-if="invitation && signInAgainUrl" class="card__actions">
          <VtButton variant="primary" :disabled="busy" data-testid="invite-switch-account" @click="signInAgain('select_account')">{{ t('invite.switchAccount') }}</VtButton>
        </div>
        <Link href="/app" class="card__link">{{ t('invite.home') }}</Link>
      </template>
    </main>
  </div>
</template>

<style scoped>
.inv-page {
  display: grid;
  grid-template-rows: auto auto 1fr;
  min-height: 100vh;
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
}
.inv-page__top {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-4) var(--vt-space-6);
  font: var(--vt-type-body-m-medium);
}
.card {
  display: grid;
  gap: var(--vt-space-3);
  width: min(100% - var(--vt-space-8), calc(var(--vt-space-14) * 9));
  margin: auto;
  padding: var(--vt-space-6);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-xl);
  background: var(--vt-surface-1);
}
.card__title {
  margin: 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.card__lead,
.card__me,
.card__foot {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.card__foot {
  color: var(--vt-text-secondary);
}
.card__overline {
  margin: 0;
  color: var(--vt-status-warning);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.card__actions {
  display: flex;
  gap: var(--vt-space-2);
}
.card__link {
  color: var(--vt-accent);
}
</style>
