import { Node, mergeAttributes } from '@tiptap/core'
import { VueNodeViewRenderer } from '@tiptap/vue-3'
import TaskCardNode from './TaskCardNode.vue'

/**
 * M6.6 E2: the `taskCard` node of the project-doc allowlist (RichText, page mode) — a block atom with
 * the task id and its workspace only, drawn as the live card. It comes in through "Embed a task"
 * (the `#` list, inserted as a card) or by turning a selected task chip into a card.
 */
export const TaskCardBlock = Node.create({
  name: 'taskCard',
  group: 'block',
  atom: true,
  selectable: true,
  draggable: true,

  addAttributes() {
    return {
      id: { default: null, parseHTML: (el) => el.getAttribute('data-task-card'), renderHTML: (attrs) => ({ 'data-task-card': attrs.id }) },
      workspace: { default: null, parseHTML: (el) => el.getAttribute('data-workspace'), renderHTML: (attrs) => ({ 'data-workspace': attrs.workspace }) },
    }
  },

  parseHTML: () => [{ tag: 'div[data-task-card]' }],
  renderHTML: ({ HTMLAttributes }) => ['div', mergeAttributes(HTMLAttributes, { class: 'tcard-node' })],
  renderText: () => '#',

  addNodeView() {
    return VueNodeViewRenderer(TaskCardNode)
  },
})
