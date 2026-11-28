<script setup lang="ts">
import { computed } from 'vue'
import { VtBadge, VtIcon, VtSelect } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { FIELD_TYPES, type FieldChoice, type ImportPlan, type PersonChoice } from './api'

/**
 * Step 3 (spec 11.2, Figma 118:8610): who is who and which column becomes which field. People are
 * matched by e-mail only; nobody is invited unless it is chosen here.
 */
const props = defineProps<{
  plan: ImportPlan
  people: Record<string, PersonChoice>
  fields: Record<string, Record<string, FieldChoice>>
  onPerson: (key: string, choice: PersonChoice) => void
  onField: (file: string, key: string, choice: FieldChoice) => void
}>()
const { t } = useI18n()

const matched = computed(() => props.plan.people.filter((p) => props.people[p.key]?.action === 'member').length)
function personValue(key: string): string {
  const c = props.people[key]
  return c?.action === 'member' && c.sub ? `member:${c.sub}` : c?.action === 'invite' ? 'invite' : 'none'
}
function personOptions(email: string | null) {
  return [
    ...props.plan.members.map((m) => ({ value: `member:${m.sub}`, label: m.name })),
    ...(email ? [{ value: 'invite', label: t('import.map.invite') }] : []),
    { value: 'none', label: t('import.map.unassigned') },
  ]
}
function setPerson(key: string, value: string | number) {
  const v = String(value)
  props.onPerson(key, v.startsWith('member:') ? { action: 'member', sub: v.slice(7) } : v === 'invite' ? { action: 'invite' } : { action: 'none' })
}

const fieldOptions = computed(() => [...FIELD_TYPES.map((type) => ({ value: type, label: t('import.map.newField', { type: t(`fields.type.${type}`) }) })), { value: 'skip', label: t('import.map.skip') }])
function fieldValue(file: string, key: string, type: string): string {
  const c = props.fields[file]?.[key]
  return c?.action === 'skip' ? 'skip' : (c?.type ?? type)
}
function setField(file: string, key: string, value: string | number) {
  const v = String(value)
  props.onField(file, key, v === 'skip' ? { action: 'skip' } : { action: 'create', type: v as FieldChoice['type'] })
}
const sections = computed(() => props.plan.files.reduce((n, f) => n + f.sections.length, 0))
const tags = computed(() => new Set(props.plan.files.flatMap((f) => f.tags.map((x) => x.toLocaleLowerCase()))).size)
</script>

<template>
  <div class="map">
    <section class="card" aria-labelledby="im-people">
      <div class="card__head">
        <h2 id="im-people" class="card__title">{{ t('import.map.people') }}</h2>
        <VtBadge tone="success">{{ t('import.map.matched', { matched, total: plan.people.length }) }}</VtBadge>
      </div>
      <p v-if="plan.people.length === 0" class="muted">{{ t('import.map.noPeople') }}</p>
      <ul v-else class="rows">
        <li v-for="person in plan.people" :key="person.key" class="rows__item">
          <span class="who">
            <span class="who__name">{{ person.name }}</span>
            <span class="muted">{{ person.email ?? t('import.map.noEmail') }}</span>
          </span>
          <span class="muted">{{ t('import.map.tasks', { count: person.tasks }) }}</span>
          <VtSelect :model-value="personValue(person.key)" :options="personOptions(person.email)" :aria-label="t('import.map.personFor', { name: person.name })" @update:model-value="(v: string | number) => setPerson(person.key, v)" />
        </li>
      </ul>
    </section>

    <div class="side">
      <section class="card" aria-labelledby="im-fields">
        <h2 id="im-fields" class="card__title">{{ t('import.map.fields') }}</h2>
        <p class="muted">{{ t('import.map.known') }}</p>
        <template v-for="file in plan.files" :key="file.id">
          <h3 v-if="plan.files.length > 1" class="file">{{ file.name }}</h3>
          <p v-if="file.fields.length === 0" class="muted">{{ t('import.map.noFields') }}</p>
          <ul v-else class="rows">
            <li v-for="field in file.fields" :key="field.key" class="rows__item rows__item--field">
              <span class="who__name"><VtIcon name="chevron-right" :size="14" />{{ field.name }}</span>
              <VtSelect :model-value="fieldValue(file.id, field.key, field.type)" :options="fieldOptions" :aria-label="t('import.map.fieldFor', { name: field.name })" @update:model-value="(v: string | number) => setField(file.id, field.key, v)" />
            </li>
          </ul>
        </template>
      </section>
      <section class="card" aria-labelledby="im-sections">
        <h2 id="im-sections" class="card__title">{{ t('import.map.sectionsTitle') }}</h2>
        <p class="muted">{{ t('import.map.sections', { sections, tags }) }}</p>
      </section>
    </div>
  </div>
</template>

<style scoped>
.map {
  display: grid;
  grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: start;
}
@media (max-width: 900px) {
  .map {
    grid-template-columns: minmax(0, 1fr);
  }
}
.side {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-4);
}
.card {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.card__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
}
.card__title,
.file {
  margin: 0;
  font: var(--vt-type-body-m-medium);
}
.muted {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.rows {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.rows__item {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  align-items: center;
  gap: var(--vt-space-3);
}
.rows__item--field {
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
}
@media (max-width: 600px) {
  .rows__item {
    grid-template-columns: minmax(0, 1fr);
  }
}
.who {
  display: grid;
  min-width: 0;
}
.who__name {
  display: flex;
  align-items: center;
  gap: var(--vt-space-1);
  overflow: hidden;
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
