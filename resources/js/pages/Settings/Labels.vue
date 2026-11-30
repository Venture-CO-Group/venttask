<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { VtButton, VtIcon, VtInput, VtMenu, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import { useUndo } from '@/composables/useUndo'
import { fieldsApi, HUES, hueVar, listOf, type Label } from '@/fields/api'
import type { WorkspaceItem } from '@/shell'

/**
 * Settings · Labels (spec 4, Figma 116:6362): the workspace's labels — create, rename, recolour,
 * delete (undoable; the tasks stay), merge two into one. Changes show at once and jump back if refused.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => fieldsApi(props.workspace.slug))
const canManage = computed(() => props.workspace.role !== 'guest')

const labels = ref<Label[] | null>(null)
const editing = ref<string | null>(null) // a label id, or 'new'
const name = ref('')
const color = ref<string>('task')

async function load() {
  try {
    labels.value = listOf<Label>((await api.value.labels()).data)
  } catch {
    toast({ variant: 'error', title: t('labels.loadFailed') })
  }
}
onMounted(load)

function edit(label: Label | null) {
  editing.value = label?.id ?? 'new'
  name.value = label?.name ?? ''
  color.value = label?.color ?? 'task'
}
function refused(error: unknown) {
  toast({ variant: 'error', title: error instanceof HttpError && error.code === 'label_name_taken' ? t('labels.nameTaken') : t('toast.saveFailed') })
}
async function save() {
  const value = name.value.trim()
  if (value === '') return
  const id = editing.value
  editing.value = null
  try {
    if (id === 'new') await api.value.createLabel(value, color.value)
    else if (id) await api.value.updateLabel(id, { name: value, color: color.value })
    await load()
  } catch (error) {
    editing.value = id
    refused(error)
  }
}
async function remove(label: Label) {
  const before = labels.value
  labels.value = (labels.value ?? []).filter((l) => l.id !== label.id)
  try {
    const res = await api.value.deleteLabel(label.id)
    undo.offer({ token: res.undo_token, title: t('labels.deleted', { name: label.name }), onUndone: load })
  } catch {
    labels.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
const mergeItems = (label: Label): VtMenuItem[] => (labels.value ?? []).filter((l) => l.id !== label.id).map((l) => ({ key: l.id, label: l.name }))
async function merge(label: Label, into: string) {
  const target = labels.value?.find((l) => l.id === into)
  try {
    await api.value.mergeLabel(label.id, into)
    toast({ variant: 'success', title: t('labels.merged', { from: label.name, into: target?.name ?? '' }) })
    await load()
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
</script>

<template>
  <Head :title="t('labels.title')" />
  <AppShell :workspace="workspace" :title="t('labels.title')" active="settings">
    <div class="st">
      <SettingsNav :workspace="workspace" active="labels" />
      <section class="st__main">
        <header class="lb__head">
          <div>
            <h2 class="lb__title">{{ t('labels.title') }}</h2>
            <p class="lb__sub">{{ t('labels.subtitle') }}</p>
          </div>
          <VtButton v-if="canManage" variant="primary" icon="plus" @click="edit(null)">{{ t('labels.new') }}</VtButton>
        </header>

        <p v-if="!labels" class="lb__sub">{{ t('project.loading') }}</p>
        <div v-else class="tbl" role="table" :aria-label="t('labels.title')">
          <div class="tbl__row tbl__row--head" role="row">
            <span role="columnheader">{{ t('labels.columns.label') }}</span>
            <span role="columnheader">{{ t('labels.columns.usedOn') }}</span>
            <span role="columnheader" class="tbl__opt">{{ t('labels.columns.createdBy') }}</span>
            <span role="columnheader"><span class="sr">{{ t('members.columns.actions') }}</span></span>
          </div>
          <form v-if="editing === 'new'" class="tbl__row tbl__row--edit" @submit.prevent="save">
            <VtInput v-model="name" size="sm" :placeholder="t('labels.name')" :aria-label="t('labels.name')" />
            <span class="swatches" role="radiogroup" :aria-label="t('labels.color')">
              <button v-for="hue in HUES" :key="hue" type="button" class="swatch" role="radio" :aria-checked="color === hue" :aria-label="t(`labels.hue.${hue}`)" :style="{ background: hueVar(hue) }" @click="color = hue" />
            </span>
            <span class="end"><VtButton variant="ghost" size="sm" @click="editing = null">{{ t('actions.cancel') }}</VtButton><VtButton type="submit" variant="primary" size="sm">{{ t('project.save') }}</VtButton></span>
          </form>
          <template v-for="label in labels" :key="label.id">
            <form v-if="editing === label.id" class="tbl__row tbl__row--edit" @submit.prevent="save">
              <VtInput v-model="name" size="sm" :aria-label="t('labels.name')" />
              <span class="swatches" role="radiogroup" :aria-label="t('labels.color')">
                <button v-for="hue in HUES" :key="hue" type="button" class="swatch" role="radio" :aria-checked="color === hue" :aria-label="t(`labels.hue.${hue}`)" :style="{ background: hueVar(hue) }" @click="color = hue" />
              </span>
              <span class="end"><VtButton variant="ghost" size="sm" @click="editing = null">{{ t('actions.cancel') }}</VtButton><VtButton type="submit" variant="primary" size="sm">{{ t('project.save') }}</VtButton></span>
            </form>
            <div v-else class="tbl__row" role="row">
              <span role="cell"><span class="tag" :style="{ '--tag': hueVar(label.color) }">{{ label.name }}</span></span>
              <span role="cell" class="muted">{{ t('labels.tasks', { count: label.tasks }) }}</span>
              <span role="cell" class="tbl__opt muted">{{ label.created_by.name }}</span>
              <span role="cell" class="end">
                <template v-if="canManage">
                  <button type="button" class="act" :aria-label="t('labels.edit', { name: label.name })" :title="t('labels.edit', { name: label.name })" @click="edit(label)"><VtIcon name="pen" :size="14" /></button>
                  <VtMenu v-if="mergeItems(label).length > 0" :items="mergeItems(label)" :label="t('labels.mergeInto', { name: label.name })" align="end" @select="(item) => merge(label, item.key)">
                    <template #trigger="slot"><button type="button" class="act" v-bind="slot" :aria-label="t('labels.mergeInto', { name: label.name })" :title="t('labels.mergeInto', { name: label.name })"><VtIcon name="copy" :size="14" /></button></template>
                  </VtMenu>
                  <button type="button" class="act" :aria-label="t('labels.delete', { name: label.name })" :title="t('labels.delete', { name: label.name })" @click="remove(label)"><VtIcon name="trash" :size="14" /></button>
                </template>
              </span>
            </div>
          </template>
          <p v-if="labels.length === 0 && editing !== 'new'" class="lb__empty">{{ t('labels.none') }}</p>
        </div>
        <p class="lb__sub">{{ t('labels.hint') }}</p>
      </section>
    </div>
  </AppShell>
</template>

<style scoped>
.st {
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 3.5) minmax(0, 1fr);
  gap: var(--vt-space-6);
}
.st__main {
  display: grid;
  /* One column that never grows past its track, whatever is inside (tabs, filters, long buttons). */
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-4);
  min-width: 0;
}
.lb__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--vt-space-4);
}
.lb__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.lb__sub,
.lb__empty,
.muted {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.lb__empty {
  padding: var(--vt-space-4);
}
.tbl {
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.tbl__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1.2fr) auto;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.tbl__row--edit {
  grid-template-columns: minmax(0, 1.4fr) minmax(0, 2fr) auto;
  background: var(--vt-surface-2);
}
.tbl__row:last-child {
  border-bottom: 0;
}
.tbl__row--head {
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.tag {
  display: inline-block;
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  /* H43: app/* hues are for AppIcon / GlowLine only — text takes a text token (AA in both themes); the hue tints the chip. */
  background: color-mix(in srgb, var(--tag) 22%, transparent);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
}
.swatches {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.swatch {
  width: var(--vt-space-4);
  height: var(--vt-space-4);
  padding: 0;
  border: 2px solid transparent;
  border-radius: var(--vt-radius-full);
  cursor: pointer;
}
.swatch[aria-checked='true'] {
  border-color: var(--vt-text-primary);
}
.end {
  display: flex;
  justify-content: flex-end;
  gap: var(--vt-space-1);
}
.act {
  display: inline-grid;
  place-items: center;
  padding: var(--vt-space-1);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: none;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.act:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}
@media (max-width: 1023.98px) {
  .st {
    grid-template-columns: minmax(0, 1fr);
  }
  .tbl__opt {
    display: none;
  }
  .tbl__row {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) auto;
  }
  .tbl__row--edit {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
