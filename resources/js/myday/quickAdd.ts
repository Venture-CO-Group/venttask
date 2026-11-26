import type { QuickToken } from './api'

/**
 * Text-side logic of quick add (the words themselves are the server's QuickAddParser):
 * pieces for the highlighted mirror, and Backspace right after a chip turning it into plain text.
 */
export interface Piece {
  text: string
  token?: QuickToken
}

export function pieces(text: string, tokens: QuickToken[]): Piece[] {
  const out: Piece[] = []
  let at = 0
  const chars = Array.from(text) // offsets are characters (the server counts code points)
  for (const token of [...tokens].sort((a, b) => a.start - b.start)) {
    if (token.start < at || token.end > chars.length || chars.slice(token.start, token.end).join('') !== token.text) continue
    if (token.start > at) out.push({ text: chars.slice(at, token.start).join('') })
    out.push({ text: token.text, token })
    at = token.end
  }
  if (at < chars.length) out.push({ text: chars.slice(at).join('') })
  return out
}

/** The token that ends exactly at the caret (Backspace there reverts it instead of deleting). */
export function tokenBefore(text: string, caret: number, tokens: QuickToken[]): QuickToken | null {
  const caretChars = Array.from(text.slice(0, caret)).length
  return tokens.find((t) => t.end === caretChars) ?? null
}
