import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import { setWorkspaces } from './taskRefs'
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

  it('draws a doc heading and an embedded task card (M6.6 E2); a card into another workspace is restricted', () => {
    setWorkspaces([{ id: 'W1', slug: 'alpha' }])
    const w = mount(RichTextView, {
      props: { doc: doc({ type: 'heading', attrs: { level: 2 }, content: [{ type: 'text', text: 'Headlines' }] }, { type: 'taskCard', attrs: { id: 'T1', workspace: 'W9' } }) },
      global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
    })
    expect(w.find('h3.rt__h--2').text()).toBe('Headlines')
    expect(w.find('[data-testid="task-card"]').attributes('data-state')).toBe('restricted')
  })
})
