import type { Editor, Range } from '@tiptap/core'
import { Extension } from '@tiptap/core'
import Suggestion, { type SuggestionOptions } from '@tiptap/suggestion'
import { PluginKey } from '@tiptap/pm/state'
import type { VtIconName } from '@venture-co-group/ui'

/**
 * M6.10 (Figma 157:26298 + dev note 3): a doc's block types — the toolbar's "Heading 2 ▾" menu and
 * the "/" menu on an empty line offer the same list. Only nodes of the allowlist (RichText, page).
 */
export type BlockKey = 'paragraph' | 'heading2' | 'heading3' | 'bullet' | 'ordered' | 'checklist' | 'codeBlock' | 'quote' | 'taskCard'

export interface Block {
  key: BlockKey
  icon: VtIconName
}

export const BLOCKS: readonly Block[] = [
  { key: 'paragraph', icon: 'type' },
  { key: 'heading2', icon: 'type' },
  { key: 'heading3', icon: 'type' },
  { key: 'bullet', icon: 'list' },
  { key: 'ordered', icon: 'list' },
  { key: 'checklist', icon: 'check' },
  { key: 'codeBlock', icon: 'code' },
  { key: 'quote', icon: 'message' },
  { key: 'taskCard', icon: 'layout' },
]

/** The block the cursor is in (what the toolbar's menu button says). */
export function currentBlock(editor: Editor): BlockKey {
  if (editor.isActive('heading', { level: 2 })) return 'heading2'
  if (editor.isActive('heading', { level: 3 })) return 'heading3'
  if (editor.isActive('taskList')) return 'checklist'
  if (editor.isActive('orderedList')) return 'ordered'
  if (editor.isActive('bulletList')) return 'bullet'
  if (editor.isActive('codeBlock')) return 'codeBlock'
  if (editor.isActive('blockquote')) return 'quote'
  return 'paragraph'
}

/** Turns the current block into `key` (`taskCard` is the caller's: it opens the task list). */
export function applyBlock(editor: Editor, key: BlockKey): void {
  const chain = editor.chain().focus()
  // Out of any list first, so a list item never nests inside another kind of list.
  if (key !== currentBlock(editor)) {
    if (editor.isActive('taskList')) chain.toggleTaskList()
    else if (editor.isActive('orderedList')) chain.toggleOrderedList()
    else if (editor.isActive('bulletList')) chain.toggleBulletList()
  }
  if (key === 'paragraph') chain.setParagraph().run()
  else if (key === 'heading2') chain.setHeading({ level: 2 }).run()
  else if (key === 'heading3') chain.setHeading({ level: 3 }).run()
  else if (key === 'bullet') chain.setParagraph().toggleBulletList().run()
  else if (key === 'ordered') chain.setParagraph().toggleOrderedList().run()
  else if (key === 'checklist') chain.setParagraph().toggleTaskList().run()
  else if (key === 'codeBlock') chain.setCodeBlock().run()
  else if (key === 'quote') chain.setParagraph().setBlockquote().run()
  else chain.run()
}

export interface SlashOptions {
  label: (key: BlockKey) => string
  render: SuggestionOptions<Block>['render']
  pick: (editor: Editor, key: BlockKey) => void
}

/** "/" at the start of an empty line opens the block list; typing filters it (in the reader's language). */
export const SlashBlocks = Extension.create<SlashOptions>({
  name: 'slashBlocks',
  addOptions() {
    return { label: (key) => key, render: undefined, pick: () => {} }
  },
  addProseMirrorPlugins() {
    return [
      Suggestion<Block>({
        editor: this.editor,
        pluginKey: new PluginKey('slashBlocks'),
        char: '/',
        startOfLine: true,
        // Only on an otherwise empty line: "/" inside a sentence stays a slash.
        allow: ({ state, range }) => state.doc.resolve(range.from).parent.textContent === state.doc.textBetween(range.from, range.to),
        items: ({ query }) => {
          const q = query.trim().toLocaleLowerCase()
          return BLOCKS.filter((b) => q === '' || this.options.label(b.key).toLocaleLowerCase().includes(q))
        },
        command: ({ editor, range, props }: { editor: Editor; range: Range; props: Block }) => {
          editor.chain().focus().deleteRange(range).run()
          this.options.pick(editor, props.key)
        },
        render: this.options.render,
      }),
    ]
  },
})
