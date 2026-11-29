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
let meta: object | undefined
/** The stand-in PUT: 'ok' uploads at once, 'network' drops the connection, 'hold' waits (to cancel). */
let putMode: 'ok' | 'network' | 'hold' = 'ok'
let aborted = 0

beforeEach(() => {
  listed = [file('A'), file('B', { scan_status: 'infected', can: { download: false, preview: false, remove: true } })]
  calls = []
  puts = []
  startAnswer = null
  meta = undefined
  putMode = 'ok'
  aborted = 0
  useToast().clear()
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push([init.method ?? 'GET', url])
    const json = (b: unknown, s = 200) => new Response(JSON.stringify(b), { status: s })
    if (url.endsWith('/files') && (init.method ?? 'GET') === 'GET') return json({ data: listed, ...(meta ? { meta } : {}) })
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
    onabort: null | (() => void) = null
    abort() {
      aborted++
      this.onabort?.()
    }
    send() {
      puts.push(this.url)
      if (putMode === 'hold') return this.upload.onprogress?.({ lengthComputable: true, loaded: 2_400_000, total: 3_800_000 })
      if (putMode === 'network') return void setTimeout(() => this.onerror?.(), 0)
      this.upload.onprogress?.({ lengthComputable: true, loaded: 1, total: 1 })
      setTimeout(() => this.onload?.(), 0)
    }
  })
})
afterEach(() => vi.unstubAllGlobals())

async function settle() {
  for (let i = 0; i < 3; i++) {
    await flushPromises()
    await new Promise((r) => setTimeout(r, 0))
  }
}
async function pick(w: ReturnType<typeof render>, f: File) {
  const input = w.find('input[type="file"]')
  Object.defineProperty(input.element, 'files', { value: [f], configurable: true })
  await input.trigger('change')
  await settle()
}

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
    // B10 state 4: the row stays, in error, with the reason (Figma 134:15581).
    expect(w.get('.file.is-failed').text()).toContain('This workspace has no storage left for it.')
  })

  it('B10 state 4: a dropped connection is a row in error + a danger toast, both with Retry', async () => {
    putMode = 'network'
    const w = render()
    await flushPromises()
    await pick(w, new File(['hero'], 'hero-v3.png', { type: 'image/png' }))
    const row = w.get('.file.is-failed')
    expect(row.text()).toContain('hero-v3.png')
    expect(row.text()).toContain('Upload failed — the connection dropped. Nothing was saved.')
    const toast = useToast().toasts.at(-1)!
    expect(toast).toMatchObject({ variant: 'error', title: '“hero-v3.png” was not attached' })
    expect(toast.action?.label).toBe('Retry')

    putMode = 'ok'
    await row.get('[data-testid="upload-retry"]').trigger('click')
    await settle()
    expect(w.find('.file.is-failed').exists()).toBe(false)
    expect(calls.filter(([m, u]) => m === 'POST' && u.endsWith('/complete'))).toHaveLength(1)
  })

  it('B10 state 2: shows the progress and cancels an upload with ×', async () => {
    putMode = 'hold'
    const w = render()
    await flushPromises()
    await pick(w, new File(['x'], 'hero-v3.png', { type: 'image/png' }))
    const row = w.get('.file.is-uploading')
    expect(row.text()).toContain('63%')
    await row.get('[aria-label="Cancel the upload of hero-v3.png"]').trigger('click')
    await settle()
    expect(aborted).toBe(1)
    expect(w.find('.file.is-uploading').exists()).toBe(false)
    expect(w.find('.file.is-failed').exists()).toBe(false)
    expect(calls.some(([, u]) => u.endsWith('/complete'))).toBe(false)
  })

  it('B10 state 1: an empty task offers the drop zone', async () => {
    listed = []
    const w = render()
    await flushPromises()
    expect(w.get('.att__zone').text()).toContain('Drop files here or browse')
    expect(w.get('.att__zone').text()).toContain('Scanned for malware before preview')
  })

  it('B10 state 3: storage not set up — says so, Attach is off, a drop explains instead of failing', async () => {
    meta = { uploads_available: false }
    listed = []
    const w = render()
    await flushPromises()
    expect(w.get('[role="status"]').text()).toContain('Attachments are not available yet')
    expect(w.get('[role="status"]').text()).toContain('File storage is not set up on this server yet.')
    const attach = w.get('[data-testid="attach-files"]')
    expect(attach.attributes('aria-disabled')).toBe('true')
    expect(attach.attributes('title')).toBe('File storage is not set up on this server yet.')
    expect(w.find('input[type="file"]').exists()).toBe(false)
    expect(w.find('.att__zone').exists()).toBe(false)

    const drop = new Event('drop', { bubbles: true, cancelable: true }) as DragEvent
    Object.defineProperty(drop, 'dataTransfer', { value: { files: [new File(['x'], 'a.txt')] } })
    w.get('.att').element.dispatchEvent(drop)
    await flushPromises()
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'warning', title: 'Attachments are not available yet', description: 'File storage is not set up on this server yet.' })
    expect(calls.some(([m]) => m === 'POST')).toBe(false)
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
