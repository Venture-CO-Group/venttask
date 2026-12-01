import { afterEach, describe, expect, it } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { createI18n, I18N_KEY } from '@/i18n'
import DuePicker from './DuePicker.vue'
import { rangePart } from './rangeHighlight'

/* M6.10 — the date picker's range (Figma 153:25953, dev note 5 of 153:25985). */
enableAutoUnmount(afterEach)
const render = (startOn: string | null, dueOn: string | null) =>
  mount(DuePicker, {
    props: { dueOn, dueAt: null, startOn, today: '2026-12-07', locale: 'en', weekStart: 1, timeZone: 'UTC' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
    attachTo: document.body,
  })
const marks = (w: ReturnType<typeof render>, attr: 'range' | 'preview') =>
  Object.fromEntries(w.findAll('[data-iso]').filter((d) => d.attributes(`data-${attr}`)).map((d) => [d.attributes('data-iso'), d.attributes(`data-${attr}`)]))

describe('range highlight', () => {
  it('knows the ends and the days between', () => {
    expect(['2026-12-01', '2026-12-03', '2026-12-05', '2026-12-06'].map((d) => rangePart(d, '2026-12-01', '2026-12-05'))).toEqual(['end', 'in', 'end', null])
    expect(rangePart('2026-12-05', null, '2026-12-05')).toBe('end')
  })

  it('fills start and due, marks the middle, and previews the range the next click makes', async () => {
    const w = render('2026-12-01', '2026-12-05')
    await flushPromises()
    expect(marks(w, 'range')).toEqual({ '2026-12-01': 'end', '2026-12-02': 'in', '2026-12-03': 'in', '2026-12-04': 'in', '2026-12-05': 'end' })
    await w.get('[data-iso="2026-12-09"]').trigger('mouseover')
    await nextTick()
    expect(marks(w, 'preview')).toMatchObject({ '2026-12-01': 'end', '2026-12-06': 'in', '2026-12-09': 'end' })
    await w.get('[data-testid="range-calendar"]').trigger('mouseleave')
    await nextTick()
    expect(marks(w, 'preview')).toEqual({})
  })

  it('Shift + arrows extend the preview from the focused day; Enter confirms it', async () => {
    const w = render('2026-12-01', '2026-12-05')
    await flushPromises()
    const due = w.get('[data-iso="2026-12-05"]')
    ;(due.element as HTMLElement).focus()
    await due.trigger('keydown', { key: 'ArrowRight', shiftKey: true })
    await flushPromises()
    expect(marks(w, 'preview')['2026-12-06']).toBe('end')
    await w.get('[data-iso="2026-12-06"]').trigger('click')
    expect(w.emitted('change')?.at(-1)).toEqual([{ due_on: '2026-12-06', due_at: null }])
  })
})
