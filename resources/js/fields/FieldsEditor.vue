<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtButton, VtIcon, VtInput, VtSelect, VtToggle, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { FIELD_TYPES, fieldsApi, HUES, hueVar, listOf, type CustomField, type FieldType } from './api'

/**
 * A project's custom fields (spec 8.3, Figma 115:6271): at most 20, seven types. A field is edited
 * in the side panel — name, options (for the two select types), "show on cards" — and can be
 * copied to another project (the definition, never the values) or deleted (undoable).
 */
const props = defineProps<{ slug: string; projectId: string; projects: { id: string; name: string }[] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => fieldsApi(props.slug))
const MAX = 20

const fields = ref<CustomField[] | null>(null)
const editable = ref(true)
const open = ref<string | null>(null) // field id or 'new'
const name = ref('')
const type = ref<FieldType>('text')
const showOnCards = ref(false)
const options = ref<{ id?: string | null; name: string; color: string }[]>([])
const copyTo = ref('')

async function load() {
  try {
    const data = (await api.value.projectExtras(props.projectId)).data
    fields.value = listOf<CustomField>(data?.fields)
    editable.value = data?.editable === true
  } catch {
    toast({ variant: 'error', title: t('fields.loadFailed') })
  }
}
onMounted(load)

const current = computed(() => fields.value?.find((f) => f.id === open.value) ?? null)
const hasOptions = computed(() => type.value === 'select' || type.value === 'multi_select')
const typeOptions = computed(() => FIELD_TYPES.map((v) => ({ value: v, label: t(`fields.type.${v}`) })))
const others = computed(() => props.projects.filter((p) => p.id !== props.projectId).map((p) => ({ value: p.id, label: p.name })))

function edit(field: CustomField | null) {
  open.value = field?.id ?? 'new'
  name.value = field?.name ?? ''
  type.value = field?.type ?? 'text'
  showOnCards.value = field?.show_on_cards ?? false
  options.value = (field?.options ?? []).map((o) => ({ ...o }))
  copyTo.value = others.value[0]?.value ?? ''
}
function refused(error: unknown) {
  const code = error instanceof HttpError ? error.code : null
  toast({ variant: 'error', title: code === 'custom_fields_limit' ? t('fields.limit', { max: MAX }) : code === 'custom_fields_not_in_plan' ? t('fields.notInPlan') : t('toast.saveFailed') })
}
async function save() {
  const value = name.value.trim()
  if (value === '') return
  const cleaned = options.value.map((o) => ({ ...o, name: o.name.trim() })).filter((o) => o.name !== '')
  try {
    if (open.value === 'new') await api.value.createField(props.projectId, { name: value, type: type.value, show_on_cards: showOnCards.value, ...(hasOptions.value ? { options: cleaned } : {}) })
    else if (open.value) await api.value.updateField(open.value, { name: value, show_on_cards: showOnCards.value, ...(hasOptions.value ? { options: cleaned } : {}) })
    open.value = null
    await load()
  } catch (error) {
    refused(error)
  }
}
async function remove(field: CustomField) {
  const before = fields.value
  fields.value = (fields.value ?? []).filter((f) => f.id !== field.id)
  open.value = null
  try {
    const res = await api.value.deleteField(field.id)
    undo.offer({ token: res.undo_token, title: t('fields.deleted', { name: field.name }), onUndone: load })
  } catch (error) {
    fields.value = before
    refused(error)
  }
}
async function copy(field: CustomField) {
  if (copyTo.value === '') return
  try {
    await api.value.copyField(field.id, copyTo.value)
    toast({ variant: 'success', title: t('fields.copied', { name: field.name, project: others.value.find((p) => p.value === copyTo.value)?.label ?? '' }) })
  } catch (error) {
    refused(error)
  }
}
</script>

<template>
  <div class="fe" :class="{ 'has-panel': open !== null }">
    <section class="fe__list" :aria-label="t('fields.title')">
      <header class="fe__head">
        <h3 class="fe__title">{{ t('fields.title') }}<span class="fe__count">{{ t('fields.count', { count: fields?.length ?? 0, max: MAX }) }}</span></h3>
        <VtButton v-if="editable" variant="secondary" size="sm" icon="plus" :disabled="(fields?.length ?? 0) >= MAX" @click="edit(null)">{{ t('fields.add') }}</VtButton>
      </header>
      <p v-if="!editable" class="fe__note" role="status">{{ t('fields.notInPlan') }}</p>
      <p v-if="fields && fields.length === 0" class="fe__note">{{ t('fields.none') }}</p>
      <ul class="fe__rows">
        <li v-for="field in fields ?? []" :key="field.id">
          <button type="button" class="fe__row" :aria-current="open === field.id ? 'true' : undefined" :disabled="!editable" @click="edit(field)">
            <span class="fe__name">{{ field.name }}</span>
            <span v-if="field.options.length" class="fe__opts">{{ field.options.map((o) => o.name).join(' · ') }}</span>
            <span class="fe__type">{{ t(`fields.type.${field.type}`) }}</span>
          </button>
        </li>
      </ul>
    </section>

    <form v-if="open !== null" class="fe__panel" :aria-label="open === 'new' ? t('fields.add') : t('fields.edit')" @submit.prevent="save">
      <header class="fe__head">
        <h3 class="fe__title">{{ open === 'new' ? t('fields.add') : t('fields.edit') }}</h3>
        <button type="button" class="fe__x" :aria-label="t('shell.dismiss')" @click="open = null"><VtIcon name="x" :size="16" /></button>
      </header>
      <label class="fe__field"><span>{{ t('fields.name') }}</span><VtInput v-model="name" /></label>
      <label class="fe__field"><span>{{ t('fields.fieldType') }}</span>
        <VtSelect v-model="type" :options="typeOptions" :disabled="open !== 'new'" />
      </label>
      <fieldset v-if="hasOptions" class="fe__options">
        <legend>{{ t('fields.options') }}</legend>
        <div v-for="(option, index) in options" :key="index" class="fe__option">
          <button type="button" class="fe__dot" :style="{ background: hueVar(option.color) }" :aria-label="t('fields.optionColor', { name: option.name })" @click="option.color = HUES[(HUES.indexOf(option.color as typeof HUES[number]) + 1) % HUES.length] ?? 'task'" />
          <VtInput v-model="option.name" size="sm" :aria-label="t('fields.optionName')" />
          <button type="button" class="fe__x" :aria-label="t('fields.removeOption', { name: option.name })" @click="options.splice(index, 1)"><VtIcon name="x" :size="14" /></button>
        </div>
        <button type="button" class="fe__addopt" @click="options.push({ name: '', color: HUES[options.length % HUES.length] ?? 'task' })"><VtIcon name="plus" :size="14" />{{ t('fields.addOption') }}</button>
      </fieldset>
      <div class="fe__toggle"><span>{{ t('fields.showOnCards') }}</span><VtToggle v-model="showOnCards" :label="t('fields.showOnCards')" /></div>
      <div v-if="current && others.length > 0" class="fe__copy">
        <VtSelect v-model="copyTo" :options="others" size="sm" :aria-label="t('fields.copyTo')" />
        <VtButton variant="ghost" size="sm" icon="copy" @click="copy(current)">{{ t('fields.copy') }}</VtButton>
      </div>
      <footer class="fe__foot">
        <VtButton v-if="current" variant="danger" size="sm" @click="remove(current)">{{ t('fields.delete') }}</VtButton>
        <VtButton type="submit" variant="primary" size="sm">{{ t('fields.done') }}</VtButton>
      </footer>
    </form>
  </div>
</template>

<style scoped>
.fe {
  display: grid;
  gap: var(--vt-space-4);
}
.fe.has-panel {
  grid-template-columns: minmax(0, 1.8fr) minmax(0, 1fr);
}
.fe__list,
.fe__panel {
  display: grid;
  align-content: start;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.fe__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
}
.fe__title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  font: var(--vt-type-body-m-medium);
}
.fe__count,
.fe__type {
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.fe__note,
.fe__opts {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.fe__rows {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.fe__row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr) auto;
  align-items: center;
  gap: var(--vt-space-3);
  width: 100%;
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 0;
  border-radius: var(--vt-radius-md);
  background: none;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-align: left;
  cursor: pointer;
}
.fe__row:hover,
.fe__row[aria-current='true'] {
  background: var(--vt-surface-2);
}
.fe__opts {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.fe__field,
.fe__options {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  border: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.fe__option {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--vt-space-2);
}
.fe__dot {
  width: var(--vt-space-3);
  height: var(--vt-space-3);
  padding: 0;
  border: 0;
  border-radius: var(--vt-radius-full);
  cursor: pointer;
}
.fe__x,
.fe__addopt {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  padding: var(--vt-space-1);
  border: 0;
  background: none;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.fe__addopt {
  color: var(--vt-accent);
}
.fe__toggle,
.fe__copy,
.fe__foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
  font: var(--vt-type-body-s);
}
@media (max-width: 1023.98px) {
  .fe.has-panel {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
