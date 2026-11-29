import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import AssigneePicker from './AssigneePicker.vue'
import AssigneeCell from './AssigneeCell.vue'
import type { Member } from '../types'

/* M6.1 (Figma 135:16380): out of office in the assignee picker — marked, assigned anyway, warned. */
const members: Member[] = [
  { sub: 'anna', name: 'Anna Kovács', role: 'member', away: null },
  { sub: 'tamas', name: 'Tamás Vezér', role: 'member', away: { until: '2027-01-04', message: 'On holiday', delegate: { sub: 'anna', name: 'Anna Kovács' } } },
]
const i18n = () => ({ provide: { [I18N_KEY as symbol]: createI18n('en') } })

enableAutoUnmount(afterEach)
beforeEach(() => useToast().clear())

describe('out of office in the assignee picker — M6.1', () => {
  it('marks who is away until when', () => {
    const w = mount(AssigneePicker, { props: { assignee: null, members }, global: i18n() })
    expect(w.findAll('[data-testid="picker-away"]').map((x) => x.text())).toEqual(['Out until Jan 4'])
  })

  it('assigns anyway, warns, and offers the person who covers', async () => {
    const w = mount(AssigneeCell, { props: { assignee: null, members, taskTitle: 'Hero copy' }, global: i18n(), attachTo: document.body })
    await w.get('.avatar').trigger('click')
    w.findComponent(AssigneePicker).vm.$emit('choose', 'tamas')
    await flushPromises()
    expect(w.emitted('change')).toEqual([['tamas']])
    const toast = useToast().toasts.at(-1)!
    expect(toast).toMatchObject({ variant: 'warning', title: 'Tamás Vezér is out of office until Jan 4 — Anna Kovács is covering.', description: 'On holiday' })
    toast.action!.onAction()
    expect(w.emitted('change')).toEqual([['tamas'], ['anna']])
  })

  it('says nothing for someone at work', async () => {
    const w = mount(AssigneeCell, { props: { assignee: null, members, taskTitle: 'Hero copy' }, global: i18n(), attachTo: document.body })
    await w.get('.avatar').trigger('click')
    w.findComponent(AssigneePicker).vm.$emit('choose', 'anna')
    await flushPromises()
    expect(useToast().toasts).toHaveLength(0)
  })
})
