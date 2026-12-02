<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { VtBadge, VtButton, VtDatePicker, VtIcon, VtMenu, VtPopover, type VtBadgeTone, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { displayValue, hueVar, type CustomField, type FieldValue, type Label } from '@/fields/api'
import { formatDuration, parseDuration, MAX_ESTIMATE_MINUTES } from '@/time/duration'
import { assigneesOf } from '../assignees'
import { shortDate } from '../dates'
import AssigneesCell from '../cells/AssigneesCell.vue'
import DueCell from '../cells/DueCell.vue'
import TaskLead from '@/tasklevel/TaskLead.vue'
import type { BoardTask, Member, Priority, Section } from '../types'
import type { ColumnKey } from './columns'

/**
 * One cell of the Table view (Figma 167:26614, dev note 2): the value as it reads, and its editor —
 * the existing cells (assignees, due date) or a menu / date picker / inline input. A text-like cell
 * edits in place: Enter or Tab saves, Esc cancels. Read-only (no edit right, or the logged time):
 * the value only, with a lock hint on the row's hover / focus; nothing opens (no 403 toast).
 */
const props = defineProps<{
  task: BoardTask
  column: ColumnKey
  /** The custom field of a `field:` column. */
  field?: CustomField
  value?: FieldValue
  taskLabels: string[]
  labels: Label[]
  members: Member[]
  sections: Section[]
  canEdit: boolean
  /** Labels and custom fields may be written (the project's extras say so). */
  extrasEditable: boolean
  /** An in-place editor is open (title, estimate, text / number fields). */
  editing: boolean
  today: string
  locale: string
  weekStart: number
  timeZone?: string
  me?: string
  href?: string
  columnName: string
}>()
const emit = defineEmits<{
  edit: [value: unknown]
  /** The in-place editor closed: saved (Enter / blur), cancelled (Esc) or saved and moving on (Tab). */
  done: [how: 'save' | 'cancel' | 'next' | 'prev']
  titleClick: [event: MouseEvent]
  decide: []
  complete: []
}>()
const { t } = useI18n()

const people = computed(() => Object.fromEntries(props.members.map((m) => [m.sub, m.name])))
const isFieldColumn = computed(() => props.column.startsWith('field:'))
const writable = computed(() => {
  if (props.column === 'logged') return false
  if (props.column === 'labels' || isFieldColumn.value) return props.canEdit && props.extrasEditable
  return props.canEdit
})
/** Read-only cells show a lock hint (Figma 170:27248); the logged time is never edited here. */
const locked = computed(() => !writable.value && props.column !== 'logged')

/** In-place editors. */
type InlineKind = 'text' | 'number' | 'duration'
const inline = computed<InlineKind | null>(() => {
  if (props.column === 'title') return 'text'
  if (props.column === 'estimate') return 'duration'
  if (props.field?.type === 'text') return 'text'
  if (props.field?.type === 'number') return 'number'
  return null
})
const draft = ref('')
const invalid = ref(false)
const input = ref<HTMLInputElement>()
watch(() => props.editing, async (on) => {
  if (!on) return
  invalid.value = false
  draft.value = props.column === 'title' ? props.task.title
    : props.column === 'estimate' ? (props.task.estimate_minutes ? formatDuration(props.task.estimate_minutes, t) : '')
    : props.value === null || props.value === undefined ? '' : String(props.value)
  await nextTick()
  input.value?.focus()
  input.value?.select()
}, { immediate: true })

let closing = false
function commit(how: 'save' | 'next' | 'prev'): void {
  if (closing) return
  const text = draft.value.trim()
  if (props.column === 'estimate') {
    const minutes = text === '' ? null : parseDuration(text)
    if (minutes === null && text !== '') {
      invalid.value = true // said under the input; the editor stays open
      return
    }
    if (minutes !== null && minutes > MAX_ESTIMATE_MINUTES) {
      invalid.value = true
      return
    }
    if (minutes !== (props.task.estimate_minutes ?? null)) emit('edit', minutes)
  } else if (props.column === 'title') {
    if (text !== '' && text !== props.task.title) emit('edit', text)
  } else if (props.field?.type === 'number') {
    const number = text === '' ? null : Number(text.replace(',', '.'))
    if (number !== null && !Number.isFinite(number)) {
      invalid.value = true
      return
    }
    if (number !== (props.value ?? null)) emit('edit', number)
  } else if (text !== String(props.value ?? '')) {
    emit('edit', text === '' ? null : text)
  }
  closing = true
  emit('done', how)
  void nextTick(() => (closing = false))
}
function cancel(): void {
  closing = true
  emit('done', 'cancel')
  void nextTick(() => (closing = false))
}
function onInputKey(event: KeyboardEvent): void {
  if (event.key === 'Enter') {
    event.preventDefault()
    commit('save')
  } else if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    cancel()
  } else if (event.key === 'Tab') {
    event.preventDefault()
    commit(event.shiftKey ? 'prev' : 'next')
  }
  // Arrow keys move the caret inside the editor, never the grid's focus.
  event.stopPropagation()
}

// ---- values as they read ----
const PRIORITY_TONE: Record<Priority, VtBadgeTone> = { urgent: 'danger', high: 'danger', medium: 'warning', low: 'neutral', none: 'neutral' }
const priorityItems = computed<VtMenuItem[]>(() => (['urgent', 'high', 'medium', 'low', 'none'] as Priority[]).map((p) => ({ key: p, label: t(`project.priority.${p}`) })))
const sectionName = computed(() => props.sections.find((s) => s.id === props.task.section_id)?.name ?? t('table.cell.noSection'))
const sectionItems = computed<VtMenuItem[]>(() => props.sections.map((s) => ({ key: s.id, label: s.name })))
const chips = computed(() => props.taskLabels.map((id) => props.labels.find((l) => l.id === id)).filter((l): l is Label => l !== undefined))
const fieldText = computed(() => (props.field ? displayValue(props.field, props.value, props.locale, people.value) : ''))
const minutes = (value: number | null | undefined) => (value ? formatDuration(value, t) : '')
const editLabel = computed(() => t('table.cell.edit', { column: props.columnName, title: props.task.title }))

const optionItems = computed<VtMenuItem[]>(() => {
  const field = props.field
  if (!field) return []
  const clear = { key: '', label: t('table.cell.clear') }
  if (field.type === 'person') return [...props.members.map((m) => ({ key: m.sub, label: m.name })), clear]
  return [...field.options.map((o) => ({ key: o.id, label: o.name })), clear]
})

const popoverOpen = ref(false)
function pickDate(column: 'start' | 'field', iso: string | null): void {
  popoverOpen.value = false
  emit('edit', iso)
}
function toggleIn(list: string[], id: string): string[] {
  return list.includes(id) ? list.filter((x) => x !== id) : [...list, id]
}
const multiValue = computed<string[]>(() => (Array.isArray(props.value) ? (props.value as string[]) : []))
</script>

<template>
  <!-- In-place editor (dev note 2: Enter / Tab saves, Esc cancels). -->
  <span v-if="editing && inline" class="tc tc--edit">
    <input
      ref="input"
      v-model="draft"
      class="tc__input"
      :class="{ 'is-invalid': invalid }"
      type="text"
      :inputmode="inline === 'number' ? 'decimal' : undefined"
      :maxlength="column === 'title' ? 500 : 2000"
      :placeholder="column === 'estimate' ? t('table.cell.estimatePlaceholder') : undefined"
      :aria-label="editLabel"
      :aria-invalid="invalid || undefined"
      :aria-describedby="invalid ? `tc-err-${task.id}` : undefined"
      data-testid="cell-input"
      @keydown="onInputKey"
      @blur="commit('save')"
    />
    <span v-if="invalid" :id="`tc-err-${task.id}`" class="tc__error" role="alert">{{ t('table.cell.invalidDuration') }}</span>
  </span>

  <!-- Title (pinned): the done mark, a real link (U3) and the task's small signs. -->
  <span v-else-if="column === 'title'" class="tc tc--title">
    <TaskLead class="tc__lead" :task="task" :disabled="!canEdit" @toggle="emit('complete')" @decide="emit('decide')" />
    <a class="tc__title" :class="{ 'is-done': task.completed }" :href="href ?? '#'" tabindex="-1" data-testid="task-link" @click="emit('titleClick', $event)">{{ task.title }}</a>
    <span v-if="task.subtasks.total > 0" class="tc__sub" :title="t('project.subtasks', { done: task.subtasks.done, total: task.subtasks.total })">
      <VtIcon name="branch" :size="12" /><span aria-hidden="true">{{ task.subtasks.done }}/{{ task.subtasks.total }}</span>
      <span class="sr">{{ t('project.subtasks', { done: task.subtasks.done, total: task.subtasks.total }) }}</span>
    </span>
  </span>

  <span v-else-if="column === 'assignees'" class="tc">
    <AssigneesCell :assignees="assigneesOf(task)" :members="members" :me="me" :task-title="task.title" :disabled="!writable" @change="(list) => emit('edit', list)" />
    <span v-if="assigneesOf(task).length === 0" class="tc__muted"><VtIcon name="user" :size="14" />{{ t('table.cell.unassigned') }}</span>
  </span>

  <span v-else-if="column === 'due'" class="tc">
    <DueCell :task="task" :today="today" :locale="locale" :week-start="weekStart" :time-zone="timeZone" :disabled="!writable" @change="(iso) => emit('edit', iso)" />
  </span>

  <span v-else-if="column === 'start'" class="tc">
    <VtPopover v-if="writable" v-model:open="popoverOpen" :label="editLabel" placement="bottom-start">
      <template #trigger><span class="tc__value" :class="{ 'is-empty': !task.start_on }">{{ task.start_on ? shortDate(task.start_on, locale) : '—' }}</span></template>
      <VtDatePicker :model-value="task.start_on" :today="today" :locale="locale" :first-day-of-week="weekStart" @update:model-value="(iso: string | null) => pickDate('start', iso)" />
      <VtButton v-if="task.start_on" variant="ghost" size="sm" @click="pickDate('start', null)">{{ t('table.cell.clear') }}</VtButton>
    </VtPopover>
    <span v-else class="tc__value" :class="{ 'is-empty': !task.start_on }">{{ task.start_on ? shortDate(task.start_on, locale) : '—' }}</span>
  </span>

  <span v-else-if="column === 'section'" class="tc">
    <VtMenu v-if="writable && sections.length > 0" :items="sectionItems" :label="editLabel" @select="(item) => emit('edit', item.key)">
      <template #trigger="slot"><button type="button" class="tc__button tc__value tc__value--quiet" v-bind="slot">{{ sectionName }}</button></template>
    </VtMenu>
    <span v-else class="tc__value tc__value--quiet">{{ sectionName }}</span>
  </span>

  <span v-else-if="column === 'priority'" class="tc">
    <VtMenu v-if="writable" :items="priorityItems" :label="editLabel" @select="(item) => emit('edit', item.key)">
      <template #trigger="slot">
        <button type="button" class="tc__button" v-bind="slot">
          <VtBadge v-if="task.priority !== 'none'" :tone="PRIORITY_TONE[task.priority]" dot>{{ t(`project.priority.${task.priority}`) }}</VtBadge>
          <span v-else class="tc__value is-empty">—<span class="sr">{{ t('project.priority.none') }}</span></span>
        </button>
      </template>
    </VtMenu>
    <template v-else>
      <VtBadge v-if="task.priority !== 'none'" :tone="PRIORITY_TONE[task.priority]" dot>{{ t(`project.priority.${task.priority}`) }}</VtBadge>
      <span v-else class="tc__value is-empty">—<span class="sr">{{ t('project.priority.none') }}</span></span>
    </template>
  </span>

  <span v-else-if="column === 'labels'" class="tc">
    <VtPopover v-if="writable" v-model:open="popoverOpen" :label="editLabel" placement="bottom-start">
      <template #trigger>
        <span class="tc__chips">
          <span v-for="l in chips" :key="l.id" class="tc__chip" :style="{ '--chip': hueVar(l.color) }">{{ l.name }}</span>
          <span v-if="chips.length === 0" class="tc__value is-empty">—<span class="sr">{{ t('table.cell.empty') }}</span></span>
        </span>
      </template>
      <div class="tc__pick" role="group" :aria-label="editLabel">
        <label v-for="l in labels" :key="l.id" class="tc__check">
          <input type="checkbox" :checked="taskLabels.includes(l.id)" @change="emit('edit', toggleIn(taskLabels, l.id))" />
          <span class="tc__chip" :style="{ '--chip': hueVar(l.color) }">{{ l.name }}</span>
        </label>
        <p v-if="labels.length === 0" class="tc__muted">{{ t('table.cell.noLabels') }}</p>
      </div>
    </VtPopover>
    <span v-else class="tc__chips">
      <span v-for="l in chips" :key="l.id" class="tc__chip" :style="{ '--chip': hueVar(l.color) }">{{ l.name }}</span>
      <span v-if="chips.length === 0" class="tc__value is-empty">—</span>
    </span>
  </span>

  <span v-else-if="column === 'completed'" class="tc">
    <button
      type="button"
      class="tc__box"
      role="checkbox"
      :aria-checked="task.completed"
      :aria-label="editLabel"
      :disabled="!writable"
      @click="emit('edit', !task.completed)"
    ><VtIcon v-if="task.completed" name="check" :size="12" /></button>
    <span class="sr">{{ task.completed ? t('table.cell.done') : t('table.cell.open') }}</span>
  </span>

  <span v-else-if="column === 'estimate' || column === 'logged'" class="tc tc--number">
    <span class="tc__value" :class="{ 'is-empty': !(column === 'estimate' ? task.estimate_minutes : task.logged_minutes) }">
      {{ minutes(column === 'estimate' ? task.estimate_minutes : task.logged_minutes) || '—' }}
    </span>
  </span>

  <!-- Custom fields (ADR-0018). -->
  <span v-else-if="field" class="tc" :class="{ 'tc--number': field.type === 'number' }">
    <button v-if="field.type === 'checkbox'" type="button" class="tc__box" role="checkbox" :aria-checked="value === true" :aria-label="editLabel" :disabled="!writable" @click="emit('edit', value !== true)"><VtIcon v-if="value === true" name="check" :size="12" /></button>
    <VtMenu v-else-if="writable && (field.type === 'select' || field.type === 'person')" :items="optionItems" :label="editLabel" @select="(item) => emit('edit', item.key === '' ? null : item.key)">
      <template #trigger="slot"><button type="button" class="tc__button tc__value" :class="{ 'is-empty': fieldText === '' }" v-bind="slot">{{ fieldText || '—' }}</button></template>
    </VtMenu>
    <VtPopover v-else-if="writable && (field.type === 'multi_select' || field.type === 'date')" v-model:open="popoverOpen" :label="editLabel" placement="bottom-start">
      <template #trigger><span class="tc__value" :class="{ 'is-empty': fieldText === '' }">{{ fieldText || '—' }}</span></template>
      <VtDatePicker v-if="field.type === 'date'" :model-value="typeof value === 'string' ? value : null" :today="today" :locale="locale" :first-day-of-week="weekStart" @update:model-value="(iso: string | null) => pickDate('field', iso)" />
      <VtButton v-if="field.type === 'date' && value" variant="ghost" size="sm" @click="pickDate('field', null)">{{ t('table.cell.clear') }}</VtButton>
      <div v-if="field.type === 'multi_select'" class="tc__pick" role="group" :aria-label="editLabel">
        <label v-for="o in field.options" :key="o.id" class="tc__check">
          <input type="checkbox" :checked="multiValue.includes(o.id)" @change="emit('edit', toggleIn(multiValue, o.id))" />
          {{ o.name }}
        </label>
      </div>
    </VtPopover>
    <span v-else class="tc__value" :class="{ 'is-empty': fieldText === '' }">{{ fieldText || '—' }}</span>
  </span>

  <span v-if="locked && !editing" class="tc__lock" :title="t('table.readOnly')"><VtIcon name="lock" :size="12" /><span class="sr">{{ t('table.readOnly') }}</span></span>
</template>

<style scoped>
.tc {
  display: flex;
  flex: 1;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  min-width: 0;
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.tc--number {
  justify-content: flex-end;
  font-variant-numeric: tabular-nums;
}
.tc--title {
  gap: calc(var(--vt-space-1) * 1.5);
}
.tc__lead {
  flex: none;
}
.tc__title {
  all: unset;
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
.tc__title.is-done {
  color: var(--vt-text-secondary);
  text-decoration: line-through;
}
.tc__sub,
.tc__muted {
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tc__value {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tc__value--quiet {
  color: var(--vt-text-secondary);
}
.tc__value.is-empty {
  color: var(--vt-text-secondary);
}
.tc__button {
  all: unset;
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  min-height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  cursor: pointer;
}
.tc__button:focus-visible,
.tc__box:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.tc__chips {
  display: inline-flex;
  gap: calc(var(--vt-space-1) * 1.5);
  min-width: 0;
  overflow: hidden;
}
.tc__chip {
  flex: none;
  padding: calc(var(--vt-space-1) / 2) var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  /* H43: app/* hues tint; the text keeps a text token (AA in both themes). */
  background: color-mix(in srgb, var(--chip) 22%, transparent);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.tc__pick {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  min-width: calc(var(--vt-space-10) * 4);
  max-height: calc(var(--vt-space-10) * 7);
  overflow-y: auto;
}
.tc__check {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.tc__box {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
  color: var(--vt-text-on-accent);
  cursor: pointer;
}
.tc__box[aria-checked='true'] {
  border-color: var(--vt-accent);
  background: var(--vt-accent);
}
.tc__box:disabled {
  cursor: default;
}
.tc--edit {
  position: relative;
  overflow: visible;
}
.tc__input {
  flex: 1;
  min-width: 0;
  padding: calc(var(--vt-space-1) * 1.5) var(--vt-space-2);
  border: 1.5px solid var(--vt-accent);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.tc__input.is-invalid {
  border-color: var(--vt-status-danger);
}
.tc__error {
  position: absolute;
  z-index: 1;
  top: 100%;
  left: 0;
  padding: var(--vt-space-1) var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-3);
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.tc__lock {
  display: inline-flex;
  flex: none;
  margin-inline-start: var(--vt-space-1);
  color: var(--vt-text-secondary);
  opacity: 0;
}
:global(.tr:hover) .tc__lock,
:global(.tr:focus-within) .tc__lock {
  opacity: 1;
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
