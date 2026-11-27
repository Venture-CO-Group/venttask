import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import TaskAttachments from './TaskAttachments.vue'

enableAutoUnmount(afterEach)
const file = (id: string, over: object = {}) => ({
  id, name: `${id}.pdf`, mime: 'application/pdf', bytes: 2048, scan_status: 'unscanned', uploaded_by: { sub: 'me', name: 'Me' },
  created_at: '2026-11-27T08:00:00Z', can: { download: true, preview: false, remove: true }, ...over,
})
let listed: object[] = []
let calls: [string, string][] = []
let startAnswer: Response | null = null
let puts: string[] = []

beforeEach(() => {
  listed = [file('A'), file('B', { scan_status: 'infected', can: { download: false, preview: false, remove: true } })]
  calls = []
  puts = []
  startAnswer = null
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push([init.method ?? 'GET', url])
    const json = (b: unknown, s = 200) => new Response(JSON.stringify(b), { status: s })
    if (url.endsWith('/files') && (init.method ?? 'GET') === 'GET') return json({ data: listed })
    if (url.endsWith('/files') && init.method === 'POST') return startAnswer ?? json({ data: { id: 'N' }, upload: { url: 'https://storage.test/put', method: 'PUT', headers: { 'Content-Type': 'text/plain' }, expires_at: '' } }, 201)
    if (url.endsWith('/complete')) return json({ data: file('N') })
    if (init.method === 'DELETE') return json({ undo_token: 'tok' })
    return json({})
  }))
  // The presigned PUT: a stand-in XMLHttpRequest that "uploads" at once.
  vi.stubGlobal('XMLHttpRequest', class {
    upload = { onprogress: null as null | ((e: { lengthComputable: boolean; loaded: number; total: number }) => void) }
    status = 200
    onload: null | (() => void) = null
    onerror: null | (() => void) = null
    private url = ''
    open(_m: string, url: string) { this.url = url }
    setRequestHeader() {}
    send() {
      puts.push(this.url)
      this.upload.onprogress?.({ lengthComputable: true, loaded: 1, total: 1 })
      setTimeout(() => this.onload?.(), 0)
    }
  })
})
afterEach(() => vi.unstubAllGlobals())

function render() {
  return mount(TaskAttachments, {
    attachTo: document.body,
    props: { slug: 'alpha', taskId: 'T', canAttach: true, locale: 'en' },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}

describe('TaskAttachments (spec 9)', () => {
  it('lists files with their scan state; an infected one cannot be downloaded', async () => {
    const w = render()
    await flushPromises()
    expect(w.findAll('.file__badge').map((b) => b.text())).toEqual(['Not scanned yet', 'Infected'])
    expect(w.findAll('.file__link').map((b) => b.text())).toEqual(['A.pdf'])
  })

  it('puts the bytes at the presigned URL, then completes and lists it', async () => {
    const w = render()
    await flushPromises()
    const input = w.find('input[type="file"]')
    Object.defineProperty(input.element, 'files', { value: [new File(['hello'], 'hello.txt', { type: 'text/plain' })] })
    await input.trigger('change')
    await flushPromises()
    await new Promise((r) => setTimeout(r, 0))
    await flushPromises()
    expect(puts).toEqual(['https://storage.test/put'])
    expect(calls).toContainEqual(['POST', '/api/v1/w/alpha/files/N/complete'])
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'success', title: '“hello.txt” attached' })
  })

  it('says why a file was refused (402 over the quota), never silently', async () => {
    startAnswer = new Response(JSON.stringify({ message: 'x', code: 'storage_quota_exceeded' }), { status: 402 })
    const w = render()
    await flushPromises()
    const input = w.find('input[type="file"]')
    Object.defineProperty(input.element, 'files', { value: [new File(['x'], 'big.zip')] })
    await input.trigger('change')
    await flushPromises()
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: '“big.zip” was not attached', description: 'This workspace has no storage left for it.' })
    expect(puts).toEqual([])
    expect(w.findAll('.is-uploading')).toHaveLength(0)
  })

  it('removes at once and offers Undo', async () => {
    const w = render()
    await flushPromises()
    await w.find('[aria-label="Remove A.pdf"]').trigger('click')
    expect(w.text()).not.toContain('A.pdf')
    await flushPromises()
    expect(useToast().toasts.some((t) => t.variant === 'undo')).toBe(true)
  })
})
