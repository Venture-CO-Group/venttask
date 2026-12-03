<script setup lang="ts">
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import { VtAppIcon, VtButton, VtGlowLine } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * M8.0: the signed-out invitee's page (Figma frame to draw — the Accept invitation card's look,
 * 119:8841). Who invited them to which workspace and to which address (masked), and one way on:
 * sign in or create the Venture account with that address; ventSSO brings them back to accept.
 * An invite link names the workspace only. A link that does not work says nothing about anything.
 */
const props = defineProps<{
  kind: 'invitation' | 'link'
  valid: boolean
  workspace: string | null
  invitedBy: string | null
  email: string | null
  signInUrl: string
}>()
const { t } = useI18n()
const inviter = computed(() => props.invitedBy || t('realtime.someone'))
</script>

<template>
  <Head :title="t('invite.title')" />
  <div class="inv-page">
    <VtGlowLine app="task" />
    <header class="inv-page__top"><VtAppIcon app="task" :size="28" /><span>{{ t('app.name') }}</span></header>
    <main id="main" class="card" data-testid="invite-welcome">
      <template v-if="valid && workspace">
        <h1 class="card__title">{{ t('invite.join', { workspace }) }}</h1>
        <template v-if="kind === 'invitation'">
          <p class="card__lead">{{ t('invite.public.lead', { name: inviter, workspace }) }}</p>
          <p v-if="email" class="card__lead" data-testid="invite-address">{{ t('invite.public.address', { email }) }}</p>
        </template>
        <p v-else class="card__lead">{{ t('invite.public.linkLead', { workspace }) }}</p>
        <div class="card__actions">
          <VtButton variant="primary" icon="key" :href="signInUrl" data-testid="invite-sign-in">{{ t('invite.public.signIn') }}</VtButton>
        </div>
      </template>
      <template v-else>
        <h1 class="card__title">{{ t('invite.public.invalidTitle') }}</h1>
        <p class="card__lead">{{ t('invite.public.invalidLead') }}</p>
        <div class="card__actions">
          <VtButton variant="secondary" :href="signInUrl" data-testid="invite-sign-in">{{ t('invite.public.signInPlain') }}</VtButton>
        </div>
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
  overflow-wrap: anywhere;
}
.card__title {
  margin: 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.card__lead {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
</style>
