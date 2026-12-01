import { describe, expect, it } from 'vitest'
import { lineDiff, linesOf } from './diff'
import type { RichDoc } from '@/richtext/types'

const doc = (...lines: string[]): RichDoc => ({ type: 'doc', content: lines.map((text) => ({ type: 'paragraph', content: [{ type: 'text', text }] })) })

describe('compare view diff (Figma 157:26481)', () => {
  it('turns a page into lines — headings, list items, checklist items and code lines', () => {
    const page: RichDoc = {
      type: 'doc',
      content: [
        { type: 'heading', attrs: { level: 2 }, content: [{ type: 'text', text: 'Plan' }] },
        { type: 'bulletList', content: [{ type: 'listItem', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Hero' }] }] }] },
        { type: 'taskList', content: [{ type: 'taskItem', attrs: { checked: true }, content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Copy' }] }] }] },
        { type: 'codeBlock', content: [{ type: 'text', text: 'a\nb' }] },
        { type: 'paragraph' },
      ],
    }
    expect(linesOf(page)).toEqual(['Plan', '• Hero', '☑ Copy', 'a', 'b'])
  })

  it('marks removed lines on the left and added lines on the right, keeping the common ones', () => {
    const { left, right } = lineDiff(linesOf(doc('Week 1: hero, pricing and about.', 'Week 2: blog template.')), linesOf(doc('Week 1: hero + pricing.', 'Week 2: blog template.')))
    expect(left).toEqual([{ text: 'Week 1: hero, pricing and about.', kind: 'removed' }, { text: 'Week 2: blog template.', kind: 'same' }])
    expect(right).toEqual([{ text: 'Week 1: hero + pricing.', kind: 'added' }, { text: 'Week 2: blog template.', kind: 'same' }])
  })

  it('handles an empty side', () => {
    expect(lineDiff([], ['x'])).toEqual({ left: [], right: [{ text: 'x', kind: 'added' }] })
    expect(lineDiff(['x'], [])).toEqual({ left: [{ text: 'x', kind: 'removed' }], right: [] })
  })
})
