<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { useI18n } from '../../i18n'

type Role = 'owner' | 'admin' | 'member' | 'guest'

defineProps<{
  workspace: { id: string; slug: string; name: string; role: Role }
}>()

const { t } = useI18n()
</script>

<template>
  <Head :title="workspace.name" />
  <main class="workspace-home">
    <h1>{{ t('workspace.home.title', { name: workspace.name }) }}</h1>
    <p>{{ t('workspace.home.yourRole', { role: t(`workspace.role.${workspace.role}`) }) }}</p>
  </main>
</template>
