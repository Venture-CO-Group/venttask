import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import MentionList from './MentionList.vue'
import { filterPeople } from './types'

const people = [
  { id: 'tv', label: 'Tamás Vezér' },
  { id: 'ak', label: 'Anna Kovács', email: 'anna@ventureco.group' },
  { id: 'mr', label: 'Márk Rácz', guest: true },
]

function render(command = vi.fn()) {
  return mount(MentionList, { props: { items: people, command }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })
}

describe('MentionList (B3, Figma 134:15151)', () => {
  it('looks like every menu: the menu surface, the overline header, menu rows', () => {
    const w = render()
    expect(w.classes()).toContain('menu-surface')
    expect(w.get('.mentions__head').text()).toBe('People in this workspace')
    expect(w.findAll('[role="option"]')).toHaveLength(3)
  })

  it('marks guests', () => {
    const rows = render().findAll('[role="option"]')
    expect(rows[2]!.text()).toContain('Guest')
    expect(rows[0]!.text()).not.toContain('Guest')
  })

  it('moves with the arrows and inserts with Enter or Tab', () => {
    const command = vi.fn()
    const w = render(command)
    const vm = w.vm as unknown as { onKeyDown: (e: KeyboardEvent) => boolean }
    vm.onKeyDown(new KeyboardEvent('keydown', { key: 'ArrowDown' }))
    return w.vm.$nextTick().then(() => {
      expect(w.findAll('[role="option"]')[1]!.attributes('aria-selected')).toBe('true')
      vm.onKeyDown(new KeyboardEvent('keydown', { key: 'Tab' }))
      expect(command).toHaveBeenCalledWith(people[1])
    })
  })

  it('filters by name and e-mail', () => {
    expect(filterPeople(people, 'anna@').map((p) => p.id)).toEqual(['ak'])
    expect(filterPeople(people, 'mÁrk').map((p) => p.id)).toEqual(['mr'])
    expect(filterPeople(people, '')).toHaveLength(3)
  })
})
