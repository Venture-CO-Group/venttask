import { Collaboration } from '@tiptap/extension-collaboration'
import { CollaborationCaret } from '@tiptap/extension-collaboration-caret'
import type { Extensions } from '@tiptap/core'
import type { Awareness } from 'y-protocols/awareness'
import type * as Y from 'yjs'
import { FRAGMENT } from './session'

/**
 * M7.10: the Tiptap side of a CRDT session — the editor edits the Y.Doc's fragment (Collaboration)
 * and draws the others' carets from the Awareness (CollaborationCaret). The editor that uses it
 * turns its own history off (StarterKit `undoRedo: false`): Yjs keeps an undo per person. The
 * carets' look (token colours, label above, none on a phone) is M7.11's (Figma 167:26638, presence.ts).
 */
export function crdtExtensions(
  doc: Y.Doc,
  awareness?: Awareness,
  render?: (user: Record<string, unknown>) => HTMLElement,
  selectionRender?: (user: Record<string, unknown>) => Record<string, string>,
): Extensions {
  const extensions: Extensions = [Collaboration.configure({ document: doc, field: FRAGMENT })]
  if (awareness) {
    extensions.push(
      CollaborationCaret.configure({
        provider: { awareness },
        // Mine carries nothing: who I am reaches the others from Reverb's presence, not from here.
        user: {},
        ...(render ? { render } : {}),
        ...(selectionRender ? { selectionRender } : {}),
      }),
    )
  }
  return extensions
}
