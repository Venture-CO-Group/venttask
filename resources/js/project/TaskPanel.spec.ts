import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import TaskPanel from './TaskPanel.vue'
import type { ProjectApi, TaskPayload } from './api'

enableAutoUnmount(afterEach)

const task: TaskPayload = {
  id: 'T', title: 'Review homepage hero copy', assignee_sub: 'me', priority: 'high', start_on: null, due_on: '2026-11-26', due_at: null,
  completed: false, completed_at: null, version: 1, created_at: null, position: 'V', role: 'editor', parent_id: null,
  subtasks: { total: 2, done: 1 },
  projects: [{ project_id: 'P1', project_name: 'Website relaunch', section_id: 'S1', section_name: 'In progress', position: 'V' }],
}
const subtasks: TaskPayload[] = [
  { ...task, id: 'A', title: 'Choose headline', completed: true, subtasks: undefined, projects: undefined },
  { ...task, id: 'B', title: 'Check DE / RU length', completed: false, subtasks: undefined, projects: undefined },
]

function render(api: Partial<ProjectApi> = {}, extra: Record<string, unknown> = {}) {
  const full = {
    getTask: vi.fn().mockResolvedValue({ data: task }),
    subtasks: vi.fn().mockResolvedValue({ data: subtasks, next_cursor: null }),
    updateTask: vi.fn(async (_id: string, v: number, changes: object) => ({ data: { ...task, ...changes, version: v + 1 } })),
    createTask: vi.fn(async (body: { title: string }) => ({ data: { ...task, id: 'N', title: body.title, projects: undefined } })),
    ...api,
  } as unknown as ProjectApi
  const w = mount(TaskPanel, {
    attachTo: document.body,
    props: {
      taskId: 'T', slug: 'alpha', api: full, me: 'me', members: [{ sub: 'me', name: 'Tamás Vezér', role: 'owner' }], projectId: 'P1',
      sections: [{ id: 'S1', name: 'In progress', position: 'a', is_done_column: false, wip_limit: null }, { id: 'S2', name: 'Done', position: 'b', is_done_column: true, wip_limit: null }],
      projects: [{ id: 'P1', name: 'Website relaunch' }, { id: 'P2', name: 'Marketing Q4' }],
      today: '2026-11-26', locale: 'en', weekStart: 1, timeZone: 'UTC', ...extra,
    },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
  return { w, api: full }
}

beforeEach(() => useToast().clear())

describe('TaskPanel (Figma 114:3248)', () => {
  it('shows the task: title, assignee, due today, priority, project chip and subtasks 1 / 2', async () => {
    const { w } = render()
    await flushPromises()
    expect((w.get('.panel__titleinput').element as HTMLInputElement).value).toBe('Review homepage hero copy')
    const fields = w.get('.fields').text()
    expect(fields).toContain('Tamás Vezér')
    expect(fields).toContain('Today · Nov 26')
    expect(fields).toContain('High')
    expect(w.get('.projects').text()).toContain('Website relaunch · In progress')
    expect(w.get('.subtasks__count').text()).toBe('1 / 2')
    expect(w.get('.panel__crumb').text()).toContain('Website relaunch')
  })

  it('lays every field row on one grid: dt/dd pairs only, the label in its own wrapping cell (B6)', async () => {
    const { w } = render()
    await flushPromises()
    const cells = [...w.get('.fields').element.children]
    expect(cells.length).toBeGreaterThanOrEqual(10)
    cells.forEach((cell, i) => expect(cell.tagName).toBe(i % 2 === 0 ? 'DT' : 'DD'))
    for (const dt of cells.filter((c) => c.tagName === 'DT')) {
      expect(dt.querySelector(':scope > .fields__label')?.textContent?.trim()).toBeTruthy()
    }
  })

  it('closes with Escape and traps focus inside', async () => {
    const { w } = render()
    await flushPromises()
    await w.get('.panel').trigger('keydown', { key: 'Escape' })
    expect(w.emitted('close')).toHaveLength(1)

    const focusables = Array.from((w.element.parentElement as HTMLElement).querySelectorAll<HTMLElement>('.panel button:not([disabled]), .panel input:not([disabled])'))
    focusables.at(-1)!.focus()
    await w.get('.panel').trigger('keydown', { key: 'Tab' })
    expect(document.activeElement).toBe(focusables[0])
  })

  it('sets the priority with 1–4 and 0 when not typing', async () => {
    const { w, api } = render()
    await flushPromises()
    await w.get('.panel').trigger('keydown', { key: '1' })
    await flushPromises()
    expect(api.updateTask).toHaveBeenCalledWith('T', 1, { priority: 'urgent' }, expect.objectContaining({ label: expect.any(Object) }))

    await w.get('.panel__titleinput').trigger('keydown', { key: '0' })
    expect(api.updateTask).toHaveBeenCalledTimes(1)
  })

  it('saves the title on blur, never an empty one', async () => {
    const { w, api } = render()
    await flushPromises()
    const input = w.get('.panel__titleinput')
    await input.setValue('   ')
    await input.trigger('blur')
    expect(api.updateTask).not.toHaveBeenCalled()
    await input.setValue('Hero copy v2')
    await input.trigger('blur')
    await flushPromises()
    expect(api.updateTask).toHaveBeenCalledWith('T', 1, { title: 'Hero copy v2' }, expect.objectContaining({ label: expect.any(Object) }))
    expect(w.emitted('changed')?.[0]?.[0]).toMatchObject({ title: 'Hero copy v2' })
  })

  it('a new task opens with its title focused and selected; Esc leaves the field and keeps the panel (B5)', async () => {
    const { w } = render({ getTask: vi.fn().mockResolvedValue({ data: { ...task, title: 'Untitled task' } }) }, { focusTitle: true })
    await flushPromises()
    await new Promise((r) => setTimeout(r, 0))
    const input = w.get<HTMLInputElement>('.panel__titleinput').element
    expect(document.activeElement).toBe(input)
    expect([input.selectionStart, input.selectionEnd]).toEqual([0, 'Untitled task'.length])
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
    expect(document.activeElement).not.toBe(input)
    expect(w.emitted('close')).toBeUndefined()
    expect(input.value).toBe('Untitled task')
  })

  it('completes from the header and adds a subtask with Enter', async () => {
    const { w, api } = render()
    await flushPromises()
    await w.get('.panel__complete').trigger('click')
    await flushPromises()
    expect(api.updateTask).toHaveBeenCalledWith('T', 1, { completed: true }, expect.objectContaining({ label: expect.any(Object) }))

    const add = w.get('.subtasks__add input')
    await add.setValue('Hand over to dev')
    await add.trigger('keydown', { key: 'Enter' })
    await flushPromises()
    expect(api.createTask).toHaveBeenCalledWith({ title: 'Hand over to dev', parent_id: 'T' })
    expect(w.findAll('.subtask__title').map((s) => s.text())).toContain('Hand over to dev')
  })

  it('opens a subtask in the panel', async () => {
    const { w } = render()
    await flushPromises()
    await w.findAll('.subtask__title')[1]!.trigger('click')
    expect(w.emitted('open')?.[0]).toEqual(['B'])
  })

  it('is read-only for a viewer', async () => {
    const { w, api } = render({ getTask: vi.fn().mockResolvedValue({ data: { ...task, role: 'viewer' } }) })
    await flushPromises()
    expect(w.get('.panel__titleinput').attributes('readonly')).toBeDefined()
    expect(w.find('.subtasks__add').exists()).toBe(false)
    await w.get('.panel').trigger('keydown', { key: '2' })
    expect(api.updateTask).not.toHaveBeenCalled()
  })

  it('says so when the task is gone', async () => {
    const { HttpError } = await import('@/http')
    const { w } = render({ getTask: vi.fn().mockRejectedValue(new HttpError(404, 'not_found')) })
    await flushPromises()
    expect(w.get('.panel__state').text()).toBe('This task was deleted or is not visible to you.')
  })

  it('closes with Escape pressed in the view behind (the veil lets clicks through)', async () => {
    const { w } = render()
    await flushPromises()
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('offers "Move to" only for a task of this project, and moves it from the panel', async () => {
    const moveTask = vi.fn().mockResolvedValue({ data: { ...task, projects: [{ ...task.projects![0]!, section_id: 'S2', section_name: 'Done' }] } })
    const { w } = render({ moveTask })
    await flushPromises()
    const menu = w.findComponent({ name: 'VtMenu' })
    const keys = (menu.props('items') as { key: string }[]).map((i) => i.key)
    expect(keys).toContain('move:S2')
    menu.vm.$emit('select', { key: 'move:S2', label: '' })
    await flushPromises()
    expect(moveTask).toHaveBeenCalledWith('T', { project_id: 'P1', section_id: 'S2' })
    expect(w.get('.panel__crumb').text()).toContain('Done')

    const sub = render({ getTask: vi.fn().mockResolvedValue({ data: { ...task, parent_id: 'X', projects: [] } }) })
    await flushPromises()
    expect((sub.w.findComponent({ name: 'VtMenu' }).props('items') as { key: string }[]).some((i) => i.key.startsWith('move:'))).toBe(false)
  })

  it('offers "Copy to another workspace…" — disabled with the reason when I have only this workspace; never to a guest (M7.13)', async () => {
    const { w } = render()
    await flushPromises()
    const item = (w.findComponent({ name: 'VtMenu' }).props('items') as { key: string; label: string; description?: string; disabled?: boolean }[]).find((i) => i.key === 'copyWorkspace')
    expect(item).toEqual({ key: 'copyWorkspace', label: 'Copy to another workspace…', description: 'You’re only a member of this workspace.', disabled: true })

    const guest = render({}, { me: 'g', members: [{ sub: 'me', name: 'Tamás Vezér', role: 'owner' }, { sub: 'g', name: 'Guest', role: 'guest' }] })
    await flushPromises()
    expect((guest.w.findComponent({ name: 'VtMenu' }).props('items') as { key: string }[]).some((i) => i.key === 'copyWorkspace')).toBe(false)
  })
})
