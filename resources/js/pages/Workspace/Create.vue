<script setup lang="ts">
import { computed } from 'vue'
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { VtButton, VtField, VtInput } from '@venture-co-group/ui'
import { useI18n } from '../../i18n'

const { t } = useI18n()
const form = useForm({ name: '' })
const maxFreeWorkspaces = 3
// Opened from the switcher by someone who already has workspaces: give them a way back.
const page = usePage()
const hasWorkspaces = computed(() => ((page?.props?.shell as { workspaces?: unknown[] } | null)?.workspaces?.length ?? 0) > 0)

function errorText(message: string | undefined): string {
  if (!message) return ''
  // The server answers with translation keys (errors.*), never with English sentences.
  return message.startsWith('errors.') ? t(message, { max: maxFreeWorkspaces }) : t('errors.validation_failed')
}

function submit(): void {
  form.post('/workspaces')
}
</script>

<template>
  <Head :title="t('workspace.create.title')" />
  <main class="workspace-create">
    <h1>{{ t('workspace.create.title') }}</h1>
    <p>{{ t('workspace.create.intro') }}</p>
    <form @submit.prevent="submit">
      <VtField :label="t('workspace.create.name')" :error="errorText(form.errors.name) || undefined" required>
        <VtInput id="workspace-name" v-model="form.name" :invalid="Boolean(form.errors.name)" />
      </VtField>
      <VtButton type="submit" :disabled="form.processing">{{ t('workspace.create.submit') }}</VtButton>
      <Link v-if="hasWorkspaces" href="/" class="workspace-create__cancel">{{ t('workspace.create.cancel') }}</Link>
    </form>
  </main>
</template>
