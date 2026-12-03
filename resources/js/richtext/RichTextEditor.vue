<script setup lang="ts">
import { onBeforeUnmount, ref, shallowRef, watch, type Component } from 'vue'
import type { Extensions } from '@tiptap/core'
import type { SuggestionProps } from '@tiptap/suggestion'
import { Editor, EditorContent, Extension, VueRenderer } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Mention from '@tiptap/extension-mention'
import { TaskItem, TaskList } from '@tiptap/extension-list'
import { Placeholder } from '@tiptap/extensions'
import { VtIcon, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import MentionList, { type MentionCandidate } from './MentionList.vue'
import TaskRefList from './TaskRefList.vue'
import { TaskRef } from './taskRefExtension'
import { TaskCardBlock } from './taskCardExtension'
import { DocImageBlock, FileAttachmentBlock } from './imageExtension'
import { fetchCards, rememberCards, workspaceIdOf, type TaskRefCard } from './taskRefs'
import { searchApi } from '@/search/api'
import { sidebarApi } from '@/sidebar/api'
import LinkPopover from './LinkPopover.vue'
import type { Box } from './floating'
import { placeNear } from './floating'
import { filterPeople, safeHref, type RichDoc } from './types'
import BlockList from './BlockList.vue'
import { BLOCKS, SlashBlocks, applyBlock, currentBlock, type Block, type BlockKey } from './blocks'
import { useContextMenu } from '@/composables/useContextMenu'

/**
 * Formatted text (spec 8.1, 8.2): bold, italic, strike, lists, checklist, link, code, quote and
 * @mention — exactly the allowlist the server keeps (RichText). It edits Tiptap JSON; nothing is
 * read or written as HTML here. ⌘/Ctrl+Enter submits.
 */
const props = defineProps<{
  modelValue: RichDoc | null
  people: MentionCandidate[]
  placeholder: string
  label: string
  autofocus?: boolean
  compact?: boolean
  /** M6.2 T9: the workspace (slug) this text lives in — `#` / `[[` link its tasks. Without it, no task links. */
  workspace?: string
  /** M6.6 E2: a project doc — headings, numbered lists, code blocks, quotes and embedded task cards too; no height cap. */
  page?: boolean
  /** M6.10 (Figma 157:26112): only the text — no frame, no tool row (a post edited in place). */
  bare?: boolean
  /**
   * M7.2 (c, Figma 157:26298 + 167:26654): a doc's Image and Attach buttons. Given a picked file, it
   * starts the upload and calls `inserted` with the new file's id (the node goes in at once); the
   * rest (progress, scan) is the page's file states. Without it, no buttons.
   */
  uploads?: (file: File, kind: 'image' | 'file', inserted: (id: string) => void) => void
  /**
   * M7.11 (ADR-0024): edited together — the CRDT session's Tiptap extensions (Collaboration, carets).
   * The shared doc is the content (modelValue is not read), and Yjs keeps the undo history.
   */
  collab?: Extensions
  /** M7.11: follow live changes without editing (no tool row). */
  readonly?: boolean
}>()
const emit = defineEmits<{ 'update:modelValue': [doc: RichDoc]; submit: [doc: RichDoc]; blur: [] }>()
const { t } = useI18n()
const { toast } = useToast()

const empty = (): RichDoc => ({ type: 'doc', content: [{ type: 'paragraph' }] })

/**
 * One floating list under / above the caret for a suggestion (the @ list, "Link a task"): fixed,
 * in body, never clipped (B3); the list component answers ↑ ↓ Enter through `onKeyDown`.
 */
function floatingList<I>(component: Component, extra: () => Record<string, unknown> = () => ({})) {
  return () => {
    let list: VueRenderer | null = null
    const place = (rect: (() => DOMRect | null) | null | undefined) => {
      const box = rect?.()
      const el = list?.element as HTMLElement | undefined
      if (!box || !el) return
      const size = el.getBoundingClientRect()
      const at = placeNear(box, { width: size.width, height: size.height }, { width: window.innerWidth, height: window.innerHeight }, { prefer: 'top' })
      Object.assign(el.style, { position: 'fixed', left: `${at.left}px`, top: `${at.top}px`, zIndex: 'calc(var(--vt-z-modal) + 1)' })
    }
    return {
      onStart: (props: SuggestionProps<I>) => {
        list = new VueRenderer(component, { props: { ...props, ...extra() }, editor: props.editor })
        if (list.element) document.body.appendChild(list.element)
        place(props.clientRect)
      },
      onUpdate: (props: SuggestionProps<I>) => {
        list?.updateProps({ ...props, ...extra() })
        place(props.clientRect)
      },
      onKeyDown: ({ event }: { event: KeyboardEvent }) => {
        if (event.key === 'Escape') {
          list?.element?.remove()
          return true
        }
        return (list?.ref as { onKeyDown?: (e: KeyboardEvent) => boolean } | undefined)?.onKeyDown?.(event) ?? false
      },
      onExit: () => {
        list?.element?.remove()
        list?.destroy()
        list = null
      },
    }
  }
}

// M6.2 T9: tasks of this workspace for "Link a task" — the search index, then their chips' facts
// (type, section) for this viewer. Empty: the tasks I opened lately. A failure says so in the list.
const linking_ = { loading: false }
async function taskItems(query: string): Promise<TaskRefCard[]> {
  const slug = props.workspace
  const workspaceId = slug ? workspaceIdOf(slug) : null
  if (!slug || !workspaceId) return []
  linking_.loading = true
  try {
    const ids = query.trim() === ''
      ? (await sidebarApi(slug).recent(10)).data.filter((r) => r.type === 'task').map((r) => r.id)
      : (await searchApi.search(query.trim(), workspaceId)).data.tasks.filter((x) => x.workspace.id === workspaceId).map((x) => x.id)
    if (ids.length === 0) return []
    const { data } = await fetchCards(slug, ids.slice(0, 8))
    rememberCards(workspaceId, data)
    return data.filter((c) => !c.restricted)
  } catch {
    toast({ variant: 'error', title: t('richtext.taskRef.failed') })
    return []
  } finally {
    linking_.loading = false
  }
}

const editor = new Editor({
  ...(props.collab ? {} : { content: props.modelValue ?? empty() }),
  editable: !props.readonly,
  autofocus: props.autofocus ? 'end' : false,
  editorProps: {
    attributes: { class: 'rte__area', role: 'textbox', 'aria-multiline': 'true', 'aria-label': props.label },
    // B4: ⌘/Ctrl+K in the editor is "link" — and the command palette must not see the key.
    handleKeyDown: (_view, event) => {
      if ((event.metaKey || event.ctrlKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'k') {
        event.preventDefault()
        event.stopPropagation()
        link()
        return true
      }
      return false
    },
  },
  extensions: [
    // ⌘/Ctrl+Enter sends — before anything else, the @ list included (it would take it for "pick").
    Extension.create({
      name: 'submitOnModEnter',
      priority: 1000,
      addKeyboardShortcuts: () => ({
        'Mod-Enter': () => {
          // What is in the editor now — not a draft the parent may not have caught up with yet.
          emit('submit', editor.getJSON() as RichDoc)
          return true
        },
      }),
    }),
    StarterKit.configure({
      ...(props.collab ? { undoRedo: false as const } : {}),
      heading: props.page ? { levels: [2, 3] } : false,
      horizontalRule: false,
      underline: false,
      link: { openOnClick: false, autolink: true, isAllowedUri: (url) => safeHref(url) !== null, HTMLAttributes: { rel: 'noopener noreferrer nofollow ugc', target: '_blank' } },
    }),
    TaskList,
    TaskItem.configure({ nested: true }),
    Placeholder.configure({ placeholder: props.placeholder }),
    Mention.configure({
      HTMLAttributes: { class: 'rte__mention' },
      renderText: ({ node }) => `@${node.attrs.label ?? ''}`,
      suggestion: {
        items: ({ query }) => filterPeople(props.people, query),
        render: floatingList<MentionCandidate>(MentionList),
      },
    }),
    TaskRef.configure({
      workspace: () => (props.workspace ? workspaceIdOf(props.workspace) : null),
      items: taskItems,
      render: floatingList<TaskRefCard>(TaskRefList, () => ({ loading: linking_.loading })),
      asCard: () => embedding,
      cardDone: () => (embedding = false),
    }),
    ...(props.page
      ? [
          TaskCardBlock,
          DocImageBlock,
          FileAttachmentBlock,
          SlashBlocks.configure({ label: (key: BlockKey) => t(`msgdocs.blocks.${key}`), render: floatingList<Block>(BlockList), pick: (_e, key: BlockKey) => pickBlock(key) }),
        ]
      : []),
    ...(props.collab ?? []),
  ],
  onUpdate: ({ editor: e }) => emit('update:modelValue', e.getJSON() as RichDoc),
  onBlur: () => {
    bubble.value = null
    emit('blur')
  },
  onTransaction: () => refreshState(),
  onSelectionUpdate: () => refreshState(),
})

// A new value from outside (sent, reset, someone else's description) replaces the content.
watch(() => props.modelValue, (doc) => {
  if (props.collab) return // the shared doc is the content
  if (JSON.stringify(doc ?? empty()) !== JSON.stringify(editor.getJSON())) editor.commands.setContent(doc ?? empty(), { emitUpdate: false })
})
watch(() => props.readonly, (value) => editor.setEditable(!value))
onBeforeUnmount(() => editor.destroy())

// B4 (Figma 134:15151): the inline link popover above the selection — never window.prompt.
const linking = ref<{ href: string; anchor: Box } | null>(null)
function selectionBox(): Box {
  try {
    const { from, to } = editor.state.selection
    const start = editor.view.coordsAtPos(from)
    const end = editor.view.coordsAtPos(to)
    return { top: Math.min(start.top, end.top), bottom: Math.max(start.bottom, end.bottom), left: start.left }
  } catch {
    const box = editor.view.dom.getBoundingClientRect() // no layout (tests): the editor itself
    return { top: box.top, bottom: box.bottom, left: box.left }
  }
}
function link() {
  if (editor.isActive('link')) editor.chain().focus().extendMarkRange('link').run()
  const href = (editor.getAttributes('link').href as string | undefined) ?? ''
  linking.value = { href: safeHref(href) ?? '', anchor: selectionBox() }
}
function applyLink(href: string) {
  linking.value = null
  if (!safeHref(href)) return
  if (editor.state.selection.empty && !editor.isActive('link')) {
    // Nothing selected: the address itself becomes the linked text.
    editor.chain().focus().insertContent({ type: 'text', text: href, marks: [{ type: 'link', attrs: { href } }] }).run()
  } else {
    editor.chain().focus().extendMarkRange('link').setLink({ href }).run()
  }
}
function removeLink() {
  linking.value = null
  editor.chain().focus().extendMarkRange('link').unsetLink().run()
}
function closeLink() {
  linking.value = null
  editor.commands.focus()
}
// M6.6 E2: "Embed a task" opens the same # list; the task picked goes in as a card.
let embedding = false
function embedTask() {
  embedding = true
  editor.chain().focus().insertContent('#').run()
}
const baseTools = [
  { key: 'bold', icon: 'type', run: () => editor.chain().focus().toggleBold().run() },
  { key: 'list', icon: 'list', run: () => editor.chain().focus().toggleBulletList().run() },
  { key: 'checklist', icon: 'check', run: () => editor.chain().focus().toggleTaskList().run() },
  { key: 'code', icon: 'code', run: () => editor.chain().focus().toggleCode().run() },
  { key: 'link', icon: 'link', run: link },
  { key: 'mention', icon: 'user', run: () => editor.chain().focus().insertContent('@').run() },
] as const
const tools = baseTools

// ---- M6.10 (Figma 157:26298 + dev note 3): a doc's sticky toolbar, the "/" menu and the selection bubble.
const menu = useContextMenu()
const block = ref<BlockKey>('paragraph')
const marks = shallowRef({ bold: false, italic: false, strike: false, code: false, link: false })
const bubble = ref<{ left: number; top: number } | null>(null)
function refreshState() {
  if (!props.page) return
  block.value = currentBlock(editor)
  marks.value = { bold: editor.isActive('bold'), italic: editor.isActive('italic'), strike: editor.isActive('strike'), code: editor.isActive('code'), link: editor.isActive('link') }
  // A selection shows the compact B I S code link above it.
  if (editor.state.selection.empty || !editor.isFocused || editor.isActive('codeBlock')) {
    bubble.value = null
    return
  }
  const box = selectionBox()
  bubble.value = { left: box.left, top: Math.max(8, box.top - 44) }
}
function pickBlock(key: BlockKey) {
  if (key === 'taskCard') embedTask()
  else applyBlock(editor, key)
}
function openBlocks(event: MouseEvent) {
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  menu.openAt(box.left, box.bottom + 4, BLOCKS.map((b) => ({ key: b.key, label: t(`msgdocs.blocks.${b.key}`), icon: b.icon, checked: b.key === block.value ? true : undefined })), (item) => pickBlock(item.key as BlockKey), button, { label: t('msgdocs.blocks.label') })
}
const markTools = [
  { key: 'bold', text: 'B', run: () => editor.chain().focus().toggleBold().run() },
  { key: 'italic', text: 'I', run: () => editor.chain().focus().toggleItalic().run() },
  { key: 'strike', text: 'S', run: () => editor.chain().focus().toggleStrike().run() },
] as const
const pageGroups = [
  [{ key: 'list', icon: 'list', run: () => applyBlock(editor, currentBlock(editor) === 'bullet' ? 'paragraph' : 'bullet') }, { key: 'checklist', icon: 'check', run: () => applyBlock(editor, currentBlock(editor) === 'checklist' ? 'paragraph' : 'checklist') }, { key: 'taskCard', icon: 'hash', run: embedTask }],
  [{ key: 'link', icon: 'link', run: link }],
] as const

// ---- M7.2 (c): Image and Attach (Figma 157:26298) — a file picker; each file goes in as its node. ------
const picker = ref<HTMLInputElement>()
const picking = ref<'image' | 'file'>('image')
function pickFiles(kind: 'image' | 'file'): void {
  picking.value = kind
  if (picker.value) {
    picker.value.accept = kind === 'image' ? 'image/*' : ''
    picker.value.click()
  }
}
function picked(event: Event): void {
  const input = event.target as HTMLInputElement
  const chosen = Array.from(input.files ?? [])
  input.value = ''
  const kind = picking.value
  for (const file of chosen) {
    props.uploads?.(file, kind, (id) => {
      editor.chain().focus().insertContent(kind === 'image' ? { type: 'image', attrs: { file: id, alt: '' } } : { type: 'fileAttachment', attrs: { file: id } }).run()
    })
  }
}
/** M7.2 (c): an upload that did not make it — its node goes again (rule 6: back to how it was). */
function removeFile(id: string): void {
  const { state } = editor
  let tr = state.tr
  const found: { pos: number; size: number }[] = []
  state.doc.descendants((node, pos) => {
    if ((node.type.name === 'image' || node.type.name === 'fileAttachment') && node.attrs.file === id) found.push({ pos, size: node.nodeSize })
  })
  for (const f of found.reverse()) tr = tr.delete(f.pos, f.pos + f.size)
  if (found.length) editor.view.dispatch(tr)
}

defineExpose({
  removeFile,
  focus: () => editor.commands.focus('end'),
  clear: () => editor.commands.setContent(empty(), { emitUpdate: true }),
  json: () => editor.getJSON() as RichDoc,
  /** M6.10: the composer's emoji button puts its pick at the cursor. */
  insertText: (text: string) => editor.chain().focus().insertContent(text).run(),
})
</script>

<template>
  <div class="rte" :class="{ 'rte--compact': compact, 'rte--page': page, 'rte--bare': bare, 'rte--readonly': readonly }">
    <div v-if="page" class="rte__pagebar" role="toolbar" :aria-label="t('collab.editor.tools')" data-testid="doc-toolbar">
      <button type="button" class="rte__block" aria-haspopup="menu" :title="t('msgdocs.blocks.label')" data-testid="doc-block-menu" @mousedown.prevent @click="openBlocks">
        <VtIcon name="type" :size="14" />
        <span>{{ t(`msgdocs.blocks.${block}`) }}</span>
        <VtIcon name="chevron-down" :size="12" />
      </button>
      <button v-for="tool in markTools" :key="tool.key" type="button" class="rte__tool rte__tool--text" :class="`is-${tool.key}`" :aria-pressed="marks[tool.key]" :title="t(`msgdocs.marks.${tool.key}`)" :aria-label="t(`msgdocs.marks.${tool.key}`)" @mousedown.prevent @click="tool.run()">{{ tool.text }}</button>
      <button type="button" class="rte__tool" :aria-pressed="marks.code" :title="t('collab.editor.code')" :aria-label="t('collab.editor.code')" @mousedown.prevent @click="editor.chain().focus().toggleCode().run()"><VtIcon name="code" :size="14" /></button>
      <template v-for="(group, g) in pageGroups" :key="g">
        <span class="rte__sep" aria-hidden="true" />
        <button v-for="tool in group" :key="tool.key" type="button" class="rte__tool" :aria-pressed="tool.key === 'link' ? marks.link : tool.key === 'list' ? block === 'bullet' : tool.key === 'checklist' ? block === 'checklist' : undefined" :title="t(`collab.editor.${tool.key}`)" :aria-label="t(`collab.editor.${tool.key}`)" @mousedown.prevent @click="tool.run()">
          <VtIcon :name="tool.icon" :size="14" />
        </button>
      </template>
      <template v-if="uploads">
        <button type="button" class="rte__tool" :title="t('msgdocs.docfiles.image')" :aria-label="t('msgdocs.docfiles.image')" data-testid="doc-insert-image" @mousedown.prevent @click="pickFiles('image')"><VtIcon name="image" :size="14" /></button>
        <button type="button" class="rte__tool" :title="t('msgdocs.docfiles.attach')" :aria-label="t('msgdocs.docfiles.attach')" data-testid="doc-attach-file" @mousedown.prevent @click="pickFiles('file')"><VtIcon name="paperclip" :size="14" /></button>
        <input ref="picker" type="file" multiple hidden tabindex="-1" :aria-label="t('msgdocs.docfiles.attach')" data-testid="doc-file-input" @change="picked" />
      </template>
      <template v-if="$slots['toolbar-end']">
        <span class="rte__sep" aria-hidden="true" />
        <slot name="toolbar-end" />
      </template>
    </div>
    <EditorContent :editor="editor" />
    <div v-if="!bare && !readonly" class="rte__bar">
      <div v-if="!page" class="rte__tools" role="toolbar" :aria-label="t('collab.editor.tools')">
        <button v-for="tool in tools" :key="tool.key" type="button" class="rte__tool" :title="t(`collab.editor.${tool.key}`)" :aria-label="t(`collab.editor.${tool.key}`)" @mousedown.prevent @click="tool.run()">
          <VtIcon :name="tool.icon" :size="14" />
        </button>
      </div>
      <slot name="actions" />
    </div>
    <Teleport to="body">
      <div v-if="page && bubble" class="rte__bubble menu-surface" role="toolbar" :aria-label="t('msgdocs.marks.bubble')" :style="{ left: `${bubble.left}px`, top: `${bubble.top}px` }" data-testid="doc-bubble">
        <button v-for="tool in markTools" :key="tool.key" type="button" class="rte__tool rte__tool--text" :class="`is-${tool.key}`" :aria-pressed="marks[tool.key]" :aria-label="t(`msgdocs.marks.${tool.key}`)" @mousedown.prevent @click="tool.run()">{{ tool.text }}</button>
        <button type="button" class="rte__tool" :aria-pressed="marks.code" :aria-label="t('collab.editor.code')" @mousedown.prevent @click="editor.chain().focus().toggleCode().run()"><VtIcon name="code" :size="14" /></button>
        <button type="button" class="rte__tool" :aria-pressed="marks.link" :aria-label="t('collab.editor.link')" @mousedown.prevent @click="link()"><VtIcon name="link" :size="14" /></button>
      </div>
    </Teleport>
    <LinkPopover v-if="linking" :href="linking.href" :anchor="linking.anchor" @apply="applyLink" @remove="removeLink" @close="closeLink" />
  </div>
</template>

<style scoped>
.rte {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.rte:focus-within {
  border-color: var(--vt-accent-line);
}
.rte :deep(.rte__area) {
  min-height: calc(var(--vt-space-8) * 1.5);
  max-height: calc(var(--vt-space-14) * 4);
  overflow-y: auto;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m-size) / var(--vt-type-body-m-line-height) var(--vt-font-body);
  outline: none;
}
.rte--page :deep(.rte__area) {
  min-height: calc(var(--vt-space-14) * 3);
  max-height: none;
}
.rte--page :deep(.rte__area h2),
.rte--page :deep(.rte__area h3) {
  margin: var(--vt-space-3) 0 var(--vt-space-2);
  font-family: var(--vt-font-display);
  font-weight: var(--vt-weight-medium);
}
.rte--page :deep(.rte__area h2) {
  font-size: var(--vt-type-heading-h2-size);
  line-height: var(--vt-type-heading-h2-line-height);
}
.rte--page :deep(.rte__area h3) {
  font-size: var(--vt-type-heading-h3-size);
  line-height: var(--vt-type-heading-h3-line-height);
}
.rte--page :deep(.rte__area pre) {
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  font-family: var(--vt-font-mono);
}
.rte--compact :deep(.rte__area) {
  min-height: var(--vt-space-6);
}
.rte :deep(.rte__area p) {
  margin: 0 0 var(--vt-space-1);
}
.rte :deep(.rte__area p.is-editor-empty:first-child::before) {
  content: attr(data-placeholder);
  float: left;
  height: 0;
  color: var(--vt-text-secondary);
  pointer-events: none;
}
.rte :deep(.rte__mention) {
  color: var(--vt-accent);
  font-weight: var(--vt-weight-medium);
}
.rte :deep(ul[data-type='taskList']) {
  padding-left: 0;
  list-style: none;
}
.rte :deep(ul[data-type='taskList'] li) {
  display: flex;
  gap: var(--vt-space-2);
}
.rte__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
}
.rte__tools {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
}
.rte__tool {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.rte__tool:hover,
.rte__tool:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.rte__tool[aria-pressed='true'] {
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.rte__tool--text {
  font: var(--vt-type-body-s-medium);
}
.rte__tool--text.is-italic {
  font-style: italic;
}
.rte__tool--text.is-strike {
  text-decoration: line-through;
}
/* M6.10 (Figma 157:26112): a post edited in place — just the text. */
.rte--bare {
  padding: 0;
  border: 0;
  background: transparent;
}
/* M6.10 (Figma 157:26298): the doc's toolbar stays at the top of the page while it scrolls. */
.rte__pagebar {
  position: sticky;
  top: 0;
  z-index: 1;
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
  align-items: center;
  justify-self: start;
  max-width: 100%;
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.rte__block {
  all: unset;
  display: inline-flex;
  gap: var(--vt-space-1);
  align-items: center;
  height: var(--vt-space-6);
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.rte__block:hover,
.rte__block:focus-visible {
  background: var(--vt-surface-hover);
}
.rte__sep {
  width: 1px;
  height: var(--vt-space-4);
  margin: 0 var(--vt-space-1);
  background: var(--vt-border-subtle);
}
.rte__bubble {
  position: fixed;
  z-index: calc(var(--vt-z-modal) + 1);
  display: flex;
  gap: var(--vt-space-1);
  padding: var(--vt-space-1);
}
</style>
