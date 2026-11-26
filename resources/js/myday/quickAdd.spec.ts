import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import QuickAdd from './QuickAdd.vue'

enableAutoUnmount(afterEach)

let parseCalls: { text: string; literal: string[] }[] = []
let added: unknown[] = []
beforeEach(() => {
  vi.useFakeTimers({ shouldAdvanceTime: true })
  parseCalls = []
  added = []
  sessionStorage.clear()
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const body = JSON.parse(String(init.body ?? '{}'))
    if (url.endsWith('/quick-add/parse')) {
      parseCalls.push(body)
      const at = body.text.trim().indexOf('tomorrow') // the server trims the line (TrimStrings)
      const tokens = at >= 0 && !body.literal.includes('tomorrow') ? [{ type: 'due', start: at, end: at + 8, text: 'tomorrow', value: '2026-11-27' }] : []
      return new Response(JSON.stringify({ data: { title: body.text, tokens } }), { status: 200 })
    }
    if (url.endsWith('/quick-add')) {
      added.push(body)
      return new Response(JSON.stringify({ data: { id: 'T1', title: 'Ship' } }), { status: 201 })
    }
    return new Response('{}', { status: 404 })
  }))
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

function render() {
  return mount(QuickAdd, {
    attachTo: document.body,
    props: { slug: 'alpha', locale: 'en', today: '2026-11-26', people: {}, projects: {} },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}

async function type(w: ReturnType<typeof render>, text: string) {
  await w.get('input').setValue(text)
  vi.advanceTimersByTime(150)
  await flushPromises()
}

describe('QuickAdd (UI/UX 5.2)', () => {
  it('turns a recognised word into a chip while typing (the server parses)', async () => {
    const w = render()
    await type(w, 'Ship tomorrow')
    expect(w.get('mark').text()).toBe('tomorrow')
    expect(w.get('.chip').text()).toContain('Nov 27')
    expect(parseCalls.at(-1)).toEqual({ text: 'Ship tomorrow', literal: [] })
  })

  it('turns the chip back into text with Backspace right after it', async () => {
    const w = render()
    await type(w, 'Ship tomorrow')
    const input = w.get<HTMLInputElement>('input')
    input.element.setSelectionRange(13, 13)
    await input.trigger('keydown', { key: 'Backspace' })
    vi.advanceTimersByTime(150)
    await flushPromises()
    expect((input.element as HTMLInputElement).value).toBe('Ship tomorrow')
    expect(w.find('mark').exists()).toBe(false)
    expect(parseCalls.at(-1)?.literal).toEqual(['tomorrow'])
  })

  it('hides the reverted chip at once, before the re-parse answers', async () => {
    const w = render()
    await type(w, 'Ship tomorrow')
    await w.get('.chip').trigger('click')
    expect(w.find('mark').exists()).toBe(false)
    expect(w.find('.chip').exists()).toBe(false)
  })

  it('highlights the right word after leading spaces, and names the chip for a screen reader', async () => {
    const w = render()
    await type(w, '   Ship tomorrow')
    expect(w.get('mark').text()).toBe('tomorrow')
    expect(w.get('.chip').attributes('aria-label')).toBe('Keep “tomorrow” as text')
    expect(w.get('[aria-live="polite"]').text()).toBe('1 word recognised')
  })

  it('adds with Enter and stays ready for the next one; ⌘Enter asks to open it', async () => {
    const w = render()
    await type(w, 'Ship tomorrow')
    await w.get('input').trigger('keydown', { key: 'Enter' })
    await flushPromises()
    expect(added).toEqual([{ text: 'Ship tomorrow', literal: [] }])
    expect((w.get('input').element as HTMLInputElement).value).toBe('')
    expect(w.emitted('added')?.[0]?.[1]).toBe(false)

    await type(w, 'Next one')
    await w.get('input').trigger('keydown', { key: 'Enter', metaKey: true })
    await flushPromises()
    expect(w.emitted('added')?.[1]?.[1]).toBe(true)
  })

  it('closes with Esc and keeps the draft for the session', async () => {
    const w = render()
    await type(w, 'Half a thought')
    await w.get('input').trigger('keydown', { key: 'Escape' })
    expect(w.emitted('close')).toHaveLength(1)
    w.unmount()
    expect((render().get('input').element as HTMLInputElement).value).toBe('Half a thought')
  })

  it('says why a title-less line is refused, never silently', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string) => new Response(JSON.stringify(url.endsWith('/parse') ? { data: { title: '', tokens: [] } } : { message: 'x', errors: { text: ['x'] }, code: 'validation_failed' }), { status: url.endsWith('/parse') ? 200 : 422 })))
    const w = render()
    await type(w, 'tomorrow !!')
    await w.get('input').trigger('keydown', { key: 'Enter' })
    await flushPromises()
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error', title: 'Give the task a title besides its date, project, person or priority.' })
  })
})
