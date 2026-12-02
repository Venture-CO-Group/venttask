<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3'
import { VtButton, VtField, VtInput, VtSelect } from '@venture-co-group/ui'
import { useI18n } from '../../i18n'
import OnboardingFrame from '@/onboarding/OnboardingFrame.vue'

/**
 * spec 12 step 1 (Figma 119:8896, 119:8841): name a workspace and its language — or, if someone
 * already invited me, that invitation comes first ("I was invited" is the default path).
 */
const props = defineProps<{ invitations?: { id: string; workspace: string; invited_by: string; role: string }[]; workspaceLanguage?: string }>()
const { t } = useI18n()
const form = useForm({ name: '', locale: props.workspaceLanguage ?? 'en' })
const maxFreeWorkspaces = 3
// Opened from the switcher by someone who already has workspaces: give them a way back.
const page = usePage()
// M6.12: someone who deleted a workspace (maybe their only one) finds it here too, to export or restore it.
const deletedCount = computed(() => (page?.props?.shell as { deleted?: number } | null)?.deleted ?? 0)
const hasWorkspaces = computed(() => ((page?.props?.shell as { workspaces?: unknown[] } | null)?.workspaces?.length ?? 0) > 0)
const pending = computed(() => props.invitations ?? [])
const languages = computed(() => (['en', 'hu', 'de', 'ru', 'es'] as const).map((value) => ({ value, label: t(`onboarding.languages.${value}`) })))
const initial = computed(() => (form.name.trim()[0] ?? '·').toLocaleUpperCase())

function errorText(message: string | undefined): string {
  if (!message) return ''
  // The server answers with translation keys (errors.*), never with English sentences.
  return message.startsWith('errors.') ? t(message, { max: maxFreeWorkspaces }) : t('errors.validation_failed')
}

function submit(): void {
  form.post('/workspaces')
}

// "Have an invite link instead?": a pasted /join/… or /invite/… link of this site opens here.
const linkOpen = ref(false)
const link = ref('')
const linkError = ref(false)
function openLink() {
  const match = /\/(join\/[A-Za-z0-9]{32}|invite\/[A-Za-z0-9]{48})\/?$/.exec(link.value.trim())
  linkError.value = match === null
  if (match) router.visit(`/${match[1]}`)
}
</script>

<template>
  <Head :title="t('workspace.create.title')" />
  <OnboardingFrame :step="0">
    <section v-if="pending.length > 0" class="card" aria-labelledby="ob-invited">
      <h1 id="ob-invited" class="title">{{ t('onboarding.invited.title') }}</h1>
      <p class="muted">{{ t('onboarding.invited.subtitle') }}</p>
      <ul class="list">
        <li v-for="invitation in pending" :key="invitation.id" class="list__row">
          <span>
            <span class="strong">{{ invitation.workspace }}</span>
            <span class="muted">{{ t('onboarding.invited.by', { name: invitation.invited_by }) }}</span>
          </span>
          <Link :href="`/invitations/${invitation.id}`" class="link">{{ t('onboarding.invited.open') }}</Link>
        </li>
      </ul>
    </section>

    <section class="card" aria-labelledby="ob-create">
      <h1 id="ob-create" class="title">{{ pending.length > 0 ? t('onboarding.create.ownTitle') : t('onboarding.create.title') }}</h1>
      <p class="muted">{{ t('onboarding.create.subtitle') }}</p>
      <form class="form" @submit.prevent="submit">
        <div class="name">
          <span class="avatar" aria-hidden="true">{{ initial }}</span>
          <VtField :label="t('workspace.create.name')" :error="errorText(form.errors.name) || undefined" required>
            <VtInput id="workspace-name" v-model="form.name" :invalid="Boolean(form.errors.name)" :placeholder="t('onboarding.create.placeholder')" />
          </VtField>
        </div>
        <label class="field">
          <span class="muted">{{ t('onboarding.create.language') }}</span>
          <VtSelect v-model="form.locale" :options="languages" />
        </label>
        <div class="foot">
          <button v-if="!linkOpen" type="button" class="link" @click="linkOpen = true">{{ t('onboarding.create.haveLink') }}</button>
          <span v-else class="paste">
            <VtInput v-model="link" :placeholder="t('onboarding.create.pasteLink')" :invalid="linkError" :aria-label="t('onboarding.create.pasteLink')" @keydown.enter.prevent="openLink" />
            <VtButton variant="ghost" type="button" @click="openLink">{{ t('onboarding.create.openLink') }}</VtButton>
          </span>
          <span class="actions">
            <Link v-if="hasWorkspaces" href="/app" class="link">{{ t('workspace.create.cancel') }}</Link>
            <VtButton type="submit" :disabled="form.processing">{{ t('onboarding.create.continue') }}</VtButton>
          </span>
        </div>
        <p v-if="linkError" class="error" role="alert">{{ t('onboarding.create.badLink') }}</p>
      </form>
      <Link v-if="deletedCount > 0" href="/me/deleted-workspaces" class="link" data-testid="create-deleted">{{ t('shell.switcher.deleted') }}</Link>
    </section>
  </OnboardingFrame>
</template>

<style scoped>
.card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-3);
  padding: var(--vt-space-6);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.title {
  margin: 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.muted {
  display: block;
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.strong {
  display: block;
  font: var(--vt-type-body-s-medium);
}
.form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-4);
}
.name {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: end;
  gap: var(--vt-space-3);
}
.avatar {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-10);
  height: var(--vt-space-10);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-accent);
  font: var(--vt-type-heading-h3-size) / 1 var(--vt-font-display);
}
.field {
  display: grid;
  gap: var(--vt-space-1);
}
.foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
}
.actions,
.paste {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.link {
  padding: 0;
  border: 0;
  background: none;
  color: var(--vt-accent);
  font: var(--vt-type-body-s);
  text-decoration: none;
  cursor: pointer;
}
.list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.list__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
}
.error {
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-body-s);
}
</style>
