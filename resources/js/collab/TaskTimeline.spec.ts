import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import TaskTimeline from './TaskTimeline.vue'

enableAutoUnmount(afterEach)
const para = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })
let calls: [string, string][] = []
let fail = false
let aiAssisted = false

beforeEach(() => {
  calls = []
  fail = false
  aiAssisted = false
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push([init.method ?? 'GET', url])
    const json = (b: unknown, s = 200) => new Response(JSON.stringify(b), { status: s })
    if (fail && init.method && init.method !== 'GET') return json({ message: 'x' }, 500)
    if (url.includes('/timeline')) {
      return json({
        pinned: [],
        next_cursor: null,
        comment_count: 1,
        items: [
          { type: 'activity', id: 'A1', actor: { sub: 'dora', name: 'Dóra' }, kind: 'updated', before: { due_on: '2026-11-27' }, after: { due_on: '2026-11-25' }, description: false, people: {}, created_at: '2026-11-24T14:21:00Z' },
          { type: 'comment', id: 'C1', author: { sub: 'bence', name: 'Bence' }, body: para('Hero is ready'), deleted: false, edited: true, pinned: false, version: 1, ...(aiAssisted ? { ai_assisted: true } : {}), created_at: '2026-11-25T11:30:00Z', reactions: [{ emoji: '👍', count: 1, mine: false }], can: { edit: false, delete: true, pin: true, react: true } },
        ],
      })
    }
    if (init.method === 'DELETE' && url.endsWith('/comments/C1')) return json({ undo_token: 'tok' })
    return json({ data: {} })
  }))
})
afterEach(() => vi.unstubAllGlobals())

function render() {
  return mount(TaskTimeline, {
    attachTo: document.body,
    props: { slug: 'alpha', taskId: 'T', me: 'me', people: [{ id: 'me', label: 'Me' }], canComment: true, locale: 'en', timeZone: 'UTC' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}

describe('TaskTimeline (Figma 114:4199)', () => {
  it('marks a comment inserted from Claude\'s summary with an "AI-assisted" badge (M7.12), and only that one', async () => {
    let w = render()
    await flushPromises()
    expect(w.find('[data-testid="comment-ai-badge"]').exists()).toBe(false)
    w.unmount()
    aiAssisted = true
    w = render()
    await flushPromises()
    expect(w.get('[data-testid="comment-ai-badge"]').text()).toBe('AI-assisted')
  })

  it('shows comments and activity on one line of time, with readable sentences', async () => {
    const w = render()
    await flushPromises()
    expect(w.find('.activity').text()).toContain('Dóra changed the due date from Nov 27 to Nov 25')
    expect(w.find('.comment').text()).toContain('Hero is ready')
    expect(w.find('.comment__edited').exists()).toBe(true)
    expect(w.find('[role="tab"][aria-selected="false"]').text()).toBe('Comments · 1')
  })

  it('reacts at once, and puts it back with an error toast when the server refuses', async () => {
    fail = true
    const w = render()
    await flushPromises()
    await w.find('.reaction').trigger('click')
    expect(w.find('.reaction').text()).toBe('👍 2')
    await flushPromises()
    expect(w.find('.reaction').text()).toBe('👍 1')
    expect(useToast().toasts[0]?.variant).toBe('error')
  })

  it('deletes at once, keeping the place as "deleted", and offers Undo', async () => {
    const w = render()
    await flushPromises()
    ;(w.vm as unknown as { $: { setupState: { remove: (c: unknown) => Promise<void> } } }).$.setupState.remove(
      (w.vm as unknown as { $: { setupState: { items: { type: string }[] } } }).$.setupState.items.find((i) => i.type === 'comment'),
    )
    await w.vm.$nextTick()
    expect(w.find('.comment__deleted').exists()).toBe(true)
    await flushPromises()
    expect(calls).toContainEqual(['DELETE', '/api/v1/w/alpha/comments/C1'])
    expect(useToast().toasts.some((t) => t.variant === 'undo')).toBe(true)
  })
})

describe('TaskTimeline — sending while it still loads', () => {
  it('sends a comment even before the timeline has arrived — never a silent no-op', async () => {
    let release = () => {}
    const slow = new Promise<void>((r) => (release = r))
    const posted: string[] = []
    vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
      if (url.includes('/timeline')) {
        await slow
        return new Response(JSON.stringify({ pinned: [], items: [], next_cursor: null, comment_count: 0 }), { status: 200 })
      }
      posted.push(url)
      return new Response(JSON.stringify({ data: { id: 'C9' } }), { status: 201 })
    }))
    const w = render()
    ;(w.vm as unknown as { $: { setupState: { send: (doc: unknown) => Promise<void> } } }).$.setupState.send(para('Quick one'))
    await flushPromises()
    expect(posted).toEqual(['/api/v1/w/alpha/tasks/T/comments'])
    release()
    await flushPromises()
  })
})
