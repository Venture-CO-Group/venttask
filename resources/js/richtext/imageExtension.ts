import { Node, mergeAttributes } from '@tiptap/core'
import { VueNodeViewRenderer } from '@tiptap/vue-3'
import DocImageNode from './DocImageNode.vue'
import FileAttachmentNode from './FileAttachmentNode.vue'

/**
 * M7.2 (c): the `image` and `fileAttachment` nodes of the project-doc allowlist (RichText, page mode)
 * — block atoms that carry the file's ULID only (an image also its alt text, at most 200
 * characters). Never a URL: the node view asks the page's file states and, for a clean image, a
 * short-lived preview URL (Figma 167:26654 dev note 3). Nothing is parsed from pasted HTML.
 */
export { ALT_MAX } from './docFiles'

export const DocImageBlock = Node.create({
  name: 'image',
  group: 'block',
  atom: true,
  selectable: true,
  draggable: true,

  addAttributes() {
    return {
      file: { default: null, rendered: false },
      alt: { default: '', rendered: false },
    }
  },

  parseHTML: () => [],
  renderHTML: ({ HTMLAttributes }) => ['div', mergeAttributes(HTMLAttributes, { class: 'dimg-node' })],
  renderText: () => '',

  addNodeView() {
    return VueNodeViewRenderer(DocImageNode)
  },
})

export const FileAttachmentBlock = Node.create({
  name: 'fileAttachment',
  group: 'block',
  atom: true,
  selectable: true,
  draggable: true,

  addAttributes() {
    return {
      file: { default: null, rendered: false },
    }
  },

  parseHTML: () => [],
  renderHTML: ({ HTMLAttributes }) => ['div', mergeAttributes(HTMLAttributes, { class: 'dchip-node' })],
  renderText: () => '',

  addNodeView() {
    return VueNodeViewRenderer(FileAttachmentNode)
  },
})
