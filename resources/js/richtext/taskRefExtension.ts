import { Node, mergeAttributes, type Editor, type Range } from '@tiptap/core'
import { VueNodeViewRenderer } from '@tiptap/vue-3'
import Suggestion, { type SuggestionOptions } from '@tiptap/suggestion'
import { PluginKey } from '@tiptap/pm/state'
import TaskRefNode from './TaskRefNode.vue'
import type { TaskRefCard } from './taskRefs'

/**
 * M6.2 T9: the `taskRef` node of the allowlist (App\Modules\Platform\Domain\RichText) — an inline
 * atom with the task id and its workspace, nothing else (a title would leak to readers who may not
 * see the task). `#` or `[[` opens "Link a task"; picking a row inserts the node and a space.
 */
export interface TaskRefOptions {
  /** The workspace the text lives in (links point only there). */
  workspace: () => string | null
  items: (query: string) => Promise<TaskRefCard[]>
  render: SuggestionOptions<TaskRefCard>['render']
  /** M6.6 E2: the next pick goes in as an embedded card (a block), not a chip — then resets. */
  asCard: () => boolean
  cardDone: () => void
}

export const TaskRef = Node.create<TaskRefOptions>({
  name: 'taskRef',
  group: 'inline',
  inline: true,
  atom: true,
  selectable: true,

  addOptions() {
    return { workspace: () => null, items: async () => [], render: undefined, asCard: () => false, cardDone: () => {} }
  },

  addAttributes() {
    return {
      id: { default: null, parseHTML: (el) => el.getAttribute('data-task-ref'), renderHTML: (attrs) => ({ 'data-task-ref': attrs.id }) },
      workspace: { default: null, parseHTML: (el) => el.getAttribute('data-workspace'), renderHTML: (attrs) => ({ 'data-workspace': attrs.workspace }) },
    }
  },

  // The editor's own DOM (copy and paste inside the app) — the server only ever keeps the JSON.
  parseHTML: () => [{ tag: 'span[data-task-ref]' }],
  renderHTML: ({ HTMLAttributes }) => ['span', mergeAttributes(HTMLAttributes, { class: 'tref-node' })],
  renderText: () => '#',

  addNodeView() {
    return VueNodeViewRenderer(TaskRefNode)
  },

  addProseMirrorPlugins() {
    const insert = ({ editor, range, props }: { editor: Editor; range: Range; props: TaskRefCard }) => {
      const workspace = this.options.workspace()
      if (!workspace) return
      if (this.options.asCard()) {
        this.options.cardDone()
        editor.chain().focus().insertContentAt(range, [{ type: 'taskCard', attrs: { id: props.id, workspace } }]).run()
        return
      }
      editor.chain().focus().insertContentAt(range, [{ type: 'taskRef', attrs: { id: props.id, workspace } }, { type: 'text', text: ' ' }]).run()
    }
    const allow = () => this.options.workspace() !== null
    return (['#', '[['] as const).map((char) =>
      Suggestion<TaskRefCard>({
        editor: this.editor,
        pluginKey: new PluginKey(`taskRef${char === '#' ? 'Hash' : 'Brackets'}`),
        char,
        // [[ reads a title with spaces; # stops at the first one ("#pri").
        allowSpaces: char === '[[',
        allow,
        debounce: 150,
        items: ({ query }) => this.options.items(query),
        command: insert,
        render: this.options.render,
      }),
    )
  },
})
