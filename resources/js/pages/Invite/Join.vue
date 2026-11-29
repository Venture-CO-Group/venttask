<script setup lang="ts">
import { ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { VtAppIcon, VtButton, VtGlowLine, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { invitationApi } from '@/members/api'

/** Join with an invite link (spec 5.4): as a Member, if the address is in the allowed domain. */
const props = defineProps<{ token: string; workspace: { name: string; slug: string } | null }>()
const { t } = useI18n()
const { toast } = useToast()
const busy = ref(false)

async function join() {
  busy.value = true
  try {
    const { data } = await invitationApi.join(props.token)
    router.visit(`/w/${data.slug}`)
  } catch (error) {
    const code = error instanceof HttpError ? error.code : null
    toast({ variant: 'error', title: code === 'invite_link_domain' ? t('invite.domain') : code === 'invitation_gone' ? t('invite.gone') : t('invite.failed') })
    busy.value = false
  }
}
</script>

<template>
  <Head :title="t('invite.title')" />
  <div class="inv-page">
    <VtGlowLine app="task" />
    <header class="inv-page__top"><VtAppIcon app="task" :size="28" /><span>{{ t('app.name') }}</span></header>
    <main class="card">
      <template v-if="workspace">
        <h1 class="card__title">{{ t('invite.join', { workspace: workspace.name }) }}</h1>
        <p class="card__lead">{{ t('invite.linkLead') }}</p>
        <div class="card__actions"><VtButton variant="primary" :disabled="busy" @click="join">{{ t('invite.joinButton') }}</VtButton></div>
      </template>
      <template v-else>
        <h1 class="card__title">{{ t('invite.gone') }}</h1>
        <p class="card__lead">{{ t('invite.linkGone') }}</p>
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
.card__lead {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.card__actions {
  display: flex;
  gap: var(--vt-space-2);
}
.card__link {
  color: var(--vt-accent);
}
</style>
