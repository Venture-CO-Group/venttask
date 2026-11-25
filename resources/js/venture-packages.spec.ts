import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { tokens } from '@venture-co-group/design'
import { VtButton } from '@venture-co-group/ui'

// M0.2: the shared design packages resolve and render. Visual work belongs to M0.5.
describe('@venture-co-group packages', () => {
  it('exposes the design tokens', () => {
    expect(tokens.color.bg.base).toMatch(/^#[0-9a-f]{6}$/i)
  })

  it('renders a @venture-co-group/ui component', () => {
    const wrapper = mount(VtButton, { slots: { default: 'OK' } })
    expect(wrapper.text()).toContain('OK')
  })
})
