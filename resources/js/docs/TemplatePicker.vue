<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { VtButton, VtIcon, VtInput, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useUndo } from '@/composables/useUndo'
import { useContextMenu } from '@/composables/useContextMenu'
import RichTextView from '@/richtext/RichTextView.vue'
import type { RichDoc } from '@/richtext/types'
import type { DocTemplate, DocsApi } from './api'

/**
 * M7.2 (b), Figma 167:26654 (template picker, dev note 1; complements 157:26454): "Start from a
 * template" — search, then BUILT-IN (Meeting notes, Project brief, Retro, Spec — in my language),
 * WORKSPACE and THIS PROJECT; a live preview of the picked one; "Use template" makes a new page (v1).
 * A saved template's ··· (whoever manages it): Rename, Delete template (toast with Undo, rule 4).
 * An empty saved group says how to save one.
 */
const props = defineProps<{ api: DocsApi; projectId: string }>()
const emit = defineEmits<{ use: [ref: string, title: string]; close: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const menu = useContextMenu()

const starters = ref<DocTemplate[]>([])
const saved = ref<DocTemplate[]>([])
const loaded = ref(false)
const query = ref('')
const picked = ref<string | null>(null)
const bodies = ref<Record<string, { title: string; body: RichDoc } | 'loading' | 'failed'>>({})
const using = ref(false)

const fold = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase()
const matches = (tpl: DocTemplate) => fold(tpl.name).includes(fold(query.value.trim()))
// A saved group is shown only with something in it; with none saved at all, one hint says how (dev note 1).
const groups = computed(() =>
  [
    { key: 'builtIn', label: t('msgdocs.templates.groupBuiltIn'), items: starters.value.filter(matches), saved: false },
    { key: 'workspace', label: t('msgdocs.templates.groupWorkspace'), items: saved.value.filter((x) => x.scope === 'workspace').filter(matches), saved: true },
    { key: 'project', label: t('msgdocs.templates.groupProject'), items: saved.value.filter((x) => x.scope === 'project').filter(matches), saved: true },
  ].filter((g) => g.items.length > 0),
)
const all = computed(() => groups.value.flatMap((g) => g.items))
const current = computed(() => all.value.find((x) => x.id === picked.value) ?? null)
const preview = computed(() => {
  const tpl = current.value
  if (!tpl) return null
  if (tpl.body) return { title: tpl.title ?? tpl.name, body: tpl.body }
  const got = bodies.value[tpl.id]
  return typeof got === 'object' ? got : null
})

onMounted(async () => {
  try {
    const { data, starters: built } = await props.api.templates(props.projectId)
    starters.value = built
    saved.value = data
    const first = built[0]
    if (first) pick(first)
  } catch {
    toast({ variant: 'error', title: t('docs.toast.loadFailed') })
  } finally {
    loaded.value = true
  }
})

function pick(tpl: DocTemplate): void {
  picked.value = tpl.id
  if (tpl.body || bodies.value[tpl.id]) return
  bodies.value[tpl.id] = 'loading'
  props.api.templateContent(tpl.id).then(
    ({ data }) => (bodies.value[tpl.id] = data),
    () => {
      bodies.value[tpl.id] = 'failed'
      toast({ variant: 'error', title: t('docs.toast.loadFailed') })
    },
  )
}

function use(): void {
  const tpl = current.value
  if (!tpl || using.value) return
  using.value = true
  emit('use', tpl.id, preview.value?.title || tpl.title || tpl.name)
}

// ---- ··· Rename / Delete template --------------------------------------------------------------------
const renaming = ref<string | null>(null)
const draftName = ref('')
const renameInput = ref<HTMLInputElement[]>()
function openMenu(event: MouseEvent, tpl: DocTemplate): void {
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  menu.openAt(box.right, box.bottom + 4, [
    { key: 'rename', label: t('msgdocs.templates.rename'), icon: 'edit', testid: 'doc-template-rename' },
    { key: 'delete', label: t('msgdocs.templates.delete'), icon: 'trash', danger: true, testid: 'doc-template-delete' },
  ], (item) => (item.key === 'rename' ? void startRename(tpl) : void remove(tpl)), button, { align: 'end', label: t('msgdocs.templates.more', { name: tpl.name }) })
}
async function startRename(tpl: DocTemplate): Promise<void> {
  renaming.value = tpl.id
  draftName.value = tpl.name
  await nextTick()
  renameInput.value?.[0]?.select()
}
async function commitRename(tpl: DocTemplate): Promise<void> {
  if (renaming.value !== tpl.id) return
  renaming.value = null
  const name = draftName.value.trim().slice(0, 60)
  if (name === '' || name === tpl.name) return
  const before = tpl.name
  tpl.name = name // at once (rule 6)
  try {
    await props.api.renameTemplate(tpl.id, name)
    toast({ variant: 'success', title: t('msgdocs.templates.renamed') })
  } catch {
    tpl.name = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function remove(tpl: DocTemplate): Promise<void> {
  const before = saved.value
  saved.value = saved.value.filter((x) => x.id !== tpl.id)
  if (picked.value === tpl.id) picked.value = starters.value[0]?.id ?? null
  try {
    const { undo_token } = await props.api.removeTemplate(tpl.id)
    undo.offer({ token: undo_token, title: t('msgdocs.templates.deleted'), description: t('msgdocs.templates.deletedBody', { name: tpl.name }), onUndone: () => (saved.value = before) })
  } catch {
    saved.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
</script>

<template>
  <div class="tp" data-testid="doc-template-picker">
    <VtInput v-model="query" icon="search" :placeholder="t('msgdocs.templates.search')" :aria-label="t('msgdocs.templates.search')" data-testid="doc-template-search" />
    <div class="tp__body">
      <div class="tp__list" role="listbox" :aria-label="t('msgdocs.templates.pickerTitle')">
        <template v-for="g in groups" :key="g.key">
          <p class="tp__group">{{ g.label }}</p>
          <div v-for="tpl in g.items" :key="tpl.id" class="tp__row" :class="{ 'is-picked': tpl.id === picked }">
            <input
              v-if="renaming === tpl.id"
              ref="renameInput"
              v-model="draftName"
              class="tp__rename"
              maxlength="60"
              :aria-label="t('msgdocs.templates.renameTitle')"
              data-testid="doc-template-rename-input"
              @keydown.enter.prevent="commitRename(tpl)"
              @keydown.esc.prevent="renaming = null"
              @blur="commitRename(tpl)"
            />
            <button
              v-else
              type="button"
              role="option"
              class="tp__item"
              :aria-selected="tpl.id === picked"
              :data-template="tpl.id"
              data-testid="doc-template-item"
              @click="pick(tpl)"
              @dblclick="pick(tpl); use()"
            >
              <VtIcon :name="g.saved ? 'layout' : 'file'" :size="14" class="tp__icon" />
              <span class="tp__name">{{ tpl.name }}</span>
            </button>
            <button v-if="g.saved && tpl.can_manage && renaming !== tpl.id" type="button" class="tp__more" :aria-label="t('msgdocs.templates.more', { name: tpl.name })" data-testid="doc-template-more" @click="openMenu($event, tpl)">
              <VtIcon name="more" :size="12" />
            </button>
          </div>
        </template>
        <div v-if="loaded && saved.length === 0" class="tp__empty" data-testid="doc-template-empty">
          <VtIcon name="layout" :size="18" />
          <p class="tp__empty-title">{{ t('msgdocs.templates.emptySaved') }}</p>
          <p class="tp__empty-hint">{{ t('msgdocs.templates.emptySavedHint') }}</p>
        </div>
        <p v-if="loaded && query.trim() !== '' && all.length === 0" class="tp__none">{{ t('msgdocs.templates.noMatch') }}</p>
      </div>
      <section class="tp__preview" aria-live="polite" data-testid="doc-template-preview">
        <template v-if="preview">
          <p class="tp__title">{{ preview.title }}</p>
          <RichTextView :doc="preview.body" class="tp__doc" />
        </template>
        <p v-else-if="!loaded || (current && bodies[current.id] === 'loading')" class="tp__state">{{ t('project.loading') }}</p>
      </section>
    </div>
    <div class="tp__actions">
      <VtButton variant="ghost" size="sm" @click="emit('close')">{{ t('collab.comment.cancel') }}</VtButton>
      <VtButton size="sm" icon="check" :disabled="!current || using" data-testid="doc-template-use" @click="use">{{ t('msgdocs.templates.use') }}</VtButton>
    </div>
  </div>
</template>

<style scoped>
.tp {
  display: grid;
  gap: var(--vt-space-3);
}
.tp__body {
  display: grid;
  grid-template-columns: minmax(0, calc(var(--vt-space-10) * 5.75)) minmax(0, 1fr);
  gap: var(--vt-space-3);
  align-items: stretch;
}
.tp__list {
  display: grid;
  gap: var(--vt-space-1);
  align-content: start;
  max-height: 60vh;
  overflow-y: auto;
}
.tp__group {
  margin: var(--vt-space-1) 0 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}
.tp__row {
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
  min-height: var(--vt-space-8);
  padding-right: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-sm);
}
.tp__row.is-picked,
.tp__row:hover {
  background: var(--vt-surface-hover);
}
.tp__item {
  all: unset;
  display: flex;
  flex: 1;
  gap: var(--vt-space-2);
  align-items: center;
  min-width: 0;
  min-height: var(--vt-space-8);
  padding-left: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.tp__item:focus-visible,
.tp__more:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: -2px;
  border-radius: var(--vt-radius-sm);
}
.tp__icon {
  flex: none;
  color: var(--vt-text-secondary);
}
.tp__name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tp__more {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-5);
  height: var(--vt-space-5);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.tp__rename {
  flex: 1;
  min-width: 0;
  margin: 0 var(--vt-space-1);
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.tp__empty {
  display: grid;
  gap: calc(var(--vt-space-1) * 1.5);
  justify-items: center;
  padding: var(--vt-space-4) var(--vt-space-3);
  border: 1px dashed var(--vt-border);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  text-align: center;
}
.tp__empty-title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.tp__empty-hint,
.tp__none,
.tp__state {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tp__preview {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  align-content: start;
  min-width: 0;
  max-height: 60vh;
  padding: var(--vt-space-4);
  overflow-y: auto;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.tp__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h2);
  letter-spacing: var(--vt-type-heading-h2-tracking);
}
.tp__doc {
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.tp__actions {
  display: flex;
  gap: var(--vt-space-2);
  justify-content: flex-end;
}
@media (max-width: 640px) {
  .tp__body {
    grid-template-columns: minmax(0, 1fr);
  }
  .tp__preview {
    max-height: 30vh;
  }
}
</style>
