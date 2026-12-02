<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { CustomField } from '@/fields/api'
import { hideColumn, moveColumn, pickerGroups, placeColumn, showColumn, type ColumnKey, type PickerColumn } from './columns'

/**
 * The column picker (Figma 170:26983, dev note 4): search, built-in and custom-field groups, a
 * checkbox per column (Title locked on), drag to reorder — with a keyboard twin: ↑ / ↓ on a row's
 * handle — and Reset to default. Every change applies at once (the parent saves the layout).
 */
const props = defineProps<{
  columns: ColumnKey[]
  fields: CustomField[]
  locale: string
  nameOf: (key: ColumnKey) => string
}>()
const emit = defineEmits<{ change: [columns: ColumnKey[]]; reset: []; close: [] }>()
const { t } = useI18n()

const query = ref('')
const groups = computed(() => pickerGroups(props.columns, props.fields, query.value, props.nameOf, props.locale))
const sections = computed(() => [
  { key: 'builtin', heading: t('table.picker.builtin'), rows: groups.value.builtin },
  { key: 'custom', heading: t('table.picker.custom'), rows: groups.value.custom },
].filter((s) => s.rows.length > 0))

function toggle(row: PickerColumn): void {
  if (row.key === 'title') return
  emit('change', row.visible ? hideColumn(props.columns, row.key) : showColumn(props.columns, row.key))
}

const root = ref<HTMLElement>()
async function moveByKey(event: KeyboardEvent, row: PickerColumn): Promise<void> {
  if (!row.visible || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return
  event.preventDefault()
  const next = moveColumn(props.columns, row.key, event.key === 'ArrowUp' ? -1 : 1)
  if (next === props.columns) return
  emit('change', next)
  await nextTick()
  root.value?.querySelector<HTMLElement>(`[data-handle="${row.key}"]`)?.focus()
}

// Drag and drop between the visible rows of a group (pointer); the handle's arrows are its twin.
const dragging = ref<ColumnKey | null>(null)
function onDragStart(event: DragEvent, row: PickerColumn): void {
  if (!row.visible || row.key === 'title') return event.preventDefault()
  dragging.value = row.key
  event.dataTransfer?.setData('text/plain', row.key)
}
function onDrop(event: DragEvent, row: PickerColumn): void {
  event.preventDefault()
  const key = dragging.value
  dragging.value = null
  if (key && row.visible) emit('change', placeColumn(props.columns, key, row.key))
}
</script>

<template>
  <div ref="root" class="cp" data-testid="column-picker">
    <div class="cp__head">
      <VtIcon name="columns" :size="16" class="cp__icon" />
      <strong class="cp__title">{{ t('table.picker.title') }}</strong>
      <button type="button" class="cp__close" :aria-label="t('table.picker.close')" @click="emit('close')"><VtIcon name="x" :size="16" /></button>
    </div>
    <label class="cp__search">
      <VtIcon name="search" :size="16" />
      <input v-model="query" type="search" class="cp__query" :placeholder="t('table.picker.search')" :aria-label="t('table.picker.search')" data-testid="column-search" />
    </label>
    <section v-for="s in sections" :key="s.key" class="cp__group" :aria-label="s.heading">
      <h3 class="cp__overline">{{ s.heading }}</h3>
      <ul class="cp__list" role="list">
        <li
          v-for="row in s.rows"
          :key="row.key"
          class="cp__row"
          :class="{ 'is-dragging': dragging === row.key }"
          :draggable="row.visible && row.key !== 'title'"
          :data-column="row.key"
          @dragstart="onDragStart($event, row)"
          @dragover.prevent
          @drop="onDrop($event, row)"
        >
          <button
            type="button"
            class="cp__handle"
            :data-handle="row.key"
            :disabled="!row.visible || row.key === 'title'"
            :aria-label="t('table.picker.drag', { column: nameOf(row.key) })"
            :title="t('table.picker.drag', { column: nameOf(row.key) })"
            @keydown="moveByKey($event, row)"
          ><VtIcon name="more" :size="12" /></button>
          <label class="cp__label">
            <input type="checkbox" class="cp__check" :checked="row.visible" :disabled="row.key === 'title'" :data-testid="`column-toggle-${row.key}`" @change="toggle(row)" />
            <span class="cp__name">{{ nameOf(row.key) }}</span>
          </label>
          <span v-if="row.key === 'title'" class="cp__lock" :title="t('table.picker.locked')"><VtIcon name="lock" :size="12" /><span class="sr">{{ t('table.picker.locked') }}</span></span>
        </li>
      </ul>
    </section>
    <p v-if="sections.length === 0" class="cp__none">{{ t('table.picker.noMatch') }}</p>
    <button type="button" class="cp__reset" data-testid="column-reset" @click="emit('reset')"><VtIcon name="refresh" :size="16" />{{ t('table.picker.reset') }}</button>
  </div>
</template>

<style scoped>
.cp {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  width: min(calc(var(--vt-space-10) * 7), calc(100vw - var(--vt-space-8)));
  max-height: min(calc(var(--vt-space-10) * 15), calc(100vh - var(--vt-space-14) * 2));
  overflow-y: auto;
}
.cp__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.cp__icon {
  color: var(--vt-app-task);
}
.cp__title {
  flex: 1;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m-medium);
}
.cp__close,
.cp__handle,
.cp__reset {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.cp__close:focus-visible,
.cp__handle:focus-visible,
.cp__reset:focus-visible,
.cp__check:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.cp__handle:disabled {
  cursor: default;
  opacity: 0.5;
}
.cp__search {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
}
.cp__query {
  all: unset;
  flex: 1;
  min-width: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.cp__overline {
  margin: 0 0 var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.cp__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.cp__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
}
.cp__row.is-dragging {
  opacity: 0.5;
}
.cp__row[draggable='true'] {
  cursor: grab;
}
.cp__label {
  display: flex;
  flex: 1;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  cursor: pointer;
}
.cp__check {
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  margin: 0;
  accent-color: var(--vt-accent);
}
.cp__name {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  overflow-wrap: anywhere;
}
.cp__lock {
  display: inline-flex;
  color: var(--vt-text-secondary);
}
.cp__none {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.cp__reset {
  padding: var(--vt-space-2) var(--vt-space-3);
  font: var(--vt-type-body-s);
}
.cp__reset:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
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
