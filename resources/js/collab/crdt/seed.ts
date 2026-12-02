import * as Y from 'yjs'
import { prosemirrorJSONToYXmlFragment } from '@tiptap/y-tiptap'
import type { Schema } from '@tiptap/pm/model'
import { FRAGMENT } from './session'
import type { CrdtState } from './transport'

/**
 * Fills an empty epoch from the canonical description. Built in a scratch doc with the fixed
 * client id 0, so every client that seeds the same canonical JSON makes byte-identical structs:
 * two editors opening an untouched description at once merge into one copy, never two.
 * (A real client never has id 0: Yjs draws a random 32-bit id, and Y.Doc refuses none of them.)
 */
export function seedFromJson(schema: Schema): (doc: Y.Doc, canonical: CrdtState['canonical']) => void {
  return (doc, canonical) => {
    const json = canonical?.description
    if (!json) return
    const scratch = new Y.Doc()
    scratch.clientID = 0
    prosemirrorJSONToYXmlFragment(schema, json, scratch.getXmlFragment(FRAGMENT))
    Y.applyUpdate(doc, Y.encodeStateAsUpdate(scratch))
    scratch.destroy()
  }
}
