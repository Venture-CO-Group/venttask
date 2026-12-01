<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onMounted, ref, watch } from 'vue'
import { VtButton, VtIcon, VtInput, VtModal, VtTabs, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { useUndo } from '@/composables/useUndo'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import type { WorkspaceItem } from '@/shell'
import { templatesApi, type TemplateCard } from './api'
import { templateManager, templatesChanged } from './dialogs'

const TemplateContentDialog = defineAsyncComponent(() => import('./TemplateContentDialog.vue'))

/**
 * M6.10 — the template manager (Figma 156:26037, dev notes 1–2 of 156:26360; extra 5): a dialog
 * from "New task ▾ → Manage task templates…", tabs Task / Project templates. A row: name and "N
 * fields · N subtasks · used N×" (a workspace template says so). ···: Rename (inline, Save), Duplicate,
 * Edit content (a task template as a draft task), Delete (Undo 10 s; never touches tasks made from
 * it). Workspace templates are managed by workspace admins only — members see them without the ···.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const menu = useContextMenu()
const api = computed(() => templatesApi(props.workspace.slug))

const ready = ref(false)
onMounted(() => void loadNamespace('projectops').catch(() => undefined).then(() => (ready.value = true)))

const tab = ref<'task' | 'project'>(templateManager.tab)
const lists = ref<Record<'task' | 'project', TemplateCard[] | null>>({ task: null, project: null })
async function load(kind: 'task' | 'project') {
  try {
    lists.value[kind] = (await api.value.list(kind, kind === 'task' ? templateManager.projectId : null)).data
  } catch {
    lists.value[kind] = []
    toast({ variant: 'error', title: t('projectops.manager.loadFailed') })
  }
}
watch(tab, (kind) => void (lists.value[kind] === null && load(kind)), { immediate: true })
const rows = computed(() => lists.value[tab.value] ?? [])
const tabs = computed(() => [
  { id: 'task', label: t('projectops.manager.tabTask') },
  { id: 'project', label: t('projectops.manager.tabProject') },
])

function meta(tpl: TemplateCard): string {
  const used = t('projectops.manager.used', { count: tpl.used ?? 0 })
  if (tpl.scope === 'workspace') return [t('projectops.manager.workspaceTemplate'), used].join(' · ')
  const parts = tpl.kind === 'task'
    ? [t('projectops.manager.fields', { count: tpl.fields ?? 0 }), t('projectops.manager.subtasks', { count: tpl.subtasks })]
    : [t('projectops.manager.tasks', { count: tpl.tasks }), t('projectops.manager.subtasks', { count: tpl.subtasks })]
  return [...parts, used].join(' · ')
}

// ---- rename (inline) ----------------------------------------------------------------------------
const renaming = ref<{ id: string; name: string } | null>(null)
const renameInput = ref<InstanceType<typeof VtInput>[]>([])
async function startRename(tpl: TemplateCard) {
  renaming.value = { id: tpl.id, name: tpl.name }
  await nextTick()
  renameInput.value[0]?.focus?.()
}
async function saveRename(tpl: TemplateCard) {
  const name = renaming.value?.name.trim() ?? ''
  renaming.value = null
  if (name === '' || name === tpl.name) return
  const before = tpl.name
  tpl.name = name
  try {
    await api.value.rename(tpl.id, name)
    templatesChanged()
  } catch {
    tpl.name = before
    toast({ variant: 'error', title: t('projectops.manager.failed') })
  }
}

// ---- the row menu -------------------------------------------------------------------------------
const editing = ref<TemplateCard | null>(null)
function openMenu(event: MouseEvent, tpl: TemplateCard) {
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  const items: ContextMenuItem[] = [
    { key: 'rename', label: t('projectops.manager.rename'), icon: 'edit', testid: 'template-rename' },
    { key: 'duplicate', label: t('projectops.manager.duplicate'), icon: 'copy', testid: 'template-duplicate' },
    ...(tpl.kind === 'task' ? [{ key: 'content', label: t('projectops.manager.editContent'), icon: 'file' as const, testid: 'template-content' }] : []),
    { key: 'delete', label: t('projectops.manager.delete'), icon: 'trash', danger: true, divider: true, testid: 'template-delete' },
  ]
  menu.openAt(box.right, box.bottom + 4, items, (item) => {
    if (item.key === 'rename') void startRename(tpl)
    else if (item.key === 'duplicate') void duplicate(tpl)
    else if (item.key === 'content') editing.value = tpl
    else void remove(tpl)
  }, button, { align: 'end', label: t('projectops.manager.more', { name: tpl.name }) })
}
async function duplicate(tpl: TemplateCard) {
  try {
    const { data } = await api.value.duplicate(tpl.id, t('projectops.manager.copyName', { name: tpl.name }))
    const list = lists.value[tab.value] ?? []
    list.splice(list.indexOf(tpl) + 1, 0, data)
    templatesChanged()
    toast({ variant: 'success', title: t('projectops.manager.duplicated', { name: tpl.name }) })
  } catch {
    toast({ variant: 'error', title: t('projectops.manager.failed') })
  }
}
async function remove(tpl: TemplateCard) {
  const kind = tab.value
  const before = lists.value[kind] ?? []
  lists.value[kind] = before.filter((x) => x.id !== tpl.id)
  try {
    const res = await api.value.remove(tpl.id)
    templatesChanged()
    undo.offer({ token: res.undo_token, title: t('projectops.manager.deleted', { name: tpl.name }), duration: 10_000, onUndone: () => void load(kind).then(templatesChanged) })
  } catch {
    lists.value[kind] = before
    toast({ variant: 'error', title: t('projectops.manager.failed') })
  }
}
function close() {
  templateManager.open = false
}
const title = computed(() => (templateManager.projectName ? t('projectops.manager.title', { project: templateManager.projectName }) : t('projectops.manager.titleWorkspace')))
</script>

<template>
  <VtModal v-if="ready" :open="templateManager.open" :title="title" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && close()">
    <div class="tm" data-testid="template-manager">
      <VtTabs v-model="tab" :tabs="tabs" :label="title" />
      <p v-if="lists[tab] === null" class="tm__note">{{ t('project.loading') }}</p>
      <p v-else-if="rows.length === 0" class="tm__note" data-testid="template-manager-empty">{{ t('projectops.manager.empty') }}</p>
      <ul v-else class="tm__list">
        <li v-for="tpl in rows" :key="tpl.id" class="tm__row" :class="{ 'is-focus': templateManager.focus === tpl.id }" data-testid="template-row">
          <VtIcon :name="tab === 'task' ? 'clipboard' : 'layers'" :size="16" class="tm__icon" />
          <div class="tm__text">
            <form v-if="renaming?.id === tpl.id" class="tm__rename" @submit.prevent="saveRename(tpl)">
              <VtInput ref="renameInput" v-model="renaming.name" maxlength="120" :aria-label="t('projectops.manager.nameLabel')" data-testid="template-rename-input" @keydown.esc.stop="renaming = null" />
              <VtButton size="sm" type="submit" data-testid="template-rename-save">{{ t('projectops.manager.save') }}</VtButton>
            </form>
            <span v-else class="tm__name">{{ tpl.name }}</span>
            <span class="tm__meta">{{ meta(tpl) }}</span>
          </div>
          <button v-if="tpl.can_manage && renaming?.id !== tpl.id" type="button" class="tm__more" aria-haspopup="menu" :aria-label="t('projectops.manager.more', { name: tpl.name })" data-testid="template-more" @click="openMenu($event, tpl)">
            <VtIcon name="more" :size="16" />
          </button>
        </li>
      </ul>
      <p class="tm__note">{{ t('projectops.manager.noteDelete') }}</p>
      <p class="tm__note">{{ t('projectops.manager.noteAdmins') }}</p>
    </div>
    <TemplateContentDialog v-if="editing" :workspace="workspace" :template="editing" @close="editing = null" @saved="(card: TemplateCard) => { Object.assign(editing!, card); editing = null; templatesChanged() }" />
  </VtModal>
</template>

<style scoped>
.tm {
  display: grid;
  gap: var(--vt-space-3);
}
.tm__list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.tm__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  min-height: var(--vt-space-12);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.tm__row.is-focus {
  outline: 1px solid var(--vt-accent-line);
}
.tm__icon {
  flex: none;
  color: var(--vt-app-task);
}
.tm__text {
  display: grid;
  flex: 1;
  gap: var(--vt-space-1);
  min-width: 0;
}
.tm__name {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tm__meta,
.tm__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tm__rename {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.tm__more {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.tm__more:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.tm__more:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
</style>
