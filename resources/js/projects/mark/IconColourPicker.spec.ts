import { afterEach, beforeAll, describe, expect, it } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import IconColourPicker from './IconColourPicker.vue'
import ProjectMark from './ProjectMark.vue'
import { PICKER_EMOJI, PICKER_GLYPHS, PROJECT_COLORS } from './picker'

/* M6.10 — the icon & colour picker (Figma 152:25740 + dev note 2 of 152:25876). */
enableAutoUnmount(afterEach)
beforeAll(() => loadNamespace('iconpicker'))
async function render(props: { icon?: string | null; color?: string | null } = {}, locale = 'en') {
  const w = mount(IconColourPicker, { props, global: { provide: { [I18N_KEY as symbol]: createI18n(locale) } } })
  await flushPromises() // its messages (lang/*/iconpicker.json) load with it
  return w
}

describe('icon & colour picker', () => {
  it('has the Emoji and Icons tabs, None, and the ten colour tokens — the current one checked with the ring', async () => {
    const w = await render({ icon: '🚀', color: 'studio' })
    expect(w.findAll('[role="tab"]').map((x) => x.text())).toEqual(['Emoji', 'Icons'])
    expect(w.get('[data-testid="icp-tab-emoji"]').attributes('aria-selected')).toBe('true')
    expect(w.get('[data-testid="icp-emoji-rocket"]').attributes('aria-pressed')).toBe('true')
    expect(w.findAll('[data-testid^="icp-emoji-"]')).toHaveLength(PICKER_EMOJI.length)
    expect(w.findAll('[role="radio"]').map((x) => x.attributes('data-testid')?.replace('icp-colour-', ''))).toEqual([...PROJECT_COLORS])
    expect(w.get('[data-testid="icp-colour-studio"]').attributes('aria-checked')).toBe('true')
    expect(w.get('[data-testid="icp-colour-studio"]').attributes('style')).toContain('var(--vt-app-studio)')
  })

  it('emits each choice at once: an emoji, a glyph, None, a colour', async () => {
    const w = await render({ icon: null, color: null })
    expect(w.get('[data-testid="icp-colour-task"]').attributes('aria-checked')).toBe('true') // no colour = ventTask yellow
    await w.get('[data-testid="icp-emoji-trophy"]').trigger('click')
    await w.get('[data-testid="icp-tab-icons"]').trigger('click')
    expect(w.findAll('[data-testid^="icp-glyph-"]')).toHaveLength(PICKER_GLYPHS.length)
    await w.get('[data-testid="icp-glyph-briefcase"]').trigger('click')
    await w.get('[data-testid="icp-colour-pay"]').trigger('click')
    expect(w.emitted('update:icon')).toEqual([['🏆'], ['briefcase']])
    expect(w.emitted('update:color')).toEqual([['pay']])
    await w.setProps({ icon: 'briefcase' })
    await w.get('[data-testid="icp-none"]').trigger('click')
    expect(w.emitted('update:icon')!.at(-1)).toEqual([null])
  })

  it('opens on the Icons tab for a glyph, and moves the colour with the arrow keys', async () => {
    const w = await render({ icon: 'target', color: 'task' })
    expect(w.get('[data-testid="icp-tab-icons"]').attributes('aria-selected')).toBe('true')
    await w.get('[data-testid="icp-colour-task"]').trigger('keydown', { key: 'ArrowRight' })
    expect(w.emitted('update:color')).toEqual([['pay']])
  })

  it.each([
    ['en', 'launch', 'rocket'],
    ['hu', 'rakéta', 'rocket'],
    ['hu', 'szamla', 'receipt'],
    ['de', 'Rechnung', 'receipt'],
    ['ru', 'ракета', 'rocket'],
    ['es', 'cohete', 'rocket'],
  ])('searches the emoji by their words in the person\'s language (%s: %s)', async (locale, query, id) => {
    const w = await render({}, locale)
    await w.get('[data-testid="icp-search"]').setValue(query)
    expect(w.findAll('[data-testid^="icp-emoji-"]').map((x) => x.attributes('data-testid'))).toContain(`icp-emoji-${id}`)
    expect(w.findAll('[data-testid^="icp-emoji-"]').length).toBeLessThan(PICKER_EMOJI.length)
  })

  it('says so when no emoji matches', async () => {
    const w = await render()
    await w.get('[data-testid="icp-search"]').setValue('zzzz')
    expect(w.get('[role="status"]').text()).toBe('No emoji found')
  })
})

describe('project mark', () => {
  it('draws the emoji, the glyph in the project colour, or the colour dot', () => {
    const emoji = mount(ProjectMark, { props: { icon: '🚀', color: 'pay' } })
    expect(emoji.attributes('data-mark')).toBe('emoji')
    const glyph = mount(ProjectMark, { props: { icon: 'target', color: 'pay' } })
    expect(glyph.attributes('data-mark')).toBe('glyph')
    expect(glyph.attributes('style')).toContain('var(--vt-app-pay)')
    const dot = mount(ProjectMark, { props: { icon: null, color: 'unknown' } })
    expect(dot.attributes('data-mark')).toBe('dot')
    expect(dot.attributes('style')).toContain('var(--vt-app-task)')
  })
})
