import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import RichTextEditor from './RichTextEditor.vue'
import type { RichDoc } from './types'

const doc = (text: string, marks?: unknown[]): RichDoc => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text, ...(marks ? { marks } : {}) }] }] }) as RichDoc

function render(modelValue: RichDoc | null = doc('Please read the brief')) {
  return mount(RichTextEditor, {
    attachTo: document.body,
    props: { modelValue, people: [{ id: 'a', label: 'Anna Kovács' }], placeholder: 'Write', label: 'Comment' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}
const popover = () => document.querySelector<HTMLElement>('[data-testid="link-popover"]')
const lastDoc = (w: ReturnType<typeof render>) => w.emitted<[RichDoc]>('update:modelValue')?.at(-1)?.[0]

// jsdom has no layout: ProseMirror asks ranges and text nodes for rectangles.
const noRects = () => Object.assign([], { item: () => null }) as unknown as DOMRectList
const rect = () => new DOMRect(0, 0, 0, 0)
for (const proto of [Range.prototype, Text.prototype, Element.prototype] as unknown as Record<string, unknown>[]) {
  proto.getClientRects ??= noRects
  proto.getBoundingClientRect ??= rect
}

enableAutoUnmount(afterEach)
afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

describe('RichTextEditor links (B4)', () => {
  it('opens the inline popover from the link button — never window.prompt — and links the selection', async () => {
    const prompt = vi.spyOn(window, 'prompt')
    const w = render()
    await w.get('button[aria-label="Link"]').trigger('click')
    await nextTick()
    expect(prompt).not.toHaveBeenCalled()
    expect(popover()).not.toBeNull()
    const input = popover()!.querySelector('input')!
    input.value = 'https://ventureco.group/brief'
    input.dispatchEvent(new Event('input'))
    await nextTick()
    popover()!.querySelector<HTMLButtonElement>('[data-testid="link-apply"]')!.click()
    await flushPromises()
    expect(popover()).toBeNull()
    expect(JSON.stringify(lastDoc(w))).toContain('"href":"https://ventureco.group/brief"')
  })

  it('opens it with ⌘K inside the editor, and the command palette does not see the key', async () => {
    const w = render()
    await nextTick()
    const outside = vi.fn()
    document.addEventListener('keydown', outside)
    const area = w.get('.rte__area').element as HTMLElement
    area.focus()
    area.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', code: 'KeyK', metaKey: true, ctrlKey: true, bubbles: true, cancelable: true }))
    await nextTick()
    expect(popover()).not.toBeNull()
    expect(outside).not.toHaveBeenCalled()
    document.removeEventListener('keydown', outside)
  })

  it('edits an existing link: prefilled, Remove link unwraps it', async () => {
    const w = render(doc('the brief', [{ type: 'link', attrs: { href: 'https://a.example' } }]))
    await nextTick()
    ;(w.get('.rte__area').element as HTMLElement).focus()
    await w.get('button[aria-label="Link"]').trigger('click')
    await nextTick()
    expect(popover()!.querySelector('input')!.value).toBe('https://a.example')
    popover()!.querySelector<HTMLButtonElement>('[data-testid="link-remove"]')!.click()
    await flushPromises()
    expect(JSON.stringify(lastDoc(w))).not.toContain('link')
  })
})
