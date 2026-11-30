<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, ref, watch } from 'vue'
import { VtAvatar, VtButton, VtEmptyState, VtIcon, VtModal, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import RichTextView from '@/richtext/RichTextView.vue'
import type { RichDoc } from '@/richtext/types'
import type { MentionCandidate } from '@/richtext/MentionList.vue'
import DocTree from './DocTree.vue'
import { docsApi, type DocNode, type DocPage, type DocVersion } from './api'

const RichTextEditor = defineAsyncComponent(() => import('@/richtext/RichTextEditor.vue'))

/**
 * M6.6 E2 — the project's Docs tab (spec 23.6, Figma 144:23628 + dev notes): the page tree on the
 * left, the page on the right — its title, "Edited by … · when · vN", History and Share. Editors
 * write in Tiptap (headings, lists, checklists, code, links, @, # chips, embedded task cards) and
 * save with If-Match (rule 7): someone else's newer save is the conflict banner (pin 3) with a
 * side-by-side compare — keep mine, keep theirs or merge by hand. No realtime co-editing (M7).
 * History: the last 50 versions, a preview, Restore with Undo. Its own chunk. `?doc=<id>` opens a page.
 */
const props = defineProps<{ slug: string; projectId: string; people: MentionCandidate[]; locale: string; timeZone?: string }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => docsApi(props.slug))

const nodes = ref<DocNode[]>([])
const canEdit = ref(false)
const treeLoaded = ref(false)
const page = ref<DocPage | null>(null)
const title = ref('')
const draft = ref<RichDoc | null>(null)
const dirty = ref(false)
const saving = ref(false)
const conflict = ref<DocPage | null>(null)
const comparing = ref(false)

const stamp = (iso: string) =>
  new Intl.DateTimeFormat(props.locale, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: props.timeZone }).format(new Date(iso))

function remember(id: string | null) {
  const url = new URL(window.location.href)
  if (id) url.searchParams.set('doc', id)
  else url.searchParams.delete('doc')
  window.history.replaceState(window.history.state, '', url)
}

async function loadTree(): Promise<void> {
  try {
    const tree = await api.value.tree(props.projectId)
    nodes.value = tree.data
    canEdit.value = tree.meta.can_edit
  } catch {
    toast({ variant: 'error', title: t('docs.toast.loadFailed') })
  } finally {
    treeLoaded.value = true
  }
}

function show(p: DocPage) {
  page.value = p
  title.value = p.title
  draft.value = p.body
  dirty.value = false
  conflict.value = null
}

async function open(id: string): Promise<void> {
  if (page.value?.id === id) return
  try {
    const { data } = await api.value.page(id)
    show(data)
    remember(id)
  } catch {
    toast({ variant: 'error', title: t('docs.toast.loadFailed') })
  }
}

onMounted(async () => {
  await loadTree()
  const wanted = new URLSearchParams(window.location.search).get('doc')
  const first = nodes.value.find((n) => n.id === wanted) ?? nodes.value[0]
  if (first) await open(first.id)
})
watch(() => props.projectId, async () => {
  page.value = null
  await loadTree()
  if (nodes.value[0]) await open(nodes.value[0].id)
})

// ---- the tree ---------------------------------------------------------------------------------------
async function create(parentId: string | null): Promise<void> {
  try {
    const { data } = await api.value.create(props.projectId, t('docs.untitled'), parentId)
    await loadTree()
    show(data)
    remember(data.id)
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

async function move(id: string, parentId: string | null, position: number): Promise<void> {
  const before = nodes.value
  // Optimistic: the page takes its new place at once (rule 6).
  const moving = nodes.value.find((n) => n.id === id)
  if (!moving) return
  const rest = nodes.value.filter((n) => n.id !== id)
  const siblings = rest.filter((n) => n.parent_id === parentId)
  const anchor = siblings[position]
  const placed = { ...moving, parent_id: parentId }
  let at = anchor ? rest.indexOf(anchor) : -1
  if (at < 0) {
    const last = siblings[siblings.length - 1]
    at = last ? rest.indexOf(last) + 1 + (parentId === null ? rest.filter((n) => n.parent_id === last.id).length : 0) : parentId === null ? rest.length : rest.findIndex((n) => n.id === parentId) + 1
  }
  rest.splice(at, 0, placed)
  nodes.value = rest
  try {
    await api.value.move(id, parentId, position)
    await loadTree()
  } catch {
    nodes.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

async function remove(id: string): Promise<void> {
  const before = nodes.value
  const gone = new Set([id, ...nodes.value.filter((n) => n.parent_id === id).map((n) => n.id)])
  nodes.value = nodes.value.filter((n) => !gone.has(n.id))
  const wasOpen = page.value && gone.has(page.value.id)
  if (wasOpen) page.value = null
  try {
    const { undo_token } = await api.value.remove(id)
    undo.offer({ token: undo_token, title: t('docs.toast.deleted'), onUndone: () => void loadTree().then(() => open(id)) })
    if (wasOpen && nodes.value[0]) await open(nodes.value[0].id)
    if (!page.value) remember(null)
  } catch {
    nodes.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

// ---- saving with If-Match ----------------------------------------------------------------------------
function edited(doc: RichDoc) {
  draft.value = doc
  dirty.value = true
}

async function save(forceVersion?: number): Promise<void> {
  const p = page.value
  if (!p || saving.value) return
  const name = title.value.trim()
  if (name === '') {
    title.value = p.title
    return
  }
  saving.value = true
  try {
    const { data } = await api.value.save(p.id, forceVersion ?? p.version, { title: name, ...(draft.value ? { body: draft.value } : {}) })
    show(data)
    nodes.value = nodes.value.map((n) => (n.id === data.id ? { ...n, title: data.title } : n))
    toast({ variant: 'success', title: t('docs.toast.saved') })
  } catch (error) {
    if (error instanceof HttpError && error.status === 409) {
      // Rule 7: someone saved in between — nothing of mine is lost; compare before saving.
      conflict.value = (error.body?.current as DocPage | undefined) ?? null
      if (!conflict.value) toast({ variant: 'error', title: t('toast.saveFailed') })
    } else {
      toast({ variant: 'error', title: error instanceof HttpError && error.status === 422 ? t('errors.rich_text_invalid') : t('toast.saveFailed') })
    }
  } finally {
    saving.value = false
  }
}

function keepMine() {
  const theirs = conflict.value
  comparing.value = false
  if (theirs) void save(theirs.version)
}
function keepTheirs() {
  const theirs = conflict.value
  comparing.value = false
  if (theirs) show(theirs)
}
/** Merge by hand: keep editing my text, now on top of their version; their page stays on the left. */
function merge() {
  const theirs = conflict.value
  const p = page.value
  comparing.value = false
  if (!theirs || !p) return
  page.value = { ...p, version: theirs.version, updated_by: theirs.updated_by, updated_at: theirs.updated_at }
  conflict.value = null
  toast({ variant: 'info', title: t('docs.conflict.merging') })
}

async function share(): Promise<void> {
  if (!page.value) return
  const url = new URL(window.location.href)
  url.searchParams.set('doc', page.value.id)
  try {
    await navigator.clipboard.writeText(url.toString())
    toast({ variant: 'success', title: t('docs.toast.linkCopied') })
  } catch {
    toast({ variant: 'error', title: t('docs.toast.linkFailed') })
  }
}

// ---- version history ---------------------------------------------------------------------------------
const historyOpen = ref(false)
const versions = ref<DocVersion[]>([])
const preview = ref<DocVersion | null>(null)
async function openHistory(): Promise<void> {
  if (!page.value) return
  historyOpen.value = true
  preview.value = null
  try {
    versions.value = (await api.value.versions(page.value.id)).data
  } catch {
    toast({ variant: 'error', title: t('docs.toast.loadFailed') })
  }
}
async function look(v: DocVersion): Promise<void> {
  if (!page.value) return
  try {
    preview.value = (await api.value.version(page.value.id, v.id)).data
  } catch {
    toast({ variant: 'error', title: t('docs.toast.loadFailed') })
  }
}
async function restore(v: DocVersion): Promise<void> {
  const p = page.value
  if (!p) return
  try {
    const { data, undo_token } = await api.value.restore(p.id, v.id, p.version)
    show(data)
    historyOpen.value = false
    nodes.value = nodes.value.map((n) => (n.id === data.id ? { ...n, title: data.title } : n))
    undo.offer({ token: undo_token, title: t('docs.toast.restored', { version: v.version }), onUndone: () => void api.value.page(p.id).then(({ data: back }) => show(back)) })
  } catch (error) {
    if (error instanceof HttpError && error.status === 409) {
      conflict.value = (error.body?.current as DocPage | undefined) ?? null
      historyOpen.value = false
    } else {
      toast({ variant: 'error', title: t('toast.saveFailed') })
    }
  }
}
</script>

<template>
  <div class="docs" data-testid="docs-view">
    <DocTree :nodes="nodes" :active="page?.id ?? null" :can-edit="canEdit" @open="open" @create="create" @move="move" @remove="remove" />

    <section class="page" :aria-label="t('docs.title')">
      <template v-if="page">
        <header class="page__head">
          <div class="page__titles">
            <input
              v-if="page.can_edit"
              v-model="title"
              class="page__title page__title--input"
              :aria-label="t('docs.page.titleLabel')"
              maxlength="200"
              data-testid="doc-title"
              @input="dirty = true"
              @keydown.enter.prevent="save()"
            />
            <h2 v-else class="page__title">{{ page.title }}</h2>
            <p class="page__meta" data-testid="doc-meta">
              <VtAvatar :name="page.updated_by.name" size="xs" alt="" />
              <span>{{ t('docs.page.edited', { name: page.updated_by.name || t('realtime.someone'), time: stamp(page.updated_at), version: page.version }) }}</span>
            </p>
          </div>
          <VtButton variant="ghost" size="sm" icon="history" data-testid="doc-history" @click="openHistory">{{ t('docs.page.history') }}</VtButton>
          <VtButton variant="secondary" size="sm" icon="link" @click="share">{{ t('docs.page.share') }}</VtButton>
        </header>

        <RichTextEditor
          v-if="page.can_edit"
          :key="`${page.id}-${page.version}`"
          :model-value="draft"
          page
          :people="people"
          :workspace="slug"
          :placeholder="t('docs.page.placeholder')"
          :label="t('docs.page.bodyLabel')"
          @update:model-value="edited"
          @submit="(doc) => { draft = doc; void save() }"
        >
          <template #actions>
            <span class="page__actions">
              <span v-if="dirty" class="page__dirty">{{ t('docs.page.unsaved') }}</span>
              <VtButton size="sm" :disabled="saving || !dirty" data-testid="doc-save" @click="save()">{{ t('docs.page.save') }}</VtButton>
            </span>
          </template>
        </RichTextEditor>
        <RichTextView v-else :doc="page.body" />
      </template>
      <VtEmptyState v-else-if="treeLoaded && nodes.length === 0" icon="book" :title="t('docs.empty.title')" :text="t(canEdit ? 'docs.empty.body' : 'docs.empty.readOnly')" />
      <p v-else class="page__state">{{ t('project.loading') }}</p>
    </section>

    <div v-if="conflict" class="conflict" role="alert" data-testid="doc-conflict">
      <VtIcon name="eye" :size="16" />
      <span class="conflict__text">{{ t('docs.conflict.banner', { name: conflict.updated_by.name || t('realtime.someone') }) }}</span>
      <VtButton variant="secondary" size="sm" data-testid="doc-compare" @click="comparing = true">{{ t('docs.conflict.compare') }}</VtButton>
    </div>

    <VtModal :open="comparing" :title="t('docs.conflict.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (comparing = v)">
      <div v-if="conflict" class="compare" data-testid="doc-compare-view">
        <section class="compare__side">
          <h3 class="compare__label">{{ t('docs.conflict.theirs', { name: conflict.updated_by.name || t('realtime.someone'), version: conflict.version }) }}</h3>
          <p class="compare__name">{{ conflict.title }}</p>
          <RichTextView :doc="conflict.body" />
        </section>
        <section class="compare__side">
          <h3 class="compare__label">{{ t('docs.conflict.mine') }}</h3>
          <p class="compare__name">{{ title }}</p>
          <RichTextView :doc="draft" />
        </section>
      </div>
      <div class="compare__actions">
        <VtButton variant="ghost" size="sm" data-testid="doc-keep-theirs" @click="keepTheirs">{{ t('docs.conflict.keepTheirs') }}</VtButton>
        <VtButton variant="secondary" size="sm" data-testid="doc-merge" @click="merge">{{ t('docs.conflict.merge') }}</VtButton>
        <VtButton size="sm" data-testid="doc-keep-mine" @click="keepMine">{{ t('docs.conflict.keepMine') }}</VtButton>
      </div>
    </VtModal>

    <VtModal :open="historyOpen" :title="t('docs.history.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (historyOpen = v)">
      <div class="history" data-testid="doc-versions">
        <ol class="history__list">
          <li v-for="v in versions" :key="v.id">
            <button type="button" class="history__item" :aria-current="preview?.id === v.id ? 'true' : undefined" @click="look(v)">
              <strong>{{ t('docs.history.version', { version: v.version }) }}</strong>
              <span>{{ t('docs.history.by', { name: v.author.name || t('realtime.someone'), time: stamp(v.created_at) }) }}</span>
            </button>
          </li>
        </ol>
        <section class="history__preview">
          <template v-if="preview">
            <p class="compare__name">{{ preview.title }}</p>
            <RichTextView :doc="preview.body" />
            <VtButton v-if="page?.can_edit && preview.version !== page.version" size="sm" data-testid="doc-restore" @click="restore(preview)">{{ t('docs.history.restore') }}</VtButton>
          </template>
          <p v-else class="page__state">{{ t('docs.history.pick') }}</p>
        </section>
      </div>
    </VtModal>
  </div>
</template>

<style scoped>
.docs {
  display: grid;
  grid-template-columns: minmax(0, 240px) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: start;
  padding-top: var(--vt-space-4);
}
.page {
  display: grid;
  gap: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  min-width: 0;
  padding: var(--vt-space-6) var(--vt-space-8);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.page__head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  align-items: center;
}
.page__titles {
  display: grid;
  flex: 1;
  gap: var(--vt-space-1);
  min-width: 0;
}
.page__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h1);
  letter-spacing: var(--vt-type-heading-h1-tracking);
}
.page__title--input {
  width: 100%;
  padding: 0;
  border: 0;
  background: transparent;
  outline: none;
}
.page__title--input:focus-visible {
  box-shadow: inset 0 -2px 0 var(--vt-accent);
}
.page__meta {
  display: flex;
  gap: calc(var(--vt-space-1) * 1.5);
  align-items: center;
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.page__actions {
  display: inline-flex;
  gap: var(--vt-space-2);
  align-items: center;
}
.page__dirty,
.page__state {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.conflict {
  display: flex;
  grid-column: 2;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  align-items: center;
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-status-warning);
  border-radius: var(--vt-radius-md);
  background: var(--vt-status-warning-soft);
  color: var(--vt-text-primary);
}
.conflict > :first-child {
  color: var(--vt-status-warning);
}
.conflict__text {
  flex: 1;
  font: var(--vt-type-body-s);
}
.compare {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--vt-space-4);
}
.compare__side {
  display: grid;
  gap: var(--vt-space-2);
  align-content: start;
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.compare__label {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.compare__name {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m-medium);
}
.compare__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  justify-content: flex-end;
  padding-top: var(--vt-space-3);
}
.history {
  display: grid;
  grid-template-columns: minmax(0, 220px) minmax(0, 1fr);
  gap: var(--vt-space-4);
}
.history__list {
  display: grid;
  gap: var(--vt-space-1);
  align-content: start;
  max-height: 60vh;
  margin: 0;
  padding: 0;
  overflow-y: auto;
  list-style: none;
}
.history__item {
  all: unset;
  display: grid;
  width: 100%;
  box-sizing: border-box;
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.history__item strong {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.history__item[aria-current='true'],
.history__item:hover,
.history__item:focus-visible {
  background: var(--vt-surface-hover);
}
.history__preview {
  display: grid;
  gap: var(--vt-space-2);
  align-content: start;
  min-width: 0;
}
@media (max-width: 900px) {
  .docs,
  .compare,
  .history {
    grid-template-columns: minmax(0, 1fr);
  }
  .conflict {
    grid-column: 1;
  }
  .page {
    padding: var(--vt-space-4);
  }
  /* The title and "Edited by …" take the whole row; History and Share go under them. */
  .page__titles {
    flex-basis: 100%;
  }
}
</style>
