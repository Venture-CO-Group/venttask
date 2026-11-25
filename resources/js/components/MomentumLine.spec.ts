import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import MomentumLine from './MomentumLine.vue'
import { createI18n, I18N_KEY } from '@/i18n'

const render = (done: number, total: number, locale = 'en') =>
  mount(MomentumLine, {
    props: { done, total },
    global: { provide: { [I18N_KEY as symbol]: createI18n(locale) } },
  })

describe('MomentumLine', () => {
  it('scales the done segment to the ratio', () => {
    expect(render(3, 8).get('[data-testid="momentum-done"]').attributes('style')).toContain('scaleX(0.375)')
  })

  it('renders an empty line when there are no tasks', () => {
    expect(render(0, 0).get('[data-testid="momentum-done"]').attributes('style')).toContain('scaleX(0)')
  })

  it('announces progress in the user language', () => {
    expect(render(3, 8, 'en').attributes('aria-label')).toBe('3 of 8 tasks done')
    expect(render(3, 8, 'hu').attributes('aria-label')).toBe('8 feladatból 3 kész')
    expect(render(3, 8, 'ru').attributes('aria-label')).toBe('Выполнено 3 из 8')
  })
})
