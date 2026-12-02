/**
 * Allowlisted Tiptap JSON (App\Modules\Platform\Domain\RichText): the only nodes and marks the
 * server keeps, so the only ones the client draws. `heading` and `taskCard` only in project docs (M6.6 E2);
 * `image` and `fileAttachment` too (M7.2 c).
 */
export interface RichMark {
  type: 'bold' | 'italic' | 'strike' | 'code' | 'link'
  attrs?: { href?: string }
}

export interface RichNode {
  type: 'doc' | 'paragraph' | 'text' | 'hardBreak' | 'bulletList' | 'orderedList' | 'listItem' | 'taskList' | 'taskItem' | 'codeBlock' | 'blockquote' | 'mention' | 'taskRef' | 'heading' | 'taskCard' | 'image' | 'fileAttachment'
  text?: string
  marks?: RichMark[]
  /** M7.2 (c): `file` (a ULID) and an image's `alt` — never a URL. */
  attrs?: { start?: number; checked?: boolean; id?: string; label?: string; workspace?: string; level?: number; file?: string; alt?: string }
  content?: RichNode[]
}

export interface RichDoc extends RichNode {
  type: 'doc'
}

/** A link is drawn only for web and mail addresses — the same rule as the server. */
export const safeHref = (href: unknown): string | null =>
  typeof href === 'string' && /^(https?:\/\/|mailto:)[^\s<>"\u0000-\u001f]+$/i.test(href) ? href : null

/** Whether a document says anything at all (words, a mention or a task link). */
export function hasContent(node: RichNode | null | undefined): boolean {
  if (!node) return false
  if (node.type === 'mention' || node.type === 'taskRef' || node.type === 'taskCard' || node.type === 'image' || node.type === 'fileAttachment') return true
  if (node.type === 'text') return (node.text ?? '').trim() !== ''
  return (node.content ?? []).some(hasContent)
}

/** M6.0 B3: the @ list filters by name and e-mail, case- and accent-insensitively. */
export function filterPeople<T extends { label: string; email?: string }>(people: T[], query: string): T[] {
  const fold = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase()
  const q = fold(query.trim())
  return q === '' ? people : people.filter((p) => fold(p.label).includes(q) || fold(p.email ?? '').includes(q))
}
