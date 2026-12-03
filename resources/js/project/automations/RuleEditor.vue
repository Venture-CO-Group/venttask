<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtField, VtIcon, VtInput, VtModal, VtSelect, type VtSelectOption } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { Action, ActionType, Catalogue, Condition, ConditionField, ConditionOp, Rule, RuleInput, Trigger, TriggerType } from './api'
import { needsValue } from './summary'

/**
 * M7.8 Rule editor (Figma 175:27675 + dev note 2): a name, WHEN = one trigger, IF = up to 5 conditions
 * {field, op, value}, THEN = up to 5 actions in order. The add buttons switch off at 5 / 5; an empty
 * value shows "Pick a value." under its row; the server's 422 shows on the row it names. Not
 * optimistic: the dialog waits for the server (If-Match on an edit) and keeps the input on an error.
 */
const props = defineProps<{
  open: boolean
  rule: Rule | null
  catalogue: Catalogue
  limits: { conditions: number; actions: number }
  busy: boolean
  /** The server's errors by path (`trigger.section_id`, `conditions.1.value`, `refs.labels`…) → translation key. */
  errors: Record<string, string>
  me: string
}>()
const emit = defineEmits<{
  'update:open': [value: boolean]
  save: [input: RuleInput]
}>()
const { t } = useI18n()

const TRIGGERS: TriggerType[] = ['task.created', 'task.moved_to_section', 'task.completed', 'field.changed', 'due.approaching', 'comment.added']
const ACTIONS: ActionType[] = ['assign', 'move_to_section', 'set_field', 'add_label', 'set_due_relative', 'complete', 'add_comment', 'notify', 'create_subtask']
const OPS: Record<ConditionField, ConditionOp[]> = {
  priority: ['is', 'is_not'],
  assignee: ['is', 'is_not', 'is_empty', 'is_not_empty'],
  label: ['contains', 'not_contains'],
  section: ['is', 'is_not'],
  due_date: ['is_empty', 'is_not_empty', 'overdue'],
  title: ['contains', 'not_contains'],
}
const PRIORITIES = ['none', 'low', 'medium', 'high', 'urgent']

const name = ref('')
const trigger = ref<Trigger>({ type: 'task.moved_to_section' })
const conditions = ref<Condition[]>([])
const actions = ref<Action[]>([])
const touched = ref(false)

watch(() => props.open, (open) => {
  if (!open) return
  name.value = props.rule?.name ?? ''
  trigger.value = props.rule ? { ...props.rule.trigger } : { type: 'task.moved_to_section', section_id: props.catalogue.sections.find((s) => s.is_done_column)?.id }
  conditions.value = props.rule ? props.rule.conditions.map((c) => ({ ...c })) : []
  actions.value = props.rule ? props.rule.actions.map((a) => ({ ...a })) : [{ type: 'complete' }]
  touched.value = false
}, { immediate: true })

const opt = (value: string, label: string): VtSelectOption => ({ value, label })
const triggerOptions = computed(() => TRIGGERS.map((k) => opt(k, t(`automations.triggers.${k.replace('.', '_')}`))))
const actionOptions = computed(() => ACTIONS.map((k) => opt(k, t(`automations.actions.${k}`))))
const sectionOptions = computed(() => props.catalogue.sections.map((s) => opt(s.id, s.name)))
const labelOptions = computed(() => props.catalogue.labels.map((l) => opt(l.id, l.name)))
const peopleOptions = computed(() => props.catalogue.people.filter((p) => p.assignable).map((p) => opt(p.sub, p.name || t('automations.summary.someone'))))
const priorityOptions = computed(() => PRIORITIES.map((p) => opt(p, t(`project.priority.${p}`))))
const watchedOptions = computed(() => (['priority', 'assignee', 'due_date', 'labels'] as const).map((f) => opt(f, t(`automations.fields.${f}`))))
const conditionFieldOptions = computed(() => (Object.keys(OPS) as ConditionField[]).map((f) => opt(f, t(`automations.conditionFields.${f}`))))
const setFieldOptions = computed(() => [opt('priority', t('automations.fields.priority')), ...props.catalogue.fields.map((f) => opt(f.id, f.name))])
const notifyOptions = computed(() => [
  ...(['assignees', 'followers', 'task_creator'] as const).map((k) => opt(k, t(`automations.notify.${k}`))),
  ...peopleOptions.value,
])
const opOptions = (field: ConditionField) => OPS[field].map((o) => opt(o, t(`automations.ops.${o}`)))
const valueOptions = (field: ConditionField): VtSelectOption[] =>
  field === 'priority' ? priorityOptions.value : field === 'assignee' ? props.catalogue.people.map((p) => opt(p.sub, p.name || t('automations.summary.someone'))) : field === 'label' ? labelOptions.value : sectionOptions.value

const conditionsFull = computed(() => conditions.value.length >= props.limits.conditions)
const actionsFull = computed(() => actions.value.length >= props.limits.actions)

function addCondition(): void {
  if (conditionsFull.value) return
  conditions.value.push({ field: 'priority', op: 'is', value: '' })
}
function addAction(): void {
  if (actionsFull.value) return
  actions.value.push({ type: 'assign' })
}
function setConditionField(i: number, field: string): void {
  conditions.value[i] = { field: field as ConditionField, op: OPS[field as ConditionField][0], value: '' }
}
function setConditionOp(i: number, op: string): void {
  const c = conditions.value[i]
  conditions.value[i] = needsValue({ op: op as ConditionOp }) ? { ...c, op: op as ConditionOp } : { field: c.field, op: op as ConditionOp }
}
function setActionType(i: number, type: string): void {
  actions.value[i] = type === 'set_field' ? { type: 'set_field', field: 'priority', value: '' } : { type: type as ActionType }
}
function setTriggerType(type: string): void {
  trigger.value = type === 'task.moved_to_section' ? { type, section_id: undefined } : type === 'field.changed' ? { type, field: 'priority' } : type === 'due.approaching' ? { type, days: 1 } : { type: type as TriggerType }
}

const blank = (v: unknown) => v === undefined || v === null || (typeof v === 'string' && v.trim() === '')
/** The inline errors: the empty values once Save was tried, then the server's. */
const errorAt = (path: string): string | undefined => {
  if (props.errors[path]) return t(props.errors[path])
  return undefined
}
const localErrors = computed<Record<string, string>>(() => {
  if (!touched.value) return {}
  const out: Record<string, string> = {}
  if (name.value.trim() === '') out.name = 'automations.errors.name'
  if (trigger.value.type === 'task.moved_to_section' && blank(trigger.value.section_id)) out['trigger.section_id'] = 'automations.errors.required'
  conditions.value.forEach((c, i) => {
    if (needsValue(c) && blank(c.value)) out[`conditions.${i}.value`] = 'automations.errors.required'
  })
  actions.value.forEach((a, i) => {
    const key = ({ assign: 'sub', move_to_section: 'section_id', add_label: 'label_id', add_comment: 'text', create_subtask: 'title', notify: 'to', set_due_relative: 'days', set_field: 'value', complete: '' } as Record<ActionType, string>)[a.type]
    if (key === 'value' && a.field === 'priority' ? blank(a.value) : key !== '' && key !== 'value' && blank(a[key as keyof Action])) out[`actions.${i}.${key}`] = 'automations.errors.required'
  })
  return out
})
const err = (path: string): string | undefined => (localErrors.value[path] ? t(localErrors.value[path]) : errorAt(path))
const rowErr = (prefix: string): string | undefined => {
  const key = Object.keys(localErrors.value).find((k) => k.startsWith(prefix)) ?? Object.keys(props.errors).find((k) => k.startsWith(prefix))
  return key ? err(key) : undefined
}
const refsError = computed(() => {
  const key = Object.keys(props.errors).find((k) => k.startsWith('refs.') || k === 'conditions' || k === 'actions' || k === 'rule')
  return key ? t(props.errors[key]) : undefined
})
const nameError = computed(() => err('name'))

function submit(): void {
  touched.value = true
  if (Object.keys(localErrors.value).length > 0 || actions.value.length === 0) return
  emit('save', {
    name: name.value.trim(),
    trigger: { ...trigger.value },
    conditions: conditions.value.map((c) => (needsValue(c) ? { field: c.field, op: c.op, value: c.value } : { field: c.field, op: c.op })),
    actions: actions.value.map((a) => ({ ...a, ...(a.type === 'set_due_relative' ? { days: Number(a.days ?? 0) } : {}) })),
  })
}
</script>

<template>
  <VtModal :open="open" :title="rule ? t('automations.editor.editTitle') : t('automations.editor.newTitle')" :close-label="t('shell.dismiss')" size="lg" @update:open="(v: boolean) => !busy && emit('update:open', v)">
    <form class="re" novalidate data-testid="automation-editor" @submit.prevent="submit">
      <VtField :label="t('automations.editor.name')" :error="nameError">
        <template #default="field">
          <VtInput :id="field.id" v-model="name" :maxlength="120" :invalid="field.invalid" :aria-describedby="field.describedby" data-testid="automation-name" />
        </template>
      </VtField>

      <section class="re__step" :aria-label="t('automations.editor.when')">
        <span class="re__tag">{{ t('automations.editor.when') }}</span>
        <div class="re__row re__row--2">
          <VtSelect :model-value="trigger.type" :options="triggerOptions" :aria-label="t('automations.editor.trigger')" data-testid="automation-trigger" @update:model-value="(v) => setTriggerType(String(v))" />
          <VtSelect
            v-if="trigger.type === 'task.moved_to_section'"
            :model-value="trigger.section_id ?? ''"
            :options="sectionOptions"
            :placeholder="t('automations.editor.pickSection')"
            :invalid="Boolean(err('trigger.section_id'))"
            :aria-label="t('automations.editor.section')"
            data-testid="automation-trigger-section"
            @update:model-value="(v) => (trigger = { ...trigger, section_id: String(v) })"
          />
          <VtSelect v-else-if="trigger.type === 'field.changed'" :model-value="trigger.field ?? 'priority'" :options="watchedOptions" :aria-label="t('automations.editor.field')" @update:model-value="(v) => (trigger = { ...trigger, field: String(v) as Trigger['field'] })" />
          <VtInput
            v-else-if="trigger.type === 'due.approaching'"
            :model-value="String(trigger.days ?? 1)"
            type="number"
            :min="0"
            :max="30"
            :aria-label="t('automations.editor.daysBefore')"
            @update:model-value="(v: string | number) => (trigger = { ...trigger, days: Math.max(0, Math.min(30, Number(v) || 0)) })"
          />
        </div>
        <p v-if="err('trigger.section_id') || err('trigger.type')" class="re__error" role="alert"><VtIcon name="alert" :size="12" />{{ err('trigger.section_id') ?? err('trigger.type') }}</p>
      </section>

      <section class="re__step" :aria-label="t('automations.editor.if', { count: conditions.length, max: limits.conditions })">
        <span class="re__tag">{{ t('automations.editor.if', { count: conditions.length, max: limits.conditions }) }}</span>
        <template v-for="(c, i) in conditions" :key="i">
          <div class="re__row re__row--3x" :data-testid="`automation-condition-${i}`">
            <VtSelect :model-value="c.field" :options="conditionFieldOptions" :aria-label="t('automations.editor.conditionField', { n: i + 1 })" @update:model-value="(v) => setConditionField(i, String(v))" />
            <VtSelect :model-value="c.op" :options="opOptions(c.field)" :aria-label="t('automations.editor.conditionOp', { n: i + 1 })" @update:model-value="(v) => setConditionOp(i, String(v))" />
            <template v-if="needsValue(c)">
              <VtInput
                v-if="c.field === 'title'"
                :model-value="c.value ?? ''"
                :maxlength="100"
                :invalid="Boolean(rowErr(`conditions.${i}.`))"
                :aria-label="t('automations.editor.conditionValue', { n: i + 1 })"
                @update:model-value="(v: string | number) => (c.value = String(v))"
              />
              <VtSelect
                v-else
                :model-value="c.value ?? ''"
                :options="valueOptions(c.field)"
                :placeholder="t('automations.editor.pick')"
                :invalid="Boolean(rowErr(`conditions.${i}.`))"
                :aria-label="t('automations.editor.conditionValue', { n: i + 1 })"
                :data-testid="`automation-condition-value-${i}`"
                @update:model-value="(v) => (c.value = String(v))"
              />
            </template>
            <span v-else class="re__none" aria-hidden="true">—</span>
            <button type="button" class="re__x" :aria-label="t('automations.editor.removeCondition', { n: i + 1 })" @click="conditions.splice(i, 1)"><VtIcon name="x" :size="14" /></button>
          </div>
          <p v-if="rowErr(`conditions.${i}.`)" class="re__error" role="alert"><VtIcon name="alert" :size="12" />{{ rowErr(`conditions.${i}.`) }}</p>
        </template>
        <div class="re__add">
          <VtButton variant="ghost" size="sm" icon="plus" :disabled="conditionsFull" data-testid="automation-add-condition" @click="addCondition">{{ t('automations.editor.addCondition') }}</VtButton>
          <span v-if="conditionsFull" class="re__max">{{ t('automations.editor.max', { max: limits.conditions }) }}</span>
        </div>
      </section>

      <section class="re__step" :aria-label="t('automations.editor.then', { count: actions.length, max: limits.actions })">
        <span class="re__tag">{{ t('automations.editor.then', { count: actions.length, max: limits.actions }) }}</span>
        <template v-for="(a, i) in actions" :key="i">
          <div class="re__row" :class="a.type === 'complete' ? 're__row--1x' : 're__row--2x'" :data-testid="`automation-action-${i}`">
            <VtSelect :model-value="a.type" :options="actionOptions" :aria-label="t('automations.editor.actionType', { n: i + 1 })" :data-testid="`automation-action-type-${i}`" @update:model-value="(v) => setActionType(i, String(v))" />
            <VtSelect v-if="a.type === 'assign'" :model-value="a.sub ?? ''" :options="peopleOptions" :placeholder="t('automations.editor.pick')" :invalid="Boolean(rowErr(`actions.${i}.`))" :aria-label="t('automations.editor.actionValue', { n: i + 1 })" @update:model-value="(v) => (a.sub = String(v))" />
            <VtSelect v-else-if="a.type === 'move_to_section'" :model-value="a.section_id ?? ''" :options="sectionOptions" :placeholder="t('automations.editor.pick')" :invalid="Boolean(rowErr(`actions.${i}.`))" :aria-label="t('automations.editor.actionValue', { n: i + 1 })" :data-testid="`automation-action-section-${i}`" @update:model-value="(v) => (a.section_id = String(v))" />
            <VtSelect v-else-if="a.type === 'add_label'" :model-value="a.label_id ?? ''" :options="labelOptions" :placeholder="t('automations.editor.pick')" :invalid="Boolean(rowErr(`actions.${i}.`))" :aria-label="t('automations.editor.actionValue', { n: i + 1 })" @update:model-value="(v) => (a.label_id = String(v))" />
            <VtSelect v-else-if="a.type === 'notify'" :model-value="a.to ?? ''" :options="notifyOptions" :placeholder="t('automations.editor.pick')" :invalid="Boolean(rowErr(`actions.${i}.`))" :aria-label="t('automations.editor.actionValue', { n: i + 1 })" @update:model-value="(v) => (a.to = String(v))" />
            <div v-else-if="a.type === 'set_field'" class="re__pair">
              <VtSelect :model-value="a.field ?? 'priority'" :options="setFieldOptions" :aria-label="t('automations.editor.field')" @update:model-value="(v) => { a.field = String(v); a.value = '' }" />
              <VtSelect v-if="a.field === 'priority'" :model-value="String(a.value ?? '')" :options="priorityOptions" :placeholder="t('automations.editor.pick')" :invalid="Boolean(rowErr(`actions.${i}.`))" :aria-label="t('automations.editor.actionValue', { n: i + 1 })" @update:model-value="(v) => (a.value = String(v))" />
              <VtInput v-else :model-value="String(a.value ?? '')" :aria-label="t('automations.editor.actionValue', { n: i + 1 })" @update:model-value="(v: string | number) => (a.value = String(v))" />
            </div>
            <VtInput
              v-else-if="a.type === 'set_due_relative'"
              :model-value="String(a.days ?? '')"
              type="number"
              :min="0"
              :max="365"
              :placeholder="t('automations.editor.daysAfter')"
              :invalid="Boolean(rowErr(`actions.${i}.`))"
              :aria-label="t('automations.editor.daysAfter')"
              @update:model-value="(v: string | number) => (a.days = v === '' ? undefined : Math.max(0, Math.min(365, Number(v) || 0)))"
            />
            <VtInput
              v-else-if="a.type === 'add_comment'"
              :model-value="a.text ?? ''"
              :maxlength="1000"
              :placeholder="t('automations.editor.commentPlaceholder')"
              :invalid="Boolean(rowErr(`actions.${i}.`))"
              :aria-label="t('automations.editor.actionValue', { n: i + 1 })"
              :data-testid="`automation-action-text-${i}`"
              @update:model-value="(v: string | number) => (a.text = String(v))"
            />
            <VtInput
              v-else-if="a.type === 'create_subtask'"
              :model-value="a.title ?? ''"
              :maxlength="200"
              :placeholder="t('automations.editor.subtaskPlaceholder')"
              :invalid="Boolean(rowErr(`actions.${i}.`))"
              :aria-label="t('automations.editor.actionValue', { n: i + 1 })"
              @update:model-value="(v: string | number) => (a.title = String(v))"
            />
            <button type="button" class="re__x" :disabled="actions.length === 1" :aria-label="t('automations.editor.removeAction', { n: i + 1 })" @click="actions.splice(i, 1)"><VtIcon name="x" :size="14" /></button>
          </div>
          <p v-if="rowErr(`actions.${i}.`)" class="re__error" role="alert"><VtIcon name="alert" :size="12" />{{ rowErr(`actions.${i}.`) }}</p>
        </template>
        <div class="re__add">
          <VtButton variant="ghost" size="sm" icon="plus" :disabled="actionsFull" data-testid="automation-add-action" @click="addAction">{{ t('automations.editor.addAction') }}</VtButton>
          <span v-if="actionsFull" class="re__max">{{ t('automations.editor.max', { max: limits.actions }) }}</span>
        </div>
      </section>

      <p v-if="refsError" class="re__error" role="alert"><VtIcon name="alert" :size="12" />{{ refsError }}</p>
      <p class="re__note"><VtIcon name="info" :size="12" />{{ t('automations.editor.runsAs', { name: me }) }}</p>

      <div class="re__actions">
        <VtButton variant="ghost" :disabled="busy" @click="emit('update:open', false)">{{ t('actions.cancel') }}</VtButton>
        <VtButton type="submit" icon="check" :loading="busy" data-testid="automation-save">{{ t('automations.editor.save') }}</VtButton>
      </div>
    </form>
  </VtModal>
</template>

<style scoped>
.re {
  display: grid;
  gap: var(--vt-space-3);
  min-width: 0;
}
.re__step {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  min-width: 0;
}
.re__tag {
  justify-self: start;
  padding: calc(var(--vt-space-1) / 2) var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-accent);
  font: var(--vt-type-overline);
  letter-spacing: 0.06em;
  text-transform: uppercase;
}
.re__row {
  display: grid;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.re__row--2 {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
.re__row--3x {
  grid-template-columns: repeat(3, minmax(0, 1fr)) auto;
}
.re__row--2x {
  grid-template-columns: repeat(2, minmax(0, 1fr)) auto;
}
.re__row--1x {
  grid-template-columns: minmax(0, 1fr) auto;
}
.re__pair {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--vt-space-2);
  min-width: 0;
}
.re__none {
  color: var(--vt-text-tertiary);
  font: var(--vt-type-body-s);
}
.re__x {
  display: grid;
  place-items: center;
  padding: var(--vt-space-1);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.re__x:hover:not(:disabled) {
  background: var(--vt-surface-hover);
}
.re__x:disabled {
  opacity: 0.4;
  cursor: default;
}
.re__add {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.re__max,
.re__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.re__note {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
}
.re__error {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.re__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--vt-space-2);
}
@media (max-width: 767.98px) {
  .re__row--2,
  .re__row--3x,
  .re__row--2x,
  .re__pair {
    grid-template-columns: minmax(0, 1fr);
  }
  .re__row--3x > .re__x,
  .re__row--2x > .re__x {
    justify-self: end;
  }
}
</style>
