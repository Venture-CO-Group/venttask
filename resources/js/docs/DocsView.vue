<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, provide, ref, watch } from 'vue'
import { VtAvatar, VtButton, VtIcon, VtModal, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import RichTextView from '@/richtext/RichTextView.vue'
import type { RichDoc } from '@/richtext/types'
import type { MentionCandidate } from '@/richtext/MentionList.vue'
import DocTree from './DocTree.vue'
import CompareView from './CompareView.vue'
import { docsApi, type DocNode, type DocPage, type DocVersion } from './api'
import { markOpened } from '@/sidebar/api'
import { DOC_FILES, DOC_MAX_FILES, DOC_MAX_MB, createDocFiles, type UploadRefusal } from '@/richtext/docFiles'

const RichTextEditor = defineAsyncComponent(() => import('@/richtext/RichTextEditor.vue'))
const DocTrash = defineAsyncComponent(() => import('./DocTrash.vue'))
const TemplatePicker = defineAsyncComponent(() => import('./TemplatePicker.vue'))
const SaveTemplateDialog = defineAsyncComponent(() => import('./SaveTemplateDialog.vue'))

/**
 * M6.6 E2 — the project's Docs tab (spec 23.6, Figma 144:23628 + dev notes): the page tree on the
 * left, the page on the right — its title, "Edited by … · when · vN", History and Share. Editors
 * write in Tiptap (headings, lists, checklists, code, links, @, # chips, embedded task cards) and
 * save with If-Match (rule 7): someone else's newer save is the conflict banner (pin 3) with a
 * side-by-side compare — keep mine, keep theirs or merge by hand. No realtime co-editing (M7).
 * History: the last 50 versions, a preview, Restore with Undo. Its own chunk. `?doc=<id>` opens a page.
 * M6.10 (Figma 157:26298, 157:26356, 157:26411, 157:26481, 157:26454 + dev notes 3, 4): the sticky
 * toolbar (its last button is History); the tree's ··· — Add sub-page, Rename, Duplicate, Copy link,
 * Move to…, Delete page (Undo; a confirm first when sub-pages go with it); the history dialog
 * (snapshot list → preview → Compare → Restore = a new version); the line-level compare view (also
 * the conflict's); the empty project ("No docs yet" + New page).
 * M6.13 (H57 7): "Trash" under the tree (and in the empty project) opens the project's deleted
 * pages in place of the page — editors and up; a restored page opens with its subpages back.
 * M7.2 (Figma 167:26654 + dev notes): "From template" on the empty project and in the tree's
 * "New page ▾" (built-in, workspace and this project's templates → a new page v1); ··· → Save as
 * template… (project admin: this project; workspace owner / admin: the whole workspace); the
 * toolbar's Image and Attach (presigned upload → scan → preview only when clean; the JSON keeps the
 * file id only); an opened page goes into ⌘K Recent and My Day's Jump back in.
 */
const props = defineProps<{
  slug: string
  projectId: string
  people: MentionCandidate[]
  locale: string
  timeZone?: string
  /** M7.2 (b): may save "This project" templates (the project admin). */
  projectAdmin?: boolean
  /** M7.2 (b): may save "Whole workspace" templates (workspace owner / admin). */
  workspaceAdmin?: boolean
  projectPrivate?: boolean
}>()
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
const trashOpen = ref(false)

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

// ---- M7.2 (c): the files a page refers to (images, attachments) -----------------------------------------
const editorRef = ref<{ removeFile: (id: string) => void } | null>(null)
function refused({ code, name }: UploadRefusal): void {
  const known: Record<string, [string, string]> = {
    doc_file_too_large: ['msgdocs.docfiles.tooLarge', t('msgdocs.docfiles.tooLargeBody', { mb: DOC_MAX_MB })],
    file_type_blocked: ['msgdocs.docfiles.blockedType', t('msgdocs.docfiles.blockedTypeBody', { ext: name.includes('.') ? name.slice(name.lastIndexOf('.') + 1).toLowerCase() : '' })],
    doc_files_limit: ['msgdocs.docfiles.limit', t('msgdocs.docfiles.limitBody', { count: DOC_MAX_FILES })],
  }
  const hit = known[code]
  if (hit) {
    toast({ variant: code === 'doc_files_limit' ? 'warning' : 'error', title: t(hit[0]), description: hit[1] })
    return
  }
  const description = ['file_too_large', 'storage_quota_exceeded', 'files_unavailable'].includes(code)
    ? t(`files.refused.${code}`)
    : code === 'upload_network' ? t('files.failed.network') : t('files.toast.uploadFailed')
  toast({ variant: 'error', title: t('msgdocs.docfiles.failed', { name }), description })
}
const docFiles = createDocFiles(props.slug, () => api.value, () => page.value?.id ?? null, props.locale, refused, (infected) =>
  toast({ variant: 'error', title: infected ? t('files.infected') : t('files.toast.downloadFailed') }),
)
provide(DOC_FILES, docFiles)
function uploads(file: File, _kind: 'image' | 'file', inserted: (id: string) => void): void {
  // Review: the node goes onto the page the upload started from — not another one opened meanwhile.
  const startedOn = page.value?.id
  void docFiles.upload(file, { inserted: (id) => (page.value?.id === startedOn ? inserted(id) : undefined), failed: (id) => editorRef.value?.removeFile(id) })
}

function show(p: DocPage) {
  if (page.value?.id !== p.id) {
    docFiles.reset()
    markOpened(props.slug, 'docs', p.id) // M7.2 (a): ⌘K Recent and Jump back in
  }
  page.value = p
  title.value = p.title
  draft.value = p.body
  dirty.value = false
  conflict.value = null
}

async function open(id: string): Promise<void> {
  trashOpen.value = false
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

// ---- the trash (H57 7) -------------------------------------------------------------------------------
function openTrash() {
  trashOpen.value = true
}
async function restoredFromTrash(p: DocPage): Promise<void> {
  await loadTree()
  trashOpen.value = false
  show(p)
  remember(p.id)
}
function closeTrash() {
  trashOpen.value = false
  if (!page.value && nodes.value[0]) void open(nodes.value[0].id)
}

// ---- M7.2 (b): templates --------------------------------------------------------------------------------
const pickerOpen = ref(false)
const savingTemplate = ref<DocNode | null>(null)
async function useTemplate(ref_: string, name: string): Promise<void> {
  try {
    const { data } = await api.value.create(props.projectId, name || t('docs.untitled'), null, ref_)
    pickerOpen.value = false
    await loadTree()
    trashOpen.value = false
    show(data)
    remember(data.id)
    toast({ variant: 'success', title: t('msgdocs.templates.created', { name }) })
  } catch {
    pickerOpen.value = false
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
function openSaveTemplate(id: string): void {
  savingTemplate.value = nodes.value.find((n) => n.id === id) ?? null
}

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

async function move(id: string, parentId: string | null, position: number, version?: number): Promise<boolean> {
  const before = nodes.value
  // Optimistic: the page takes its new place at once (rule 6).
  const node = nodes.value.find((n) => n.id === id)
  if (!node) return false
  const rest = nodes.value.filter((n) => n.id !== id)
  const siblings = rest.filter((n) => n.parent_id === parentId)
  const anchor = siblings[position]
  const placed = { ...node, parent_id: parentId }
  let at = anchor ? rest.indexOf(anchor) : -1
  if (at < 0) {
    const last = siblings[siblings.length - 1]
    at = last ? rest.indexOf(last) + 1 + (parentId === null ? rest.filter((n) => n.parent_id === last.id).length : 0) : parentId === null ? rest.length : rest.findIndex((n) => n.id === parentId) + 1
  }
  rest.splice(at, 0, placed)
  nodes.value = rest
  try {
    await api.value.move(id, parentId, position, version)
    await loadTree()
    return true
  } catch (error) {
    nodes.value = before
    toast({ variant: 'error', title: error instanceof HttpError && error.status === 409 ? t('msgdocs.toast.moveConflict') : t('toast.saveFailed') })
    if (error instanceof HttpError && error.status === 409) void loadTree()
    return false
  }
}

/** Delete page (dev note 4): Undo; when its sub-pages go too, a confirm first. */
const confirmDelete = ref<{ id: string; title: string; count: number } | null>(null)
function askRemove(id: string): void {
  const count = nodes.value.filter((n) => n.parent_id === id).length
  if (count === 0) void remove(id)
  else confirmDelete.value = { id, title: nodes.value.find((n) => n.id === id)?.title ?? '', count }
}

async function rename(id: string, name: string): Promise<void> {
  const node = nodes.value.find((n) => n.id === id)
  if (!node) return
  const before = node.title
  node.title = name // at once (rule 6)
  if (page.value?.id === id) title.value = name
  try {
    const version = page.value?.id === id ? page.value.version : node.version ?? 1
    const { data } = await api.value.save(id, version, { title: name })
    node.version = data.version
    if (page.value?.id === id) show({ ...data, body: draft.value ?? data.body })
  } catch (error) {
    node.title = before
    if (page.value?.id === id) title.value = before
    toast({ variant: 'error', title: error instanceof HttpError && error.status === 409 ? t('msgdocs.toast.renameConflict') : t('toast.saveFailed') })
    if (error instanceof HttpError && error.status === 409) void loadTree()
  }
}

async function duplicate(id: string): Promise<void> {
  const node = nodes.value.find((n) => n.id === id)
  if (!node) return
  try {
    const { data } = await api.value.duplicate(id, t('msgdocs.tree.copyOf', { title: node.title }))
    await loadTree()
    show(data)
    remember(data.id)
    toast({ variant: 'success', title: t('msgdocs.toast.duplicated') })
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

async function copyLink(id: string): Promise<void> {
  const url = new URL(window.location.href)
  url.searchParams.set('doc', id)
  try {
    await navigator.clipboard.writeText(url.toString())
    toast({ variant: 'success', title: t('docs.toast.linkCopied') })
  } catch {
    toast({ variant: 'error', title: t('docs.toast.linkFailed') })
  }
}

// ---- Move to… (extra 8): another top page or the top level, still two levels deep -------------------------
const moving = ref<DocNode | null>(null)
const moveTarget = ref<string>('')
const moveTargets = computed(() => {
  const m = moving.value
  if (!m) return []
  // A page with sub-pages stays on the top level; a page never goes under itself.
  return nodes.value.some((n) => n.parent_id === m.id) ? [] : nodes.value.filter((n) => n.parent_id === null && n.id !== m.id)
})
function openMoveTo(id: string): void {
  moving.value = nodes.value.find((n) => n.id === id) ?? null
  moveTarget.value = moving.value?.parent_id ?? ''
}
async function confirmMove(): Promise<void> {
  const m = moving.value
  if (!m) return
  moving.value = null
  const parentId = moveTarget.value === '' ? null : moveTarget.value
  if (parentId === m.parent_id) return
  const end = nodes.value.filter((n) => n.parent_id === parentId && n.id !== m.id).length
  const from = m.parent_id
  const at = nodes.value.filter((n) => n.parent_id === from).findIndex((n) => n.id === m.id)
  const ok = await move(m.id, parentId, end, m.version)
  if (ok) {
    const where = parentId === null ? t('msgdocs.move.topLevel') : nodes.value.find((n) => n.id === parentId)?.title ?? ''
    toast({ variant: 'success', title: t('msgdocs.toast.moved', { title: m.title, where }), action: { label: t('actions.undo'), onAction: () => void move(m.id, from, Math.max(0, at)) } })
  }
}

async function remove(id: string): Promise<void> {
  confirmDelete.value = null
  const before = nodes.value
  const gone = new Set([id, ...nodes.value.filter((n) => n.parent_id === id).map((n) => n.id)])
  nodes.value = nodes.value.filter((n) => !gone.has(n.id))
  const wasOpen = page.value && gone.has(page.value.id)
  if (wasOpen) page.value = null
  try {
    const { undo_token } = await api.value.remove(id)
    undo.offer({ token: undo_token, title: t('docs.toast.deleted'), duration: 10_000, onUndone: () => void loadTree().then(() => open(id)) })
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
      const tooMany = error instanceof HttpError && (error.body?.errors as Record<string, string[]> | undefined)?.body?.[0] === 'errors.doc_files_limit'
      if (tooMany) toast({ variant: 'warning', title: t('msgdocs.docfiles.limit'), description: t('msgdocs.docfiles.limitBody', { count: DOC_MAX_FILES }) })
      else toast({ variant: 'error', title: error instanceof HttpError && error.status === 422 ? t('errors.rich_text_invalid') : t('toast.saveFailed') })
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
/** Compare (Figma 157:26481): the picked version (left) against the page as it is now (right). */
const comparingVersion = ref(false)
const whenVersion = (v: { created_at: string; author: { name: string } }) => t('msgdocs.history.when', { time: stamp(v.created_at), name: v.author.name || t('realtime.someone') })
async function openHistory(): Promise<void> {
  if (!page.value) return
  historyOpen.value = true
  preview.value = null
  comparingVersion.value = false
  try {
    versions.value = (await api.value.versions(page.value.id)).data
    const first = versions.value[0]
    if (first) await look(first)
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
    comparingVersion.value = false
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
    <DocTree
      v-if="!(treeLoaded && nodes.length === 0)"
      :nodes="nodes"
      :active="page?.id ?? null"
      :can-edit="canEdit"
      :trash-open="trashOpen"
      :can-save-template="canEdit && (projectAdmin || workspaceAdmin)"
      @from-template="pickerOpen = true"
      @save-template="openSaveTemplate"
      @trash="openTrash"
      @open="open"
      @create="create"
      @move="move"
      @remove="askRemove"
      @rename="rename"
      @duplicate="duplicate"
      @copy-link="copyLink"
      @move-to="openMoveTo"
    />

    <section class="page" :class="{ 'page--empty': treeLoaded && nodes.length === 0 }" :aria-label="t('docs.title')">
      <DocTrash v-if="trashOpen" :api="api" :project-id="projectId" :locale="locale" @restored="restoredFromTrash" @close="closeTrash" />
      <template v-else-if="page">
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
          <VtButton v-if="!page.can_edit" variant="ghost" size="sm" icon="history" data-testid="doc-history" @click="openHistory">{{ t('docs.page.history') }}</VtButton>
          <VtButton variant="secondary" size="sm" icon="link" @click="share">{{ t('docs.page.share') }}</VtButton>
        </header>

        <RichTextEditor
          v-if="page.can_edit"
          ref="editorRef"
          :key="`${page.id}-${page.version}`"
          :uploads="uploads"
          :model-value="draft"
          page
          :people="people"
          :workspace="slug"
          :placeholder="t('msgdocs.page.placeholder')"
          :label="t('docs.page.bodyLabel')"
          @update:model-value="edited"
          @submit="(doc) => { draft = doc; void save() }"
        >
          <template #toolbar-end>
            <button type="button" class="tool" :aria-label="t('docs.page.history')" :title="t('docs.page.history')" data-testid="doc-history" @mousedown.prevent @click="openHistory"><VtIcon name="history" :size="14" /></button>
          </template>
          <template #actions>
            <span class="page__actions">
              <span v-if="dirty" class="page__dirty">{{ t('docs.page.unsaved') }}</span>
              <VtButton size="sm" :disabled="saving || !dirty" data-testid="doc-save" @click="save()">{{ t('docs.page.save') }}</VtButton>
            </span>
          </template>
        </RichTextEditor>
        <RichTextView v-else :doc="page.body" />
      </template>
      <div v-else-if="treeLoaded && nodes.length === 0" class="empty" data-testid="docs-empty">
        <VtIcon name="book" :size="24" />
        <h2 class="empty__title">{{ t('msgdocs.empty.docsTitle') }}</h2>
        <p class="empty__text">{{ t(canEdit ? 'msgdocs.empty.docs' : 'docs.empty.readOnly') }}</p>
        <span v-if="canEdit" class="empty__actions">
          <VtButton size="sm" icon="plus" data-testid="docs-new-page" @click="create(null)">{{ t('msgdocs.empty.newPage') }}</VtButton>
          <VtButton variant="ghost" size="sm" icon="copy" data-testid="docs-from-template" @click="pickerOpen = true">{{ t('msgdocs.templates.fromTemplate') }}</VtButton>
        </span>
        <VtButton v-if="canEdit" variant="ghost" size="sm" icon="trash" data-testid="docs-empty-trash" @click="openTrash">{{ t('msgdocs.trash.open') }}</VtButton>
      </div>
      <p v-else class="page__state">{{ t('project.loading') }}</p>
    </section>

    <div v-if="conflict" class="conflict" role="alert" data-testid="doc-conflict">
      <VtIcon name="eye" :size="16" />
      <span class="conflict__text">{{ t('docs.conflict.banner', { name: conflict.updated_by.name || t('realtime.someone') }) }}</span>
      <VtButton variant="secondary" size="sm" data-testid="doc-compare" @click="comparing = true">{{ t('docs.conflict.compare') }}</VtButton>
    </div>

    <VtModal :open="comparing" :title="t('docs.conflict.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (comparing = v)">
      <CompareView
        v-if="conflict"
        :left-label="t('docs.conflict.theirs', { name: conflict.updated_by.name || t('realtime.someone'), version: conflict.version })"
        :right-label="t('docs.conflict.mine')"
        :left="conflict.body"
        :right="draft"
        :left-title="conflict.title"
        :right-title="title"
      >
        <VtButton variant="ghost" size="sm" data-testid="doc-keep-theirs" @click="keepTheirs">{{ t('docs.conflict.keepTheirs') }}</VtButton>
        <VtButton variant="secondary" size="sm" data-testid="doc-merge" @click="merge">{{ t('docs.conflict.merge') }}</VtButton>
        <VtButton size="sm" data-testid="doc-keep-mine" @click="keepMine">{{ t('docs.conflict.keepMine') }}</VtButton>
      </CompareView>
    </VtModal>

    <VtModal :open="historyOpen" :title="comparingVersion ? t('msgdocs.compare.title') : t('docs.history.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (historyOpen = v)">
      <CompareView
        v-if="comparingVersion && preview && page"
        :left-label="whenVersion(preview)"
        :right-label="t('msgdocs.compare.current', { time: stamp(page.updated_at), name: page.updated_by.name || t('realtime.someone') })"
        :left="preview.body ?? null"
        :right="page.body"
        :left-title="preview.title"
        :right-title="page.title"
      >
        <VtButton variant="ghost" size="sm" data-testid="doc-compare-close" @click="comparingVersion = false">{{ t('msgdocs.compare.close') }}</VtButton>
        <VtButton v-if="page.can_edit && preview.version !== page.version" variant="secondary" size="sm" icon="refresh" data-testid="doc-compare-restore" @click="restore(preview)">{{ t('msgdocs.history.restoreFrom', { time: stamp(preview.created_at) }) }}</VtButton>
      </CompareView>
      <div v-else class="history" data-testid="doc-versions">
        <ol class="history__list">
          <li v-for="(v, i) in versions" :key="v.id">
            <button type="button" class="history__item" :aria-current="preview?.id === v.id ? 'true' : undefined" @click="look(v)">
              <strong>{{ i === versions.length - 1 && v.version === 1 ? t('msgdocs.history.created', { time: stamp(v.created_at) }) : stamp(v.created_at) }}</strong>
              <span>{{ v.author.name || t('realtime.someone') }}</span>
            </button>
          </li>
        </ol>
        <section class="history__preview">
          <template v-if="preview">
            <p class="history__name">{{ t('msgdocs.history.previewTitle', { title: preview.title, time: stamp(preview.created_at) }) }}</p>
            <RichTextView :doc="preview.body" class="history__body" />
            <div class="history__actions">
              <VtButton variant="secondary" size="sm" icon="columns" data-testid="doc-version-compare" @click="comparingVersion = true">{{ t('docs.conflict.compare') }}</VtButton>
              <VtButton v-if="page?.can_edit && preview.version !== page.version" size="sm" icon="refresh" data-testid="doc-restore" @click="restore(preview)">{{ t('msgdocs.history.restore') }}</VtButton>
            </div>
          </template>
          <p v-else class="page__state">{{ t('docs.history.pick') }}</p>
        </section>
      </div>
    </VtModal>

    <VtModal :open="moving !== null" :title="t('msgdocs.move.title', { title: moving?.title ?? '' })" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => { if (!v) moving = null }">
      <fieldset class="move" data-testid="doc-move-dialog">
        <legend class="move__legend">{{ t('msgdocs.move.legend') }}</legend>
        <label class="move__row"><input v-model="moveTarget" type="radio" name="doc-move" value="" /> <span>{{ t('msgdocs.move.topLevel') }}</span></label>
        <label v-for="n in moveTargets" :key="n.id" class="move__row"><input v-model="moveTarget" type="radio" name="doc-move" :value="n.id" /> <span>{{ t('msgdocs.move.under', { title: n.title }) }}</span></label>
        <p v-if="moving && moveTargets.length === 0" class="move__note">{{ t('msgdocs.move.hasSubpages') }}</p>
      </fieldset>
      <div class="move__actions">
        <VtButton variant="ghost" size="sm" @click="moving = null">{{ t('collab.comment.cancel') }}</VtButton>
        <VtButton size="sm" data-testid="doc-move-confirm" :disabled="moving !== null && (moveTarget === '' ? moving.parent_id === null : moveTarget === moving.parent_id)" @click="confirmMove">{{ t('msgdocs.move.confirm') }}</VtButton>
      </div>
    </VtModal>

    <VtModal :open="pickerOpen" :title="t('msgdocs.templates.pickerTitle')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (pickerOpen = v)">
      <TemplatePicker v-if="pickerOpen" :api="api" :project-id="projectId" @use="useTemplate" @close="pickerOpen = false" />
    </VtModal>

    <VtModal :open="savingTemplate !== null" :title="t('msgdocs.templates.saveTitle')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => { if (!v) savingTemplate = null }">
      <SaveTemplateDialog
        v-if="savingTemplate"
        :api="api"
        :doc-id="savingTemplate.id"
        :title="savingTemplate.title"
        :can-project="!!projectAdmin"
        :can-workspace="!!workspaceAdmin"
        :project-private="!!projectPrivate"
        @saved="savingTemplate = null"
        @close="savingTemplate = null"
      />
    </VtModal>

    <VtModal :open="confirmDelete !== null" :title="t('msgdocs.delete.title', { title: confirmDelete?.title ?? '' })" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => { if (!v) confirmDelete = null }">
      <p class="move__note" data-testid="doc-delete-confirm">{{ t('msgdocs.delete.body', { count: confirmDelete?.count ?? 0 }) }}</p>
      <div class="move__actions">
        <VtButton variant="ghost" size="sm" @click="confirmDelete = null">{{ t('collab.comment.cancel') }}</VtButton>
        <VtButton variant="danger" size="sm" icon="trash" data-testid="doc-delete-confirm-yes" @click="confirmDelete && remove(confirmDelete.id)">{{ t('msgdocs.tree.delete') }}</VtButton>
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
/* Figma 157:26411, 157:26481: the history and the compare view take a wide dialog. */
:global(.vt-modal__panel:has(.cmp)) {
  width: min(calc(100vw - var(--vt-space-8)), calc(var(--vt-space-14) * 20));
  max-width: none;
}
:global(.vt-modal__panel:has(.history)) {
  width: min(calc(100vw - var(--vt-space-8)), calc(var(--vt-space-14) * 13));
  max-width: none;
}
/* Figma 157:26454: no pages yet — one dashed card across the whole width. */
.page--empty {
  grid-column: 1 / -1;
}
.empty {
  display: grid;
  gap: var(--vt-space-2);
  justify-items: center;
  padding: var(--vt-space-8) var(--vt-space-4);
  border: 1px dashed var(--vt-border);
  border-radius: var(--vt-radius-lg);
  color: var(--vt-text-secondary);
  text-align: center;
}
.empty__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  justify-content: center;
}
/* Figma 167:26654: the template picker takes a wide dialog (list + preview). */
:global(.vt-modal__panel:has(.tp)) {
  width: min(calc(100vw - var(--vt-space-8)), calc(var(--vt-space-14) * 11));
  max-width: none;
}
.empty__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h3);
}
.empty__text {
  margin: 0;
  font: var(--vt-type-body-s);
}
.tool {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.tool:hover,
.tool:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.history__name {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.history__body {
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.history__actions {
  display: grid;
  gap: var(--vt-space-2);
  justify-items: start;
}
.move {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  border: 0;
}
.move__legend {
  margin-bottom: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.move__row {
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.move__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.move__actions {
  display: flex;
  gap: var(--vt-space-2);
  justify-content: flex-end;
  padding-top: var(--vt-space-4);
}
.history {
  display: grid;
  grid-template-columns: minmax(0, 220px) minmax(0, 1fr);
  gap: var(--vt-space-4);
}
.history__list {
  display: grid;
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  gap: var(--vt-space-1);
  align-content: start;
  max-height: 60vh;
  margin: 0;
  padding: var(--vt-space-2);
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
