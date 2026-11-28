<script setup lang="ts">
import { computed } from 'vue'
import { VtSelect, VtToggle } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { ImportOptions, ImportPlan, PersonChoice } from './api'

/**
 * Step 4 (spec 11.2, Figma 118:9026): what to bring and where to. Sensible defaults are chosen;
 * the import never notifies anyone (rule 8), so that switch is shown on and cannot be changed.
 */
const props = defineProps<{
  plan: ImportPlan
  options: ImportOptions
  people: Record<string, PersonChoice>
  projects: { id: string; name: string }[]
  onChange: (options: ImportOptions) => void
}>()
const { t } = useI18n()

const sum = (pick: (f: ImportPlan['files'][number]) => number) => props.plan.files.reduce((n, f) => n + pick(f), 0)
const completedChoices = computed(() => [
  { value: 'all' as const, label: t('import.options.all'), count: t('import.options.allCount', { tasks: sum((f) => f.completed.all), done: sum((f) => f.completed.all - f.completed.open) }) },
  { value: 'recent' as const, label: t('import.options.recent'), count: t('import.options.count', { tasks: sum((f) => f.completed.recent) }) },
  { value: 'open' as const, label: t('import.options.open'), count: t('import.options.count', { tasks: sum((f) => f.completed.open) }) },
])
function set<K extends keyof ImportOptions>(key: K, value: ImportOptions[K]) {
  props.onChange({ ...props.options, [key]: value })
}
function targetValue(file: string): string {
  const target = props.options.targets[file]
  return target?.mode === 'existing' && target.project_id ? target.project_id : 'new'
}
function targetOptions(project: string) {
  return [{ value: 'new', label: t('import.options.newProject', { name: project }) }, ...props.projects.map((p) => ({ value: p.id, label: t('import.options.existing', { name: p.name }) }))]
}
function setTarget(file: string, value: string | number) {
  const v = String(value)
  set('targets', { ...props.options.targets, [file]: v === 'new' ? { mode: 'new' } : { mode: 'existing', project_id: v } })
}
const visibility = computed(() => [
  { value: 'workspace', label: t('import.options.visibility.workspace') },
  { value: 'private', label: t('import.options.visibility.private') },
])
const people = computed(() => {
  const values = Object.values(props.people)
  return { matched: values.filter((p) => p.action === 'member').length, invited: values.filter((p) => p.action === 'invite').length, none: props.plan.people.length - values.filter((p) => p.action !== 'none').length }
})
const tasks = computed(() => sum((f) => (props.options.completed === 'all' ? f.completed.all : props.options.completed === 'recent' ? f.completed.recent : f.completed.open)))
const newProjects = computed(() => props.plan.files.filter((f) => targetValue(f.id) === 'new').length)
</script>

<template>
  <div class="opt">
    <div class="col">
      <fieldset class="card">
        <legend class="card__title">{{ t('import.options.completed') }}</legend>
        <label v-for="choice in completedChoices" :key="choice.value" class="radio" :class="{ 'is-on': options.completed === choice.value }">
          <input type="radio" name="completed" :value="choice.value" :checked="options.completed === choice.value" @change="set('completed', choice.value)" />
          <span class="radio__label">{{ choice.label }}</span>
          <span class="muted">{{ choice.count }}</span>
        </label>
      </fieldset>
      <section class="card" aria-labelledby="im-dest">
        <h2 id="im-dest" class="card__title">{{ t('import.options.destination') }}</h2>
        <div class="grid">
          <label v-for="file in plan.files" :key="file.id" class="field">
            <span class="muted">{{ file.name }}</span>
            <VtSelect :model-value="targetValue(file.id)" :options="targetOptions(file.project)" @update:model-value="(v: string | number) => setTarget(file.id, v)" />
          </label>
          <label class="field">
            <span class="muted">{{ t('import.options.visibility.label') }}</span>
            <VtSelect :model-value="options.visibility" :options="visibility" @update:model-value="(v: string | number) => set('visibility', v === 'private' ? 'private' : 'workspace')" />
          </label>
        </div>
      </section>
    </div>
    <div class="col">
      <section class="card card--list">
        <div class="switch">
          <span><span class="radio__label">{{ t('import.options.mute') }}</span><span class="muted">{{ t('import.options.muteHint') }}</span></span>
          <VtToggle :model-value="true" disabled :label="t('import.options.mute')" />
        </div>
        <div class="switch">
          <span class="radio__label">{{ t('import.options.keepDates') }}</span>
          <VtToggle :model-value="options.keep_dates" :label="t('import.options.keepDates')" @update:model-value="(v: boolean) => set('keep_dates', v)" />
        </div>
        <div class="switch">
          <span class="radio__label">{{ t('import.options.milestones') }}</span>
          <VtToggle :model-value="options.milestones" :label="t('import.options.milestones')" @update:model-value="(v: boolean) => set('milestones', v)" />
        </div>
        <div class="switch">
          <span><span class="radio__label">{{ t('import.options.email') }}</span><span class="muted">{{ t('import.options.emailHint') }}</span></span>
          <VtToggle :model-value="options.email_report" :label="t('import.options.email')" @update:model-value="(v: boolean) => set('email_report', v)" />
        </div>
      </section>
      <section class="card" aria-labelledby="im-summary">
        <h2 id="im-summary" class="card__title">{{ t('import.options.summary') }}</h2>
        <dl class="kv">
          <dt class="muted">{{ t('import.options.projects') }}</dt>
          <dd>{{ t('import.options.projectsValue', { created: newProjects, updated: plan.files.length - newProjects }) }}</dd>
          <dt class="muted">{{ t('import.options.tasks') }}</dt>
          <dd>{{ t('import.options.count', { tasks }) }}</dd>
          <dt class="muted">{{ t('import.options.people') }}</dt>
          <dd>{{ t('import.options.peopleValue', people) }}</dd>
          <dt class="muted">{{ t('import.options.fields') }}</dt>
          <dd>{{ t('import.options.fieldsValue', { count: sum((f) => f.fields.length) }) }}</dd>
        </dl>
      </section>
    </div>
  </div>
</template>

<style scoped>
.opt {
  display: grid;
  grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: start;
}
@media (max-width: 900px) {
  .opt {
    grid-template-columns: minmax(0, 1fr);
  }
}
.col {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-4);
}
.card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-3);
  margin: 0;
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.card--list {
  gap: 0;
  padding: 0 var(--vt-space-4);
}
.card__title {
  margin: 0;
  padding: 0;
  font: var(--vt-type-body-m-medium);
}
.muted {
  display: block;
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.radio {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  cursor: pointer;
}
.radio.is-on {
  border-color: var(--vt-accent);
}
.radio input {
  accent-color: var(--vt-accent);
}
.radio__label {
  display: block;
  font: var(--vt-type-body-s-medium);
}
.grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 4), 1fr));
  gap: var(--vt-space-3);
}
.field {
  display: grid;
  gap: var(--vt-space-1);
  min-width: 0;
}
.switch {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3) 0;
  border-bottom: 1px solid var(--vt-border-subtle);
}
.switch:last-child {
  border-bottom: 0;
}
.kv {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: var(--vt-space-2) var(--vt-space-4);
  margin: 0;
  font: var(--vt-type-body-s);
}
.kv dd {
  margin: 0;
  text-align: end;
}
</style>
