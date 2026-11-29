<script setup lang="ts">
import { ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { VtButton, VtInput, VtModal, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import IconPicker from './IconPicker.vue'
import { sidebarApi } from './api'

/** A new project from the sidebar's + (M6.1 U6): its name and, if wanted, an icon; then it opens. */
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ slug: string }>()
const { t } = useI18n()
const { toast } = useToast()
const name = ref('')
const icon = ref<string | null>(null)
const busy = ref(false)
watch(open, (isOpen) => {
  if (!isOpen) return
  name.value = ''
  icon.value = null
})

async function create() {
  const value = name.value.trim()
  if (value === '' || busy.value) return
  busy.value = true
  try {
    const { data } = await sidebarApi(props.slug).createProject(value, icon.value)
    open.value = false
    router.visit(`/w/${props.slug}/p/${data.id}`)
  } catch {
    toast({ variant: 'error', title: t('projectsPage.createFailed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <VtModal :open="open" :title="t('projectsPage.new')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (open = v)">
    <form class="np" data-testid="new-project" @submit.prevent="create">
      <label class="np__field"
        ><span>{{ t('projectsPage.name') }}</span>
        <VtInput v-model="name" autofocus maxlength="120" data-testid="new-project-name" />
      </label>
      <div class="np__field">
        <span id="np-icon">{{ t('projectSettings.general.icon') }}</span>
        <IconPicker v-model="icon" :label="t('projectSettings.general.icon')" />
      </div>
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="open = false">{{ t('actions.cancel') }}</VtButton>
      <VtButton :loading="busy" :disabled="name.trim() === ''" data-testid="new-project-create" @click="create">{{ t('projectsPage.create') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.np {
  display: grid;
  gap: var(--vt-space-4);
}
.np__field {
  display: grid;
  gap: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
}
</style>
