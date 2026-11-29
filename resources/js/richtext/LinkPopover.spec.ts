import { afterEach, describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { DOMWrapper, enableAutoUnmount, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import LinkPopover from './LinkPopover.vue'

const anchor = { top: 400, bottom: 420, left: 100 }

function render(props: Record<string, unknown> = {}, locale = 'en') {
  return mount(LinkPopover, {
    attachTo: document.body,
    props: { href: '', anchor, ...props },
    global: { provide: { [I18N_KEY as symbol]: createI18n(locale) } },
  })
}
const panel = () => new DOMWrapper(document.querySelector('[data-testid="link-popover"]') as HTMLElement)

enableAutoUnmount(afterEach)
afterEach(() => (document.body.innerHTML = ''))

describe('LinkPopover (B4, Figma 134:15151)', () => {
  it('is teleported to body, opens empty with focus in the field, Apply disabled', async () => {
    render()
    await nextTick()
    expect(panel().element.parentElement).toBe(document.body)
    const input = panel().get('input')
    expect(document.activeElement).toBe(input.element)
    expect((input.element as HTMLInputElement).value).toBe('')
    expect(panel().get('[data-testid="link-apply"]').attributes('disabled')).toBeDefined()
    expect(panel().find('[data-testid="link-remove"]').exists()).toBe(false)
  })

  it('prefills an existing link and offers Remove link', async () => {
    const w = render({ href: 'https://ventureco.group/brief' })
    await nextTick()
    expect((panel().get('input').element as HTMLInputElement).value).toBe('https://ventureco.group/brief')
    await panel().get('[data-testid="link-remove"]').trigger('click')
    expect(w.emitted('remove')).toHaveLength(1)
  })

  it('accepts only http(s) and mailto: anything else is an inline error and Apply stays off', async () => {
    const w = render()
    const input = panel().get('input')
    await input.setValue('javascript:alert(1)')
    expect(panel().get('[role="alert"]').text()).toBe('Use a web address (https://…) or mailto:')
    expect(panel().get('[data-testid="link-apply"]').attributes('disabled')).toBeDefined()
    await input.trigger('keydown', { key: 'Enter' })
    expect(w.emitted('apply')).toBeUndefined()

    await input.setValue('mailto:anna@example.com')
    expect(panel().find('[role="alert"]').exists()).toBe(false)
    await input.trigger('keydown', { key: 'Enter' })
    expect(w.emitted('apply')?.[0]).toEqual(['mailto:anna@example.com'])
  })

  it('applies with the button', async () => {
    const w = render()
    await panel().get('input').setValue('https://example.com')
    await panel().get('[data-testid="link-apply"]').trigger('click')
    expect(w.emitted('apply')?.[0]).toEqual(['https://example.com'])
  })

  it('closes without a change on Esc and on an outside click', async () => {
    const w = render({ href: 'https://a.example' })
    await panel().get('input').trigger('keydown', { key: 'Escape' })
    expect(w.emitted('close')).toHaveLength(1)
    document.body.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true }))
    expect(w.emitted('close')).toHaveLength(2)
    expect(w.emitted('apply')).toBeUndefined()
    expect(w.emitted('remove')).toBeUndefined()
  })

  it('speaks Russian', async () => {
    render({}, 'ru')
    expect(panel().get('[data-testid="link-apply"]').text()).toBe('Применить')
  })
})
