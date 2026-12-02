import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { createI18n, I18N_KEY, loadNamespace } from '@/i18n'
import { docsApi } from '@/docs/api'
import DocImage from './DocImage.vue'
import DocAttachment from './DocAttachment.vue'
import RichTextView from './RichTextView.vue'
import { DOC_FILES, createDocFiles, type UploadRefusal } from './docFiles'

/* M7.2 (c) — images and attachments on a doc (Figma 167:26654 dev notes 3–4). */
enableAutoUnmount(afterEach)
beforeAll(() => loadNamespace('msgdocs'))

const ids = { clean: '01JF000000000000000000000A', infected: '01JF000000000000000000000B', scanning: '01JF000000000000000000000C', removed: '01JF000000000000000000000D', gone: '01JF000000000000000000000E', pdf: '01JF000000000000000000000F' }
const states = [
  { id: ids.clean, state: 'clean', name: 'hero.png', mime: 'image/png', bytes: 2048, preview: true },
  { id: ids.infected, state: 'infected', name: 'invoice.zip', mime: 'application/zip', bytes: 10 },
  { id: ids.scanning, state: 'scanning', name: 'budget.xlsx', mime: 'application/vnd.ms-excel', bytes: 10 },
  { id: ids.removed, state: 'removed' },
  { id: ids.gone, state: 'unavailable' },
  { id: ids.pdf, state: 'clean', name: 'brief-v3.pdf', mime: 'application/pdf', bytes: 2_516_582, preview: false },
]
let calls: { method: string; url: string; body: unknown }[]
let putFails = false

class FakeXhr {
  upload: { onprogress: ((e: { lengthComputable: boolean; loaded: number; total: number }) => void) | null } = { onprogress: null }
  onload: (() => void) | null = null
  onerror: (() => void) | null = null
  onabort: (() => void) | null = null
  status = 200
  open() {}
  setRequestHeader() {}
  send() {
    queueMicrotask(() => {
      this.upload.onprogress?.({ lengthComputable: true, loaded: 5, total: 10 })
      if (putFails) this.onerror?.()
      else this.onload?.()
    })
  }
}

beforeEach(() => {
  calls = []
  putFails = false
  vi.stubGlobal('XMLHttpRequest', FakeXhr)
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET'
    calls.push({ method, url, body: init?.body ? JSON.parse(String(init.body)) : null })
    if (url.includes('/docs/D1/files?ids=')) {
      const wanted = new URL(url, 'http://x').searchParams.get('ids')!.split(',')
      return new Response(JSON.stringify({ data: states.filter((s) => wanted.includes(s.id)) }), { status: 200 })
    }
    if (url.endsWith('/preview')) return new Response(JSON.stringify({ url: 'https://store.test/thumb.jpg' }), { status: 200 })
    if (url.endsWith('/download')) return new Response(JSON.stringify({ url: 'https://store.test/file?disposition=attachment' }), { status: 200 })
    if (method === 'POST' && url.endsWith('/docs/D1/files')) {
      const announced = JSON.parse(String(init?.body)) as { name: string }
      if (announced.name.endsWith('.exe')) return new Response(JSON.stringify({ message: 'x', errors: {}, code: 'file_type_blocked' }), { status: 422 })
      return new Response(JSON.stringify({ data: { id: '01JFNEW0000000000000000000' }, upload: { url: 'https://store.test/put', method: 'PUT', headers: {}, expires_at: '' } }), { status: 201 })
    }
    if (url.endsWith('/complete')) return new Response(JSON.stringify({ data: { id: '01JFNEW0000000000000000000', name: 'hero.png', mime: 'image/png', bytes: 10, scan_status: 'pending', can: { download: false, preview: false, remove: true } } }), { status: 200 })
    return new Response('{}', { status: 404 })
  }))
})
afterEach(() => vi.unstubAllGlobals())

function withFiles(child: () => ReturnType<typeof h>, refusals: UploadRefusal[] = []) {
  const files = createDocFiles('alpha', () => docsApi('alpha'), () => 'D1', 'en', (r) => refusals.push(r), () => undefined)
  const Host = defineComponent({
    setup() {
      return () => child()
    },
    provide: { [DOC_FILES as symbol]: files },
  })
  return { files, wrapper: mount(Host, { attachTo: document.body, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } }) }
}

describe('image node states (Figma 167:26654)', () => {
  it('asks for every file of the page in one batch and draws each state', async () => {
    const { wrapper } = withFiles(() => h('div', [ids.clean, ids.infected, ids.scanning, ids.removed, ids.gone].map((id) => h(DocImage, { file: id, alt: 'Homepage hero' }))))
    await flushPromises()
    expect(calls.filter((c) => c.url.includes('/files?ids='))).toHaveLength(1)
    await flushPromises()
    const nodes = wrapper.findAll('[data-testid="doc-image"]')
    expect(nodes.map((n) => n.attributes('data-state'))).toEqual(['clean', 'infected', 'scanning', 'removed', 'unavailable'])
    // A clean image shows its short-lived preview with its alt text; nothing else gets a URL.
    expect(nodes[0]!.get('img').attributes()).toMatchObject({ src: 'https://store.test/thumb.jpg', alt: 'Homepage hero' })
    expect(nodes[1]!.text()).toContain('File blocked')
    expect(nodes[1]!.find('img').exists()).toBe(false)
    expect(nodes[2]!.text()).toContain('Checking the file…')
    expect(nodes[3]!.text()).toContain('This file was removed')
    expect(nodes[4]!.text()).toContain('File not available')
    expect(calls.filter((c) => c.url.endsWith('/preview'))).toHaveLength(1)
  })

  it('is "not available" outside a doc (no file context)', () => {
    const w = mount(RichTextView, { props: { doc: { type: 'doc', content: [{ type: 'image', attrs: { file: ids.clean, alt: '' } }] } }, global: { provide: { [I18N_KEY as symbol]: createI18n('en') } } })
    expect(w.get('[data-testid="doc-image"]').attributes('data-state')).toBe('unavailable')
    expect(calls).toHaveLength(0)
  })
})

describe('attachment chip (dev note 4)', () => {
  it('shows name, type and size; downloads as an attachment; an infected one only says so', async () => {
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const { wrapper } = withFiles(() => h('div', [h(DocAttachment, { file: ids.pdf }), h(DocAttachment, { file: ids.infected })]))
    await flushPromises()
    await flushPromises()
    const chips = wrapper.findAll('[data-testid="doc-attachment"]')
    expect(chips[0]!.text()).toContain('brief-v3.pdf')
    expect(chips[0]!.text()).toContain('PDF · 2.4 MB')
    await chips[0]!.get('[data-testid="doc-attachment-download"]').trigger('click')
    await flushPromises()
    expect(assign).toHaveBeenCalledWith('https://store.test/file?disposition=attachment')
    expect(chips[1]!.text()).toContain('Blocked — failed the security scan')
    expect(chips[1]!.text()).toContain('Infected')
    expect(chips[1]!.find('[data-testid="doc-attachment-download"]').exists()).toBe(false)
  })
})

describe('upload (presigned PUT, then the scan)', () => {
  it('puts the node in at once with its progress, then waits for the scan', async () => {
    const { files } = withFiles(() => h('div'))
    const inserted: string[] = []
    const id = await files.upload(new File(['0123456789'], 'hero.png', { type: 'image/png' }), { inserted: (x) => inserted.push(x) })
    expect(inserted).toEqual(['01JFNEW0000000000000000000'])
    expect(id).toBe('01JFNEW0000000000000000000')
    expect(calls.find((c) => c.method === 'POST' && c.url.endsWith('/docs/D1/files'))?.body).toEqual({ name: 'hero.png', mime: 'image/png', bytes: 10 })
    expect(files.state(id!)?.state).toBe('scanning')
    expect(files.progress(id!)).toBeNull()
  })

  it('refuses a file over 50 MB before asking, a blocked type with its code, and takes the node off when the PUT fails', async () => {
    const refusals: UploadRefusal[] = []
    const { files } = withFiles(() => h('div'), refusals)
    const big = new File(['x'], 'big.mov')
    Object.defineProperty(big, 'size', { value: 50 * 1024 * 1024 + 1 })
    expect(await files.upload(big)).toBeNull()
    expect(await files.upload(new File(['x'], 'setup.exe'))).toBeNull()
    putFails = true
    const failed: string[] = []
    expect(await files.upload(new File(['x'], 'hero.png', { type: 'image/png' }), { inserted: () => undefined, failed: (x) => failed.push(x) })).toBeNull()
    expect(refusals.map((r) => r.code)).toEqual(['doc_file_too_large', 'file_type_blocked', 'upload_network'])
    expect(failed).toEqual(['01JFNEW0000000000000000000'])
    expect(calls.filter((c) => c.method === 'POST' && c.url.endsWith('/docs/D1/files'))).toHaveLength(2)
  })
})
