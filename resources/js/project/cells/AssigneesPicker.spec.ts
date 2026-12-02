import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import AssigneesPicker from './AssigneesPicker.vue'
import AssigneeStack from './AssigneeStack.vue'
import AssigneesCell from './AssigneesCell.vue'
import AssigneesField from './AssigneesField.vue'
import { provideBlockedAssignees } from './assigneeContext'
import { computed, defineComponent, h } from 'vue'
import type { Member } from '../types'

/* M7.2a (Figma 182:28549, 182:28632, 182:28657, 182:28787): the multi-select picker and the stacks. */
const members: Member[] = [
  { sub: 'anna', name: 'Anna Kovács', role: 'member', away: null },
  { sub: 'bence', name: 'Bence Szabó', role: 'member', away: null },
  { sub: 'tamas', name: 'Tamás Vezér', role: 'member', away: { until: '2027-01-04', message: 'On holiday', delegate: { sub: 'kata', name: 'Kata Tóth' } } },
  { sub: 'kata', name: 'Kata Tóth', role: 'member', away: null },
  { sub: 'dora', name: 'Dóra Nagy', role: 'guest', away: null },
]
const global = () => ({ provide: { [I18N_KEY as symbol]: createI18n('en') } })
const picker = (props: Record<string, unknown> = {}) =>
  mount(AssigneesPicker, { props: { assignees: ['anna', 'bence', 'tamas'], members, me: 'kata', ...props }, global: global(), attachTo: document.body })
const lastChange = (w: ReturnType<typeof picker>) => w.emitted('change')?.at(-1)?.[0]

enableAutoUnmount(afterEach)
beforeEach(() => useToast().clear())

describe('the multi-select picker — Figma 182:28549', () => {
  it('lists the assigned in order, the first marked primary; the others as project members', () => {
    const w = picker()
    expect(w.findAll('[data-testid="assignee-row"]').map((r) => r.attributes('data-assignee-row'))).toEqual(['anna', 'bence', 'tamas'])
    expect(w.findAll('[data-testid="assignee-row"]')[0]!.classes()).toContain('is-primary')
    expect(w.findAll('[data-testid="assignee-primary"]')).toHaveLength(1)
    expect(w.get('[data-testid="assignee-primary"]').text()).toBe('Primary')
    // Me first among the members.
    expect(w.findAll('[data-testid="assignee-option"]').map((r) => r.attributes('data-sub'))).toEqual(['kata', 'dora'])
  })

  it('ticking a member adds them at the end', async () => {
    const w = picker()
    await w.findAll('[data-testid="assignee-option"] input')[1]!.setValue(true)
    expect(lastChange(w)).toEqual(['anna', 'bence', 'tamas', 'dora'])
  })

  it('reorders from the keyboard: Alt+ArrowDown on a row, ArrowUp on the handle — and says where it went', async () => {
    const w = picker()
    await w.findAll('[data-testid="assignee-row"]')[0]!.trigger('keydown', { key: 'ArrowDown', altKey: true })
    expect(lastChange(w)).toEqual(['bence', 'anna', 'tamas'])
    expect(w.get('[aria-live="polite"]').text()).toBe('Anna Kovács is now number 2 of 3.')

    await w.findAll('[data-testid="assignee-handle"]')[2]!.trigger('keydown', { key: 'ArrowUp' })
    expect(lastChange(w)).toEqual(['anna', 'tamas', 'bence'])
    // Without Alt, an arrow on the row is just navigation.
    const before = w.emitted('change')!.length
    await w.findAll('[data-testid="assignee-row"]')[1]!.trigger('keydown', { key: 'ArrowDown' })
    expect(w.emitted('change')!.length).toBe(before)
  })

  it('has move up / down buttons named for each person (keyboard and screen reader)', async () => {
    const w = picker()
    const down = w.findAll('button').find((b) => b.attributes('aria-label') === 'Move Anna Kovács down')!
    await down.trigger('click')
    expect(lastChange(w)).toEqual(['bence', 'anna', 'tamas'])
    expect(w.findAll('button').find((b) => b.attributes('aria-label') === 'Move Anna Kovács up')!.attributes('disabled')).toBeDefined()
  })

  it('removing the primary promotes the next one', async () => {
    const w = picker()
    await w.get('[aria-label="Remove Anna Kovács"]').trigger('click')
    expect(lastChange(w)).toEqual(['bence', 'tamas'])
  })

  it('Assign to me adds me at the end; Clear all empties the list', async () => {
    const w = picker()
    await w.get('[data-testid="assign-me"]').trigger('click')
    expect(lastChange(w)).toEqual(['anna', 'bence', 'tamas', 'kata'])
    await w.get('[data-testid="assignees-clear"]').trigger('click')
    expect(lastChange(w)).toEqual([])
  })

  it('searches the members', async () => {
    const w = picker()
    await w.get('input[type="search"]').setValue('dór')
    expect(w.findAll('[data-testid="assignee-option"]').map((r) => r.attributes('data-sub'))).toEqual(['dora'])
  })

  it('takes at most 20: the other checkboxes are disabled, and it says so', async () => {
    const many: Member[] = Array.from({ length: 21 }, (_, i) => ({ sub: `p${i}`, name: `Person ${i}`, role: 'member', away: null }))
    const w = picker({ members: many, assignees: many.slice(0, 20).map((m) => m.sub), me: undefined })
    const option = w.get('[data-testid="assignee-option"] input')
    expect(option.attributes('disabled')).toBeDefined()
    expect(w.get('[data-testid="assignees-max"]').text()).toBe('At most 20 assignees. Remove someone to add another.')
    await option.setValue(true)
    expect(w.emitted('change')).toBeUndefined()
  })

  it('marks who is away until when (M6.1)', () => {
    const w = picker({ assignees: [] })
    expect(w.findAll('.ap__away').map((x) => x.text())).toEqual(['Out until Jan 4'])
  })
})

describe('a private project — Figma 182:28632 (rule 2)', () => {
  it('lists non-members disabled, with a lock note, and never adds them', async () => {
    const w = picker({ blocked: ['dora'] })
    const dora = w.findAll('[data-testid="assignee-option"]').find((o) => o.attributes('data-sub') === 'dora')!
    expect(dora.classes()).toContain('is-blocked')
    expect(dora.text()).toContain('Not a member of this private project')
    expect(dora.get('input').attributes('disabled')).toBeDefined()
    expect(w.get('[data-testid="assignees-private-note"]').text()).toBe('Only members of this private project can be assigned. Add them to the project first.')
    await dora.get('input').setValue(true)
    expect(w.emitted('change')).toBeUndefined()
  })

  it('Assign to me is off when I am not a member', () => {
    const w = picker({ blocked: ['kata'] })
    expect(w.get('[data-testid="assign-me"]').attributes('disabled')).toBeDefined()
  })
})

describe('the avatar stack — Figma 182:28657', () => {
  it('shows at most three, then +N, the rest in a tooltip; the group is named', async () => {
    const w = mount(AssigneeStack, { props: { assignees: ['anna', 'bence', 'tamas', 'kata', 'dora'], members }, global: global(), attachTo: document.body })
    expect(w.findAll('.vt-avatar-stack__item')).toHaveLength(3)
    expect(w.get('.vt-avatar-stack__more').text()).toContain('+2')
    expect(w.get('.vt-avatar-stack__more').text()).toContain('2 more assignees')
    expect(w.get('[role="group"]').attributes('aria-label')).toBe('Assigned to Anna Kovács and 4 others')
    await w.get('[role="group"]').trigger('focusin')
    await flushPromises()
    expect(document.querySelector('[data-testid="assignee-stack-rest"]')?.textContent).toBe('Kata TóthDóra Nagy')
  })

  it('no +N and no tooltip for up to three', () => {
    const w = mount(AssigneeStack, { props: { assignees: ['anna', 'bence'], members }, global: global() })
    expect(w.findAll('.vt-avatar-stack__item')).toHaveLength(2)
    expect(w.find('.vt-avatar-stack__more').exists()).toBe(false)
    expect(w.find('[data-testid="assignee-stack-rest"]').exists()).toBe(false)
    expect(w.get('[role="group"]').attributes('aria-label')).toBe('Assigned to Anna Kovács and 1 other')
  })
})

describe('the cell and the panel field', () => {
  it('read-only: the stack only, no picker', () => {
    const w = mount(AssigneesCell, { props: { assignees: ['anna', 'bence'], members, taskTitle: 'Hero', disabled: true }, global: global() })
    expect(w.find('[data-testid="assignee-stack"]').exists()).toBe(true)
    expect(w.find('[data-testid="assignees-trigger"]').exists()).toBe(false)
  })

  it('the panel field: summary with the primary, and a lock note without the edit right (Figma 182:28787)', () => {
    const w = mount(AssigneesField, { props: { assignees: ['anna', 'bence', 'tamas', 'kata', 'dora'], members, taskTitle: 'Hero', canEdit: false }, global: global() })
    expect(w.text()).toContain('Anna (primary), Bence, Tamás +2')
    expect(w.get('[data-testid="assignees-readonly"]').text()).toBe('You can’t change assignees on this task.')
  })

  it('the panel field unassigned: “Unassigned” and Assign', () => {
    const w = mount(AssigneesField, { props: { assignees: [], members, taskTitle: 'Hero', canEdit: true }, global: global(), attachTo: document.body })
    expect(w.get('[data-testid="assignees-trigger"]').text()).toBe('UnassignedAssign')
  })

  it('assigning someone away warns and offers the person who covers in their place (M6.1)', async () => {
    const w = mount(AssigneesCell, { props: { assignees: ['anna'], members, taskTitle: 'Hero' }, global: global(), attachTo: document.body })
    await w.get('[data-testid="assignees-trigger"]').trigger('click')
    w.findComponent(AssigneesPicker).vm.$emit('change', ['anna', 'tamas'])
    await flushPromises()
    expect(w.emitted('change')).toEqual([[['anna', 'tamas']]])
    const toast = useToast().toasts.at(-1)!
    expect(toast).toMatchObject({ variant: 'warning', title: 'Tamás Vezér is out of office until Jan 4 — Kata Tóth is covering.', description: 'On holiday' })
    toast.action!.onAction()
    expect(w.emitted('change')!.at(-1)).toEqual([['anna', 'kata']])
  })

  it('says nothing for someone at work', async () => {
    const w = mount(AssigneesCell, { props: { assignees: [], members, taskTitle: 'Hero' }, global: global(), attachTo: document.body })
    await w.get('[data-testid="assignees-trigger"]').trigger('click')
    w.findComponent(AssigneesPicker).vm.$emit('change', ['anna'])
    await flushPromises()
    expect(useToast().toasts).toHaveLength(0)
  })
})

describe('the private-project lock follows where the task lives (rule 2)', () => {
  const field = (projects: { project_id: string }[] | null) =>
    mount(defineComponent({
      setup() {
        provideBlockedAssignees('P1', computed(() => ['dora']))
        return () => h(AssigneesField, { assignees: ['anna'], members, canEdit: true, taskTitle: 'Hero', projects })
      },
    }), { global: global(), attachTo: document.body })
  const dora = async (w: ReturnType<typeof field>) => {
    await w.get('[data-testid="assignees-trigger"]').trigger('click')
    await flushPromises()
    return document.querySelector('[data-testid="assignee-option"][data-sub="dora"]')!
  }

  it('locks in a task that lives in this project alone', async () => {
    expect((await dora(field([{ project_id: 'P1' }]))).classList.contains('is-blocked')).toBe(true)
  })

  it('locks nobody in a task that is also in another project, or whose projects are unknown', async () => {
    expect((await dora(field([{ project_id: 'P1' }, { project_id: 'P2' }]))).classList.contains('is-blocked')).toBe(false)
  })

  it('locks nobody when the task’s projects are unknown', async () => {
    expect((await dora(field(null))).classList.contains('is-blocked')).toBe(false)
  })
})
