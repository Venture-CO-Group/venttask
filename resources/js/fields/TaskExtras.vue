<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtIcon, VtInput, VtPopover, VtSelect, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { displayValue, fieldsApi, hueVar, listOf, taskExtrasOf, type CustomField, type FieldValue, type Label, type TaskExtrasPayload } from './api'

/**
 * A task's labels and its projects' custom fields, as rows of the panel's field list (spec 8.1,
 * 8.3). Each change shows at once and jumps back with a toast if the server refuses it.
 */
const props = defineProps<{
  slug: string
  taskId: string
  canEdit: boolean
  members: { sub: string; name: string }[]
  locale: string
  /**
   * Called after a change was saved — a function, not an event: the save may finish after the panel
   * closed, and an unmounted component's events go nowhere while the list still has to catch up.
   */
  onSaved?: () => void
  /**
   * Rule 7 (M6.3): runs a write with the task's current version and adopts the new one (the
   * panel's useTaskDetail.versioned). A 409 is handled there; here the change jumps back.
   */
  versioned: <T>(write: (version: number) => Promise<{ result: T; version: number }>) => Promise<T>
}>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const api = computed(() => fieldsApi(props.slug))
function saved() {
  emit('changed')
  props.onSaved?.()
}

const extras = ref<TaskExtrasPayload | null>(null)
const all = ref<Label[]>([])
const failed = ref(false)
const labelsOpen = ref(false)
const multiOpen = ref<string | null>(null)

async function load() {
  try {
    const [mine, labels] = await Promise.all([api.value.taskExtras(props.taskId), api.value.labels()])
    extras.value = taskExtrasOf(mine.data)
    all.value = listOf<Label>(labels.data)
    failed.value = false
  } catch {
    extras.value = null // the panel still works without them; nothing here was changed
    failed.value = true
  }
}
watch(() => props.taskId, () => void load(), { immediate: true })
defineExpose({ reload: load })

const mine = computed(() => all.value.filter((l) => extras.value?.labels.includes(l.id)))
const people = computed(() => Object.fromEntries(props.members.map((m) => [m.sub, m.name])))
const writable = computed(() => props.canEdit && (extras.value?.editable ?? false))

async function toggleLabel(id: string, on: boolean) {
  if (!extras.value) return
  const before = extras.value.labels
  extras.value.labels = on ? [...before, id] : before.filter((x) => x !== id)
  try {
    const ids = extras.value.labels
    await props.versioned(async (version) => {
      const answer = await api.value.setLabels(props.taskId, ids, version)
      return { result: answer, version: answer.meta?.version ?? version }
    })
    saved()
  } catch (error) {
    if (extras.value) extras.value.labels = before
    // 409: the panel took the task as it is now and said so.
    if (!(error instanceof HttpError && error.status === 409)) toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function setValue(field: CustomField, value: FieldValue) {
  if (!extras.value) return
  const before = extras.value.values[field.id]
  extras.value.values = { ...extras.value.values, [field.id]: value }
  try {
    await props.versioned(async (version) => {
      const answer = await api.value.setValue(props.taskId, field.id, value, version)
      return { result: answer, version: answer.data?.version ?? version }
    })
    saved()
  } catch (error) {
    if (extras.value) extras.value.values = { ...extras.value.values, [field.id]: before ?? null }
    if (error instanceof HttpError && error.status === 409) return
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'custom_fields_not_in_plan' ? t('fields.notInPlan') : t('fields.valueRefused', { field: field.name }) })
  }
}
const selectOptions = (field: CustomField) => [{ value: '', label: t('fields.empty') }, ...field.options.map((o) => ({ value: o.id, label: o.name }))]
const personOptions = computed(() => [{ value: '', label: t('fields.empty') }, ...props.members.map((m) => ({ value: m.sub, label: m.name }))])
function toggleOption(field: CustomField, id: string, on: boolean) {
  const current = (extras.value?.values[field.id] as string[] | undefined) ?? []
  void setValue(field, on ? [...current, id] : current.filter((x) => x !== id))
}
const shown = (field: CustomField) => displayValue(field, extras.value?.values[field.id], props.locale, people.value)
</script>

<template>
  <dt><VtIcon name="tag" :size="14" /><span class="fields__label">{{ t('project.panel.labels') }}</span></dt>
  <dd class="tx__labels" :aria-busy="extras === null && !failed ? 'true' : undefined">
    <span v-for="label in mine" :key="label.id" class="tx__tag" :style="{ '--tag': hueVar(label.color) }">{{ label.name }}</span>
    <VtPopover v-if="canEdit && extras" v-model:open="labelsOpen" :label="t('fields.pickLabels')">
      <template #trigger><span class="tx__value" :class="{ 'is-empty': mine.length === 0 }">{{ mine.length === 0 ? t('project.panel.noLabels') : t('fields.editLabels') }}</span></template>
      <div class="tx__list">
        <label v-for="label in all" :key="label.id" class="tx__check">
          <input type="checkbox" :checked="extras.labels.includes(label.id)" @change="toggleLabel(label.id, ($event.target as HTMLInputElement).checked)" />
          <span class="tx__dot" :style="{ background: hueVar(label.color) }" aria-hidden="true" />{{ label.name }}
        </label>
        <p v-if="all.length === 0" class="tx__none">{{ t('fields.noLabelsYet') }}</p>
      </div>
    </VtPopover>
    <span v-else-if="(extras || failed) && mine.length === 0" class="tx__value tx__value--static is-empty">{{ t('project.panel.noLabels') }}</span>
  </dd>

  <template v-for="field in extras?.fields ?? []" :key="field.id">
    <dt><VtIcon name="sliders" :size="14" /><span class="fields__label">{{ field.name }}</span></dt>
    <dd>
      <span v-if="!writable" class="tx__value" :class="{ 'is-empty': shown(field) === '' }">{{ shown(field) || t('fields.empty') }}</span>
      <VtInput v-else-if="field.type === 'text'" :model-value="String(extras?.values[field.id] ?? '')" size="sm" :aria-label="field.name" @change="(e: Event) => setValue(field, (e.target as HTMLInputElement).value.trim() || null)" />
      <VtInput v-else-if="field.type === 'number'" :model-value="extras?.values[field.id] == null ? '' : Number(extras?.values[field.id])" type="number" size="sm" :aria-label="field.name" @change="(e: Event) => { const v = (e.target as HTMLInputElement).value; setValue(field, v === '' ? null : Number(v)) }" />
      <input v-else-if="field.type === 'date'" type="date" class="tx__date" :value="String(extras?.values[field.id] ?? '')" :aria-label="field.name" @change="(e) => setValue(field, (e.target as HTMLInputElement).value || null)" />
      <input v-else-if="field.type === 'checkbox'" type="checkbox" class="tx__box" :checked="extras?.values[field.id] === true" :aria-label="field.name" @change="(e) => setValue(field, (e.target as HTMLInputElement).checked)" />
      <VtSelect v-else-if="field.type === 'person'" :model-value="String(extras?.values[field.id] ?? '')" :options="personOptions" size="sm" :aria-label="field.name" @update:model-value="(v) => setValue(field, String(v) || null)" />
      <VtSelect v-else-if="field.type === 'select'" :model-value="String(extras?.values[field.id] ?? '')" :options="selectOptions(field)" size="sm" :aria-label="field.name" @update:model-value="(v) => setValue(field, String(v) || null)" />
      <VtPopover v-else :open="multiOpen === field.id" :label="field.name" @update:open="(v) => (multiOpen = v ? field.id : null)">
        <template #trigger><span class="tx__value" :class="{ 'is-empty': shown(field) === '' }">{{ shown(field) || t('fields.empty') }}</span></template>
        <div class="tx__list">
          <label v-for="option in field.options" :key="option.id" class="tx__check">
            <input type="checkbox" :checked="((extras?.values[field.id] as string[] | undefined) ?? []).includes(option.id)" @change="toggleOption(field, option.id, ($event.target as HTMLInputElement).checked)" />
            <span class="tx__dot" :style="{ background: hueVar(option.color) }" aria-hidden="true" />{{ option.name }}
          </label>
        </div>
      </VtPopover>
    </dd>
  </template>
</template>

<style scoped>
.tx__labels {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-1);
}
.tx__tag {
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  /* H43: app/* hues are for AppIcon / GlowLine only — text takes a text token (AA in both themes); the hue tints the chip. */
  background: color-mix(in srgb, var(--tag) 22%, transparent);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
}
.tx__value {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.tx__value--static {
  cursor: default;
}
.tx__value.is-empty {
  color: var(--vt-text-secondary);
}
.tx__list {
  display: grid;
  gap: var(--vt-space-1);
  min-width: calc(var(--vt-space-14) * 3);
  max-height: calc(var(--vt-space-14) * 5);
  padding: var(--vt-space-2);
  overflow: auto;
}
.tx__check {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-1);
  font: var(--vt-type-body-s);
}
.tx__dot {
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
}
.tx__none {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tx__date {
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  color-scheme: dark;
}
.tx__box {
  width: var(--vt-space-4);
  height: var(--vt-space-4);
  accent-color: var(--vt-accent);
}
</style>
