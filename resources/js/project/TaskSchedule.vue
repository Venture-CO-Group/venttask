<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtIcon, VtInput, VtMenu, VtPopover, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError, requestJson } from '@/http'
import { shortDate } from './dates'
import { choiceOf, repeatChoices } from './repeat'

/**
 * Two rows of the task panel (spec 8.1, 8.4; Figma 114:5098): Repeat — the next task is created
 * when this one is completed — and Waiting on — tasks that block this one (a mark, no scheduling).
 */
interface Blocker {
  id: string
  title: string
  completed: boolean
  due_on: string | null
}
const props = defineProps<{
  slug: string
  taskId: string
  projectId: string
  recurrence: string | null
  /** The task's due day (or today): the presets follow it. */
  baseDate: string
  isSubtask: boolean
  canEdit: boolean
  locale: string
  /** A function, so it still arrives if the panel closed while the request was on its way. */
  onDependenciesSaved?: () => void
}>()
const emit = defineEmits<{ repeat: [rule: string | null] }>()
const { t } = useI18n()
const { toast } = useToast()

// ---- repeat -------------------------------------------------------------------------------------
const choices = computed(() => repeatChoices(props.baseDate, props.locale))
const current = computed(() => choiceOf(props.recurrence, choices.value))
const repeatLabel = computed(() => (!props.recurrence ? t('project.repeat.none') : current.value ? t(`project.repeat.${current.value.key}`, current.value.values) : t('project.repeat.custom')))
const repeatItems = computed<VtMenuItem[]>(() => [
  { key: '', label: t('project.repeat.none') },
  ...choices.value.map((c) => ({ key: c.rule, label: t(`project.repeat.${c.key}`, c.values) })),
])

// ---- waiting on ---------------------------------------------------------------------------------
const blockers = ref<Blocker[]>([])
const candidates = ref<{ id: string; title: string }[]>([])
const open = ref(false)
const query = ref('')
const base = computed(() => `/api/v1/w/${props.slug}`)

async function load() {
  try {
    const data = (await requestJson<{ data: Blocker[] }>('GET', `${base.value}/tasks/${props.taskId}/dependencies`)).data
    blockers.value = Array.isArray(data) ? data : []
  } catch {
    blockers.value = []
  }
}
watch(() => props.taskId, () => void load(), { immediate: true })
defineExpose({ reload: load })

watch(open, async (isOpen) => {
  if (!isOpen || candidates.value.length > 0) return
  try {
    const data = (await requestJson<{ data: { id: string; title: string }[] }>('GET', `${base.value}/projects/${props.projectId}/tasks`)).data
    candidates.value = Array.isArray(data) ? data : []
  } catch {
    toast({ variant: 'error', title: t('project.waiting.loadFailed') })
  }
})
const offered = computed(() => {
  const needle = query.value.trim().toLocaleLowerCase(props.locale)
  const have = new Set(blockers.value.map((b) => b.id))
  return candidates.value.filter((c) => c.id !== props.taskId && !have.has(c.id) && (needle === '' || c.title.toLocaleLowerCase(props.locale).includes(needle))).slice(0, 8)
})
async function save(ids: string[]) {
  const before = blockers.value
  try {
    const data = (await requestJson<{ data: Blocker[] }>('PUT', `${base.value}/tasks/${props.taskId}/dependencies`, { blocker_ids: ids })).data
    blockers.value = Array.isArray(data) ? data : []
    props.onDependenciesSaved?.()
  } catch (error) {
    blockers.value = before
    const circle = error instanceof HttpError && error.status === 422
    toast({ variant: 'error', title: circle ? t('project.waiting.refused') : t('toast.saveFailed') })
  }
}
const add = (id: string) => {
  query.value = ''
  return save([...blockers.value.map((b) => b.id), id])
}
const remove = (id: string) => save(blockers.value.filter((b) => b.id !== id).map((b) => b.id))
</script>

<template>
  <template v-if="!isSubtask">
    <dt><VtIcon name="repeat" :size="14" /><span class="fields__label">{{ t('project.repeat.label') }}</span></dt>
    <dd>
      <VtMenu v-if="canEdit" :items="repeatItems" :label="t('project.repeat.pick', { value: repeatLabel })" @select="(item) => emit('repeat', item.key === '' ? null : item.key)">
        <template #trigger="slot"><button type="button" class="ts__value" :class="{ 'is-empty': !recurrence }" v-bind="slot">{{ repeatLabel }}</button></template>
      </VtMenu>
      <span v-else class="ts__value ts__value--static" :class="{ 'is-empty': !recurrence }">{{ repeatLabel }}</span>
      <span v-if="recurrence" class="ts__hint">{{ t('project.repeat.hint') }}</span>
    </dd>
  </template>

  <dt><VtIcon name="clock" :size="14" /><span class="fields__label">{{ t('project.waiting.label') }}</span></dt>
  <dd class="ts__waiting">
    <span v-for="b in blockers" :key="b.id" class="ts__chip" :class="{ 'is-done': b.completed }">
      {{ b.title }}<template v-if="b.due_on && !b.completed"> · {{ shortDate(b.due_on, locale) }}</template>
      <button v-if="canEdit" type="button" class="ts__x" :aria-label="t('project.waiting.remove', { title: b.title })" @click="remove(b.id)"><VtIcon name="x" :size="12" /></button>
    </span>
    <VtPopover v-if="canEdit" v-model:open="open" :label="t('project.waiting.pick')">
      <template #trigger><span class="ts__value" :class="{ 'is-empty': blockers.length === 0 }">{{ blockers.length === 0 ? t('project.waiting.none') : t('project.waiting.add') }}</span></template>
      <div class="ts__list">
        <VtInput v-model="query" size="sm" icon="search" :placeholder="t('project.waiting.search')" :aria-label="t('project.waiting.search')" />
        <button v-for="c in offered" :key="c.id" type="button" class="ts__option" @click="add(c.id)">{{ c.title }}</button>
        <p v-if="offered.length === 0" class="ts__hint">{{ t('project.waiting.nothing') }}</p>
        <p class="ts__hint">{{ t('project.waiting.hint') }}</p>
      </div>
    </VtPopover>
    <span v-else-if="blockers.length === 0" class="ts__value ts__value--static is-empty">{{ t('project.waiting.none') }}</span>
  </dd>
</template>

<style scoped>
.ts__value {
  /* WCAG 2.5.8: the value is the control's whole hit area — at least 24 × 24 px (the trigger button wraps it). */
  display: inline-flex;
  align-items: center;
  min-width: var(--vt-space-6);
  min-height: var(--vt-space-6);
  padding: 0;
  border: 0;
  background: none;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.ts__value--static {
  cursor: default;
}
.ts__value.is-empty,
.ts__hint {
  color: var(--vt-text-secondary);
}
.ts__hint {
  display: block;
  margin: 0;
  font: var(--vt-type-caption);
}
.ts__waiting {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-1);
}
.ts__chip {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
}
.ts__chip.is-done {
  color: var(--vt-text-secondary);
  text-decoration: line-through;
}
.ts__x {
  display: inline-grid;
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  cursor: pointer;
}
.ts__list {
  display: grid;
  gap: var(--vt-space-1);
  min-width: calc(var(--vt-space-14) * 4);
  padding: var(--vt-space-2);
}
.ts__option {
  padding: var(--vt-space-2);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: none;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  text-align: left;
  cursor: pointer;
}
.ts__option:hover {
  background: var(--vt-surface-hover);
}
</style>
