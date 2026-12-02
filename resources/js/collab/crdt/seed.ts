import type * as Y from 'yjs'
import { prosemirrorJSONToYXmlFragment } from '@tiptap/y-tiptap'
import type { Schema } from '@tiptap/pm/model'
import { FRAGMENT } from './session'
import type { CrdtState } from './transport'

/**
 * Fills an empty epoch's doc from the canonical description (through the editor's ProseMirror
 * schema, which drops any node or attribute it does not know). Only one editor's seed enters the
 * log: the session appends it with if_empty, and a second editor that raced it loads the winner's.
 */
export function seedFromJson(schema: Schema): (doc: Y.Doc, canonical: CrdtState['canonical']) => void {
  return (doc, canonical) => {
    const json = canonical?.description
    if (!json) return
    prosemirrorJSONToYXmlFragment(schema, json, doc.getXmlFragment(FRAGMENT))
  }
}
