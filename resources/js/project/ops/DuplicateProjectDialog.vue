<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { VtButton, VtCheckbox, VtIcon, VtInput, VtModal, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { sidebarChanged } from '@/sidebar/api'
import { templatesApi, type DuplicateIncludeKey } from '@/templates/api'

/**
 * M6.10 extra 3 — "Duplicate project…" (Figma 156:26171, dev note 3 of 156:26360): Name; Include —
 * sections & tasks, subtasks, custom fields & rules, assignees, dates (shifted to a chosen start),
 * comments (attachments stay with the original tasks: a file belongs to one task). The copy opens;
 * its Undo puts it in the trash (rule 4).
 */
// commentsAllowed: a private project's comments are copied by its admins only (closing review, security #3).
const props = withDefaults(defineProps<{ slug: string; project: { id: string; name: string }; today: string; commentsAllowed?: boolean }>(), { commentsAllowed: true })
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const ready = ref(false)
onMounted(() => void loadNamespace('projectops').catch(() => undefined).then(() => (ready.value = true)))

const name = ref('')
onMounted(() => void loadNamespace('projectops').then(() => (name.value = t('projectops.manager.copyName', { name: props.project.name }))).catch(() => (name.value = props.project.name)))
const include = ref<Record<DuplicateIncludeKey, boolean>>({ tasks: true, subtasks: true, fields: true, assignees: false, dates: false, comments: false })
const startOn = ref(props.today)
const rows = computed<{ key: DuplicateIncludeKey; label: string; needsTasks: boolean }[]>(() => [
  { key: 'tasks', label: t('projectops.duplicate.tasks'), needsTasks: false },
  { key: 'subtasks', label: t('projectops.duplicate.subtasks'), needsTasks: true },
  { key: 'fields', label: t('projectops.duplicate.fields'), needsTasks: false },
  { key: 'assignees', label: t('projectops.duplicate.assignees'), needsTasks: true },
  { key: 'dates', label: t('projectops.duplicate.dates'), needsTasks: true },
  ...(props.commentsAllowed ? [{ key: 'comments' as const, label: t('projectops.duplicate.comments'), needsTasks: true }] : []),
])
const busy = ref(false)
async function submit() {
  const value = name.value.trim()
  if (value === '' || busy.value) return
  busy.value = true
  try {
    const res = await templatesApi(props.slug).duplicateProject(props.project.id, { name: value, start_on: include.value.dates ? startOn.value || null : null, include: { ...include.value } })
    emit('close')
    sidebarChanged()
    undo.offer({ token: res.undo_token, title: t('projectops.duplicate.done', { name: res.data.name }), onUndone: () => { sidebarChanged(); router.visit(`/w/${props.slug}/p/${props.project.id}`) } })
    router.visit(`/w/${props.slug}/p/${res.data.id}`)
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'template_too_large' ? t('projectops.duplicate.tooLarge') : t('projectops.duplicate.failed') })
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <VtModal v-if="ready" :open="true" :title="t('projectops.duplicate.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <form class="dp" data-testid="duplicate-project" @submit.prevent="submit">
      <label class="dp__field">
        <span class="dp__label">{{ t('projectops.duplicate.name') }}</span>
        <VtInput v-model="name" maxlength="120" autofocus data-testid="duplicate-project-name" />
      </label>
      <fieldset class="dp__options">
        <legend class="dp__label">{{ t('projectops.duplicate.include') }}</legend>
        <template v-for="row in rows" :key="row.key">
          <VtCheckbox v-model="include[row.key]" :disabled="row.needsTasks && !include.tasks" :data-testid="`duplicate-project-${row.key}`">{{ row.label }}</VtCheckbox>
          <label v-if="row.key === 'dates' && include.dates && include.tasks" class="dp__start">
            <span class="dp__label">{{ t('projectops.duplicate.startOn') }}</span>
            <VtInput v-model="startOn" type="date" icon="calendar" data-testid="duplicate-project-start" />
          </label>
          <p v-if="row.key === 'comments' && include.comments && include.tasks" class="dp__note"><VtIcon name="paperclip" :size="12" />{{ t('projectops.duplicate.commentsNote') }}</p>
        </template>
      </fieldset>
      <button type="submit" hidden />
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
      <VtButton icon="copy" :loading="busy" :disabled="name.trim() === ''" data-testid="duplicate-project-submit" @click="submit">{{ t('projectops.duplicate.submit') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.dp {
  display: grid;
  gap: var(--vt-space-4);
}
.dp__field,
.dp__start {
  display: grid;
  gap: var(--vt-space-2);
}
.dp__start {
  max-width: calc(var(--vt-space-14) * 4);
  margin-left: var(--vt-space-6);
}
.dp__label {
  padding: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.dp__options {
  display: grid;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  border: 0;
}
.dp__note {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0 0 0 var(--vt-space-6);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
