import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import RichTextView from './RichTextView.vue'
import type { RichNode } from './types'

const doc = (...content: RichNode[]): RichNode => ({ type: 'doc', content })

describe('RichTextView (allowlisted Tiptap JSON, never HTML)', () => {
  it('draws the allowed nodes and marks', () => {
    const w = mount(RichTextView, {
      props: {
        doc: doc(
          { type: 'paragraph', content: [{ type: 'text', text: 'Ship ' }, { type: 'text', text: 'today', marks: [{ type: 'bold' }] }, { type: 'mention', attrs: { id: 's1', label: 'Anna' } }] },
          { type: 'taskList', content: [{ type: 'taskItem', attrs: { checked: true }, content: [{ type: 'paragraph', content: [{ type: 'text', text: 'copy' }] }] }] },
        ),
      },
    })
    expect(w.find('strong').text()).toBe('today')
    expect(w.find('.rt__mention').text()).toBe('@Anna')
    expect(w.find('.rt__task').attributes('data-checked')).toBe('true')
  })

  it('never turns text into markup, and draws no link that is not http(s) or mailto', () => {
    const w = mount(RichTextView, {
      props: {
        doc: doc({ type: 'paragraph', content: [
          { type: 'text', text: '<img src=x onerror=alert(1)>' },
          { type: 'text', text: 'bad', marks: [{ type: 'link', attrs: { href: 'javascript:alert(1)' } }] },
          { type: 'text', text: 'good', marks: [{ type: 'link', attrs: { href: 'https://ventureco.app' } }] },
        ] }),
      },
    })
    expect(w.find('img').exists()).toBe(false)
    expect(w.text()).toContain('<img src=x onerror=alert(1)>')
    expect(w.findAll('a').map((a) => a.attributes('href'))).toEqual(['https://ventureco.app'])
    expect(w.find('a').attributes('rel')).toContain('noopener')
  })

  it('leaves out a node it does not know', () => {
    const w = mount(RichTextView, { props: { doc: doc({ type: 'html' as never, text: '<b>x</b>' }, { type: 'paragraph', content: [{ type: 'text', text: 'kept' }] }) } })
    expect(w.text()).toBe('kept')
  })
})
