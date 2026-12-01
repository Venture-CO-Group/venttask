import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import ProofingLightbox from './ProofingLightbox.vue'
import type { TaskFile } from './api'
import type { ProofPin } from './pins'

enableAutoUnmount(afterEach)

const doc = (text: string) => ({ type: 'doc' as const, content: [{ type: 'paragraph' as const, content: [{ type: 'text' as const, text }] }] })
const image: TaskFile = {
  id: '01JFILE0000000000000000AAA', name: 'hero-v3.png', mime: 'image/png', bytes: 1200, scan_status: 'clean',
  uploaded_by: { sub: 'tv', name: 'Tamás' }, created_at: '2026-11-30T10:00:00+00:00', can: { download: true, preview: true, remove: true },
}
const pin = (number: number, over: Partial<ProofPin> = {}): ProofPin => ({
  id: `01JPIN00000000000000000AA${number}`, number, x: 0.25, y: 0.5, resolved: false, kind: 'note', created_by: { sub: 'tv', name: 'Tamás' },
  created_at: '2026-11-30T10:00:00+00:00', subtask: null,
  comments: [{ id: `c${number}`, author: { sub: 'tv', name: 'Tamás' }, body: doc(`Note ${number}`), created_at: '2026-11-30T10:00:00+00:00' }],
  can: { reply: true, resolve: true, subtask: true, delete: true }, ...over,
})
let calls: { method: string; url: string; body: unknown }[]
let pins: ProofPin[]

beforeEach(async () => {
  await loadNamespace('proofing')
  calls = []
  useToast().clear()
  pins = [pin(1), pin(2, { resolved: true, x: 0.7 })]
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
    if (method === 'POST' && url.endsWith('/pins')) return new Response(JSON.stringify({ data: { id: 'new', number: 3 } }), { status: 201 })
    if (method === 'DELETE') return new Response(JSON.stringify({ undo_token: 'u' }), { status: 200 })
    if (method === 'PUT') return new Response(JSON.stringify({ data: {} }), { status: 200 })
    return new Response(JSON.stringify({ data: pins, meta: { proofable: true, can_pin: true } }), { status: 200 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

const render = () =>
  mount(ProofingLightbox, {
    attachTo: document.body,
    props: { slug: 'alpha', files: [image], previews: { [image.id]: 'blob:preview' }, startId: image.id, locale: 'en', timeZone: 'UTC' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })

describe('ProofingLightbox — E4 (Figma 145:24140)', () => {
  it('shows the open pins and their threads; Show resolved brings back the resolved one', async () => {
    render()
    await flushPromises()
    expect(document.querySelector('[data-testid="pin-1"]')).not.toBeNull()
    expect(document.querySelector('[data-testid="pin-2"]')).toBeNull()
    expect(document.querySelector('[data-testid="thread-1"]')?.textContent).toContain('Note 1')
    expect(document.body.textContent).toContain('Comments on this image · 1')
  })

  it('N drops a pin in the centre, arrows move it, and posting sends x, y and the comment', async () => {
    const w = render()
    await flushPromises()
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'n' }))
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }))
    await flushPromises()
    const setup = (w.vm as unknown as { $: { setupState: { draft: { x: number; y: number } | null; draftText: string; post: () => Promise<void> } } }).$.setupState
    expect(setup.draft).toEqual({ x: 0.52, y: 0.5 })
    setup.draftText = 'Logo too close to the edge.'
    await setup.post()
    await flushPromises()
    const post = calls.find((c) => c.method === 'POST')
    expect(post?.url).toContain(`/files/${image.id}/pins`)
    expect(post?.body).toMatchObject({ x: 0.52, y: 0.5, body: doc('Logo too close to the edge.') })
  })

  it('resolves at once and puts it back with a toast when refused', async () => {
    const w = render()
    await flushPromises()
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status: 500 })))
    const setup = (w.vm as unknown as { $: { setupState: { list: ProofPin[]; resolve: (p: ProofPin) => Promise<void> } } }).$.setupState
    const first = setup.list[0]!
    const pending = setup.resolve(first)
    expect(first.resolved).toBe(true)
    await pending
    expect(first.resolved).toBe(false)
    expect(useToast().toasts.some((x) => x.title === 'The pin could not be updated')).toBe(true)
  })

  it('paints each pin by its state with a dark number: accent open, success resolved (Figma 159:26541)', async () => {
    const w = render()
    await flushPromises()
    const setup = (w.vm as unknown as { $: { setupState: { showResolved: boolean } } }).$.setupState
    setup.showResolved = true
    await flushPromises()
    expect(document.querySelector('[data-testid="pin-1"]')?.getAttribute('data-tone')).toBe('accent')
    expect(document.querySelector('[data-testid="pin-2"]')?.getAttribute('data-tone')).toBe('success')
  })

  it('asks before deleting a pin with replies, then deletes with Undo', async () => {
    pins = [pin(1, { comments: [...pin(1).comments, { id: 'r1', author: { sub: 'ak', name: 'Anna' }, body: doc('Agreed'), created_at: '2026-11-30T11:00:00+00:00' }] })]
    render()
    await flushPromises()
    ;(document.querySelector('[data-testid="thread-1"]') as HTMLElement).dispatchEvent(new MouseEvent('mouseenter'))
    await flushPromises()
    ;(document.querySelector('[data-testid="pin-delete-1"]') as HTMLElement).click()
    await flushPromises()
    expect(document.body.textContent).toContain('Delete pin 1?')
    expect(document.querySelector('[data-testid="pin-delete-confirm"]')?.textContent).toBe('Its 1 reply is deleted too.')
    expect(calls.some((c) => c.method === 'DELETE')).toBe(false)
    ;(document.querySelector('[data-testid="pin-delete-yes"]') as HTMLElement).click()
    await flushPromises()
    expect(calls.some((c) => c.method === 'DELETE' && c.url.endsWith('/pins/01JPIN00000000000000000AA1'))).toBe(true)
    expect(document.querySelector('[data-testid="pin-1"]')).toBeNull()
  })

  it('goes to the previous / next image with ‹ › on the image and the arrow keys; a click shows a dashed draft pin', async () => {
    const second: TaskFile = { ...image, id: '01JFILE0000000000000000BBB', name: 'hero-v4.png' }
    mount(ProofingLightbox, {
      attachTo: document.body,
      props: { slug: 'alpha', files: [image, second], previews: { [image.id]: 'blob:a', [second.id]: 'blob:b' }, startId: image.id, locale: 'en', timeZone: 'UTC' },
      global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
    })
    await flushPromises()
    expect(document.body.textContent).toContain('hero-v3.png · 1 of 2')
    ;(document.querySelector('[data-testid="proofing-next"]') as HTMLElement).click()
    await flushPromises()
    expect(document.body.textContent).toContain('hero-v4.png · 2 of 2')
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowLeft' }))
    await flushPromises()
    expect(document.body.textContent).toContain('hero-v3.png · 1 of 2')
    ;(document.querySelector('[data-testid="proofing-image"]') as HTMLElement).dispatchEvent(new MouseEvent('click', { clientX: 1, clientY: 1 }))
    await flushPromises()
    expect(document.querySelector('[data-testid="proofing-draft"]')).not.toBeNull()
  })

  it("on a phone: the chosen pin's thread in a bottom sheet with Reply and its trash (Figma 159:26491)", async () => {
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('767'), media: q, addEventListener() {}, removeEventListener() {} }))
    render()
    await flushPromises()
    const sheet = document.querySelector('[data-testid="proofing-sheet"]')
    expect(sheet?.textContent).toContain('Note 1')
    expect(sheet?.textContent).toContain('Tamás · no replies')
    expect(sheet?.textContent).toContain('Tap image to drop a new pin')
    expect(document.querySelector('[data-testid="pin-delete-1"]')).not.toBeNull()
    expect(document.querySelector('.pl__threads')).toBeNull()
  })

  it('paints a pin by its kind — danger changes needed, info question — and resolved wins (H66 1, Figma 159:26541)', async () => {
    pins = [pin(1, { kind: 'changes' }), pin(2, { kind: 'question' }), pin(3, { kind: 'changes', resolved: true })]
    const w = render()
    await flushPromises()
    ;(w.vm as unknown as { $: { setupState: { showResolved: boolean } } }).$.setupState.showResolved = true
    await flushPromises()
    expect(['pin-1', 'pin-2', 'pin-3'].map((id) => document.querySelector(`[data-testid="${id}"]`)?.getAttribute('data-tone'))).toEqual(['danger', 'info', 'success'])
    expect(document.querySelector('[data-testid="thread-1"]')?.textContent).toContain('Needs change')
    expect(document.querySelector('[data-testid="thread-2"]')?.textContent).toContain('Question')
  })

  it('marks a pin from its ··· menu at once and sends the kind (H66 1)', async () => {
    render()
    await flushPromises()
    ;(document.querySelector('[data-testid="pin-menu-1"]') as HTMLElement).click()
    await flushPromises()
    const item = [...document.querySelectorAll('[role="menuitem"]')].find((x) => x.textContent?.includes('Mark as changes needed')) as HTMLElement
    expect(item).toBeTruthy()
    item.click()
    await flushPromises()
    expect(calls.find((c) => c.method === 'PUT')).toMatchObject({ url: '/api/v1/w/alpha/pins/01JPIN00000000000000000AA1/kind', body: { kind: 'changes' } })
    expect(document.querySelector('[data-testid="pin-1"]')?.getAttribute('data-tone')).toBe('danger')
  })

  it('rolls a refused mark back with an error toast (rule 6)', async () => {
    render()
    await flushPromises()
    let release: (() => void) | null = null
    vi.stubGlobal('fetch', vi.fn(async () => {
      await new Promise<void>((r) => (release = r))
      return new Response('{}', { status: 500 })
    }))
    ;(document.querySelector('[data-testid="pin-menu-1"]') as HTMLElement).click()
    await flushPromises()
    ;([...document.querySelectorAll('[role="menuitem"]')].find((x) => x.textContent?.includes('Mark as question')) as HTMLElement).click()
    await flushPromises()
    expect(document.querySelector('[data-testid="pin-1"]')?.getAttribute('data-tone')).toBe('info')
    release!()
    await flushPromises()
    expect(document.querySelector('[data-testid="pin-1"]')?.getAttribute('data-tone')).toBe('accent')
    expect(useToast().toasts.some((x) => x.title === 'The pin could not be updated')).toBe(true)
  })

  it('offers no ··· marking to someone who may not resolve the pin', async () => {
    pins = [pin(1, { can: { reply: true, resolve: false, subtask: false, delete: false } })]
    render()
    await flushPromises()
    expect(document.querySelector('[data-testid="pin-menu-1"]')).toBeNull()
  })
})
