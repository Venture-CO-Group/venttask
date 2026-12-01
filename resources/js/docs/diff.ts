import type { RichNode } from '@/richtext/types'

/**
 * M6.10 (Figma 157:26481 + dev note 4): the compare view is a side-by-side, line-level diff — a
 * page becomes lines (a paragraph, a heading, each list item, each line of a code block), then the
 * longest common subsequence decides what is kept, removed (left) and added (right).
 */
export interface DiffLine {
  text: string
  kind: 'same' | 'removed' | 'added'
}

function inline(node: RichNode): string {
  if (node.type === 'text') return node.text ?? ''
  if (node.type === 'mention') return `@${node.attrs?.label ?? ''}`
  if (node.type === 'taskRef') return '#'
  if (node.type === 'hardBreak') return ' '
  return (node.content ?? []).map(inline).join('')
}

/** One page as lines of text, in reading order; empty lines are left out. */
export function linesOf(doc: RichNode | null | undefined): string[] {
  const out: string[] = []
  const walk = (node: RichNode, prefix = ''): void => {
    switch (node.type) {
      case 'paragraph':
      case 'heading':
        out.push(prefix + inline(node))
        return
      case 'codeBlock':
        for (const line of inline(node).split('\n')) out.push(prefix + line)
        return
      case 'taskCard':
        out.push(`${prefix}#`)
        return
      case 'listItem':
      case 'taskItem': {
        const [first, ...rest] = node.content ?? []
        const mark = node.type === 'taskItem' ? (node.attrs?.checked ? '☑ ' : '☐ ') : '• '
        if (first) out.push(prefix + mark + inline(first))
        for (const child of rest) walk(child, `${prefix}  `)
        return
      }
      default:
        for (const child of node.content ?? []) walk(child, prefix)
    }
  }
  if (doc) walk(doc)
  return out.filter((line) => line.trim() !== '')
}

/** Left: the older lines (removed marked); right: the newer lines (added marked). */
export function lineDiff(before: string[], after: string[]): { left: DiffLine[]; right: DiffLine[] } {
  const n = before.length
  const m = after.length
  const lcs: number[][] = Array.from({ length: n + 1 }, () => new Array<number>(m + 1).fill(0))
  for (let i = n - 1; i >= 0; i--) {
    for (let j = m - 1; j >= 0; j--) {
      lcs[i]![j] = before[i] === after[j] ? lcs[i + 1]![j + 1]! + 1 : Math.max(lcs[i + 1]![j]!, lcs[i]![j + 1]!)
    }
  }
  const left: DiffLine[] = []
  const right: DiffLine[] = []
  let i = 0
  let j = 0
  while (i < n && j < m) {
    if (before[i] === after[j]) {
      left.push({ text: before[i]!, kind: 'same' })
      right.push({ text: after[j]!, kind: 'same' })
      i++
      j++
    } else if (lcs[i + 1]![j]! >= lcs[i]![j + 1]!) {
      left.push({ text: before[i++]!, kind: 'removed' })
    } else {
      right.push({ text: after[j++]!, kind: 'added' })
    }
  }
  while (i < n) left.push({ text: before[i++]!, kind: 'removed' })
  while (j < m) right.push({ text: after[j++]!, kind: 'added' })
  return { left, right }
}
