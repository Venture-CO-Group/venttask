<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3'
import { VtButton } from '@venture-co-group/ui'
import { useI18n } from '../../i18n'

const { t } = useI18n()
const form = useForm({ name: '' })
const maxFreeWorkspaces = 3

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
      <label for="workspace-name">{{ t('workspace.create.name') }}</label>
      <input id="workspace-name" v-model="form.name" name="name" autocomplete="organization" required maxlength="80" />
      <p v-if="form.errors.name" role="alert">{{ errorText(form.errors.name) }}</p>
      <VtButton type="submit" :disabled="form.processing">{{ t('workspace.create.submit') }}</VtButton>
    </form>
  </main>
</template>
