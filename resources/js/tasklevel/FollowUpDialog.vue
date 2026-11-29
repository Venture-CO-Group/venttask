<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtCheckbox, VtIcon, VtInput, VtModal, VtSelect } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { addDaysIso } from '@/project/dates'
import type { Member, Section } from '@/project/types'

/**
 * Figma 139:19635 "Create follow-up task": a new task linked to this one, in the same project and
 * section unless another is chosen; its assignee and due date are the user's choice. Optionally the
 * original is completed in the same step.
 */
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{
  title: string
  members: Member[]
  projects: { id: string; name: string }[]
  projectId: string | null
  sectionId: string | null
  sections: Section[]
  currentProjectId: string
  today: string
  canComplete: boolean
  busy?: boolean
}>()
const emit = defineEmits<{ create: [body: Record<string, unknown>, completeOriginal: boolean] }>()
const { t } = useI18n()

const name = ref('')
const assignee = ref('')
const due = ref<'none' | 'today' | 'tomorrow' | 'monday' | 'date'>('none')
const date = ref('')
const place = ref('')
const complete = ref(false)
watch(open, (isOpen) => {
  if (!isOpen) return
  name.value = t('tasklevel.followUp.defaultTitle', { title: props.title })
  assignee.value = ''
  due.value = 'none'
  date.value = ''
  place.value = props.projectId ? `${props.projectId}|${props.sectionId ?? ''}` : ''
  complete.value = false
})

const nextMonday = computed(() => {
  const weekday = new Date(`${props.today}T00:00:00Z`).getUTCDay()
  return addDaysIso(props.today, ((8 - weekday) % 7) || 7)
})
const memberOptions = computed(() => [{ value: '', label: t('project.assignee.none') }, ...props.members.map((m) => ({ value: m.sub, label: m.name }))])
const dueOptions = computed(() => [
  { value: 'none', label: t('project.due.none') },
  { value: 'today', label: t('project.due.today') },
  { value: 'tomorrow', label: t('project.panel.tomorrow') },
  { value: 'monday', label: t('tasklevel.followUp.nextMonday') },
  { value: 'date', label: t('tasklevel.followUp.pickDate') },
])
// The current project lists its sections; another project takes the task without a section.
const placeOptions = computed(() => [
  ...props.sections.map((s) => ({ value: `${props.currentProjectId}|${s.id}`, label: t('tasklevel.followUp.projectSection', { project: props.projects.find((p) => p.id === props.currentProjectId)?.name ?? '', section: s.name }) })),
  ...props.projects.filter((p) => p.id !== props.currentProjectId).map((p) => ({ value: `${p.id}|`, label: p.name })),
])
const dueOn = computed(() => ({ none: null, today: props.today, tomorrow: addDaysIso(props.today, 1), monday: nextMonday.value, date: date.value || null })[due.value])

function submit() {
  const value = name.value.trim()
  if (value === '' || props.busy) return
  const [projectId, sectionId] = place.value.split('|')
  emit('create', {
    title: value,
    assignee_sub: assignee.value || null,
    due_on: dueOn.value,
    ...(projectId ? { project_id: projectId, section_id: sectionId || null } : {}),
  }, complete.value)
}
</script>

<template>
  <VtModal :open="open" :title="t('tasklevel.followUp.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (open = v)">
    <form class="dlg" data-testid="follow-up-dialog" @submit.prevent="submit">
      <p class="dlg__sub">{{ t('tasklevel.followUp.subtitle', { title }) }}</p>
      <label class="dlg__field"><span>{{ t('tasklevel.followUp.name') }}</span><VtInput v-model="name" maxlength="500" autofocus data-testid="follow-up-name" /></label>
      <div class="dlg__pair">
        <label class="dlg__field"><span>{{ t('project.column.assignee') }}</span><VtSelect :model-value="assignee" :options="memberOptions" data-testid="follow-up-assignee" @update:model-value="(v) => (assignee = String(v))" /></label>
        <label class="dlg__field"><span>{{ t('project.column.due') }}</span><VtSelect :model-value="due" :options="dueOptions" data-testid="follow-up-due" @update:model-value="(v) => (due = String(v) as typeof due)" /></label>
      </div>
      <label v-if="due === 'date'" class="dlg__field"><span>{{ t('tasklevel.followUp.pickDate') }}</span><input v-model="date" class="dlg__date" type="date" :min="today" /></label>
      <label v-if="placeOptions.length > 0" class="dlg__field"><span>{{ t('tasklevel.followUp.project') }}</span><VtSelect :model-value="place" :options="placeOptions" data-testid="follow-up-project" @update:model-value="(v) => (place = String(v))" /></label>
      <VtCheckbox v-if="canComplete" v-model="complete" data-testid="follow-up-complete">{{ t('tasklevel.followUp.completeOriginal', { title }) }}</VtCheckbox>
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="open = false">{{ t('actions.cancel') }}</VtButton>
      <VtButton :loading="busy" :disabled="name.trim() === ''" data-testid="follow-up-submit" @click="submit"><VtIcon name="repeat" :size="20" />{{ t('tasklevel.followUp.submit') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.dlg {
  display: grid;
  gap: var(--vt-space-4);
}
.dlg__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.dlg__pair {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 3), 1fr));
  gap: var(--vt-space-3);
}
.dlg__field {
  display: grid;
  gap: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
}
.dlg__date {
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  color-scheme: dark;
}
</style>
