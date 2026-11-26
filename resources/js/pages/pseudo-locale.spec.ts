import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, type Component } from 'vue'
import { I18N_KEY, createI18n } from '../i18n'
vi.mock('@inertiajs/vue3', async (original) => ({
  ...(await original<typeof import('@inertiajs/vue3')>()),
  // <Head> needs a running Inertia app; the title is checked separately as a t() call.
  Head: defineComponent({ render: () => null }),
}))

import MyDay from './MyDay.vue'
import WorkspaceHome from './Workspace/Home.vue'
import WorkspaceCreate from './Workspace/Create.vue'

/**
 * Pseudo-localisation crawl at component level: with ?locale=xx every visible string must come
 * out pseudo-localised. A string that is not wrapped in ⟦…⟧ did not come from a message key.
 * (The browser crawl with Playwright needs a signed-in session — blocked by HUMAN-QUEUE H2.)
 */
const pages: [string, Component, Record<string, unknown>][] = [
  ['MyDay', MyDay, { name: 'Ada', done: 2, total: 5 }],
  ['Workspace/Home', WorkspaceHome, { workspace: { id: '01J', slug: 'alpha', name: 'Alpha', role: 'owner' } }],
  ['Workspace/Create', WorkspaceCreate, {}],
]

const userContent = ['Ada', 'Alpha']

function visibleStrings(root: Element): string[] {
  const strings: string[] = []
  const walker = root.ownerDocument.createTreeWalker(root, 4 /* NodeFilter.SHOW_TEXT */)
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const text = node.textContent?.trim() ?? ''
    if (/\p{L}/u.test(text)) strings.push(text)
  }
  for (const el of root.querySelectorAll('[placeholder],[title],[aria-label],[alt]')) {
    for (const attr of ['placeholder', 'title', 'aria-label', 'alt']) {
      const value = el.getAttribute(attr)
      if (value && /\p{L}/u.test(value)) strings.push(value)
    }
  }
  return strings
}

describe('pseudo-localisation (?locale=xx)', () => {
  it.each(pages)('%s shows only pseudo-localised text', (_name, page, props) => {
    const wrapper = mount(page, {
      props,
      global: {
        provide: { [I18N_KEY as symbol]: createI18n('xx') },
      },
      attachTo: document.body,
    })

    const offenders = visibleStrings(wrapper.element.parentElement ?? wrapper.element)
      .map((s) => userContent.reduce((acc, c) => acc.replaceAll(c, ''), s).trim())
      .filter((s) => /\p{L}/u.test(s) && !(s.includes('⟦') && s.includes('⟧')))

    expect(offenders).toEqual([])
    wrapper.unmount()
  })

  it('needs a real page to fail on: a literal string is reported', () => {
    const Literal = defineComponent({ render: () => h('p', 'Hard-coded') })
    const wrapper = mount(Literal, { attachTo: document.body })
    expect(visibleStrings(wrapper.element.parentElement ?? wrapper.element)).toContain('Hard-coded')
    wrapper.unmount()
  })
})
