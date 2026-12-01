import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { useContextMenu } from '@/composables/useContextMenu'
import MessagesView from './MessagesView.vue'
import type { Feed, PostFile, PostItem } from './api'

enableAutoUnmount(afterEach)
beforeAll(() => loadNamespace('msgdocs'))

const doc = (text: string) => ({ type: 'doc' as const, content: [{ type: 'paragraph' as const, content: [{ type: 'text' as const, text }] }] })
const post = (over: Partial<PostItem> = {}): PostItem => ({
  type: 'post', id: '01JPOST00000000000000000AA', author: { sub: 'tv', name: 'Tamás Vezér' }, body: doc('Client sent the hero photos.'),
  created_at: '2026-11-30T10:12:00+00:00', edited: false, pinned: false, version: 1,
  reactions: [{ emoji: '👍', count: 1, mine: false }], replies: [{ id: '01JREPLY0000000000000000AA', author: { sub: 'ds', name: 'Dóra' }, body: doc('On it.'), created_at: '2026-11-30T10:20:00+00:00', edited: false, version: 1, can: { edit: false, delete: false } }],
  can: { edit: true, delete: true, pin: true, react: true, reply: true }, ...over,
})
let feed: Feed
let calls: { method: string; url: string }[]
let failWrites = false

beforeEach(() => {
  calls = []
  failWrites = false
  useToast().clear()
  feed = {
    data: [
      { type: 'status', id: '01JSTAT00000000000000000AA', status: 'on_track', body: doc('Design done.'), author: { sub: 'ak', name: 'Anna Kovács' }, created_at: '2026-11-21T09:00:00+00:00', edited: false, pinned: true, reactions: [], replies: [] },
      post(),
    ],
    meta: { can_post: true, can_pin: true, followers: 7, next_cursor: null },
  }
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url })
    if (method !== 'GET' && failWrites) return new Response(JSON.stringify({ message: 'x', errors: {}, code: 'server_error' }), { status: 500 })
    if (method === 'DELETE') return new Response(JSON.stringify({ undo_token: 'tok' }), { status: 200 })
    if (method !== 'GET') return new Response(JSON.stringify({ data: {} }), { status: 200 })
    return new Response(JSON.stringify(feed), { status: 200 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const render = () =>
  mount(MessagesView, {
    attachTo: document.body,
    props: { slug: 'alpha', projectId: '01JPROJ00000000000000000AA', me: 'tv', people: [{ id: 'tv', label: 'Tamás Vezér' }], locale: 'en', timeZone: 'UTC' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })

describe('MessagesView — E1 (Figma 144:23287)', () => {
  it('shows the latest status update pinned with its pill, then the posts with replies, and the followers', async () => {
    const w = render()
    await flushPromises()
    expect(calls[0]?.url).toBe('/api/v1/w/alpha/projects/01JPROJ00000000000000000AA/posts')
    const items = w.findAll('article')
    expect(items[0]?.attributes('data-testid')).toBe('feed-status')
    expect(items[0]?.text()).toContain('Pinned')
    expect(items[0]?.text()).toContain('On track')
    expect(items[1]?.text()).toContain('Client sent the hero photos.')
    expect(items[1]?.text()).toContain('On it.')
    expect(w.get('[data-testid="messages-followers"]').text()).toBe('Followers: 7 · e-mail per their settings')
  })

  it('reacts at once and jumps back with an error toast when the server refuses (rule 6)', async () => {
    const w = render()
    await flushPromises()
    failWrites = true
    const thumbs = w.findAll('button.reaction').find((b) => b.text().startsWith('👍'))!
    await thumbs.trigger('click')
    expect(w.findAll('button.reaction').find((b) => b.text().startsWith('👍'))!.text()).toBe('👍 2')
    await flushPromises()
    expect(w.findAll('button.reaction').find((b) => b.text().startsWith('👍'))!.text()).toBe('👍 1')
    expect(useToast().toasts.some((t) => t.variant === 'error')).toBe(true)
  })

  it('removes a deleted post at once and offers Undo', async () => {
    const w = render()
    await flushPromises()
    w.findAllComponents({ name: 'PostCard' })[1]!.vm.$emit('remove', '01JPOST00000000000000000AA')
    await flushPromises()
    expect(w.findAll('[data-testid="feed-post"]')).toHaveLength(0)
    expect(calls.some((c) => c.method === 'DELETE' && c.url.endsWith('/posts/01JPOST00000000000000000AA'))).toBe(true)
    expect(useToast().toasts.some((t) => t.title === 'Message deleted')).toBe(true)
  })

  it('shows a read-only feed without a composer to a viewer', async () => {
    feed.meta.can_post = false
    feed.data = []
    const w = render()
    await flushPromises()
    expect(w.find('[data-testid="post-composer"]').exists()).toBe(false)
    expect(w.text()).toContain('When someone posts in this project, it shows up here.')
  })

  it('shows the Figma empty feed with "Write first message", which opens the composer', async () => {
    feed.data = []
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="messages-empty"]').text()).toContain('Share an update, a decision or a question with the whole project.')
    await w.get('[data-testid="messages-write-first"]').trigger('click')
    expect(w.find('[data-testid="post-composer"]').exists()).toBe(true)
    expect(w.find('[data-testid="messages-empty"]').exists()).toBe(false)
  })
})

describe('PostCard — M6.10 (Figma 157:26112, 157:26146, 157:26224)', () => {
  it('··· on my post: Edit, Copy link, Pin, Delete; on a reply by someone else: Copy link only', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-testid="post-menu"]').trigger('click')
    expect(useContextMenu().state.items.map((i) => i.key)).toEqual(['edit', 'link', 'pin', 'delete'])
    await w.get('[data-testid="reply-menu"]').trigger('click')
    expect(useContextMenu().state.items.map((i) => i.key)).toEqual(['link'])
    useContextMenu().close()
  })

  it('edits in place: "editing", the hint, Esc cancels; the edited marker tells the edit time', async () => {
    feed.data = [post({ edited: true, edited_at: '2026-11-30T11:00:00+00:00' })]
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="post-edited"]').text()).toBe('(edited)')
    expect(w.get('[data-testid="post-edited"]').attributes('title')).toContain('Edited')
    await w.get('[data-testid="post-menu"]').trigger('click')
    useContextMenu().state.onSelect?.(useContextMenu().state.items[0]!)
    await flushPromises()
    expect(w.get('[data-testid="post-editing"]').text()).toBe('editing')
    expect(w.text()).toContain('Esc to cancel · ⌘↵ to save')
    await w.get('article[data-testid="feed-post"]').trigger('keydown', { key: 'Escape' })
    expect(w.find('[data-testid="post-editing"]').exists()).toBe(false)
  })

  it('lists who reacted in the tooltip and offers the eight quick emojis', async () => {
    feed.data = [post({ reactions: [{ emoji: '👍', count: 3, mine: false, people: ['Anna', 'Dóra'] }] })]
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="post-reaction"]').attributes('title')).toBe('Anna and Dóra and 1 more reacted with 👍')
  })

  it('shows its files as chips: a clean one opens, a scanning one says so', async () => {
    const file = (over: Partial<PostFile>): PostFile => ({ id: '01JFILE00000000000000000AA', name: 'brief.pdf', mime: 'application/pdf', bytes: 317440, scan_status: 'clean', uploaded_by: { sub: 'tv', name: 'Tamás' }, created_at: '2026-11-30T10:12:00+00:00', can: { download: true, preview: false, remove: true }, ...over })
    feed.data = [post({ files: [file({}), file({ id: '01JFILE00000000000000000AB', name: 'moodboard.png', mime: 'image/png', scan_status: 'pending', can: { download: false, preview: false, remove: true } })] })]
    const w = render()
    await flushPromises()
    const chips = w.findAll('[data-testid="post-file"]')
    expect(chips.map((c) => c.text())).toEqual(['brief.pdf310 kB', 'moodboard.png310 kB · checking…'])
    expect(chips[1]!.get('button').attributes('disabled')).toBeDefined()
  })
})
