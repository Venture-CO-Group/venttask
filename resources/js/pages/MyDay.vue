<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { useI18n } from '@/i18n'
import MomentumLine from '@/components/MomentumLine.vue'

defineProps<{ name: string; done: number; total: number }>()
const { t } = useI18n()
</script>

<template>
  <Head :title="t('nav.myDay')" />
  <main>
    <h1>{{ t('myDay.greeting', { name }) }}</h1>
    <p>{{ t('myDay.summary', { done, total }) }}</p>
    <MomentumLine :done="done" :total="total" />
  </main>
</template>
