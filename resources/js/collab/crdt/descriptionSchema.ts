import { getSchema } from '@tiptap/core'
import type { Schema } from '@tiptap/pm/model'
import StarterKit from '@tiptap/starter-kit'
import Mention from '@tiptap/extension-mention'
import { TaskItem, TaskList } from '@tiptap/extension-list'
import { TaskRef } from '@/richtext/taskRefExtension'

/**
 * M7.11: the ProseMirror schema of the task description's editor (RichTextEditor without `page`):
 * the same nodes and marks — the server's RichText allowlist for a description. The seed of an
 * empty epoch goes through it, so a node it does not know never enters the shared doc.
 */
let schema: Schema | null = null
export function descriptionSchema(): Schema {
  schema ??= getSchema([
    StarterKit.configure({ heading: false, horizontalRule: false, underline: false, undoRedo: false }),
    TaskList,
    TaskItem.configure({ nested: true }),
    Mention,
    TaskRef,
  ])
  return schema
}
