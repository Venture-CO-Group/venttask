import { inject, reactive, type InjectionKey } from 'vue'
import { HttpError } from '@/http'
import { putWithProgress, UploadError, filesApi } from '@/files/api'
import type { DocFileState, DocsApi } from '@/docs/api'

/**
 * M7.2 (c), Figma 167:26654 dev notes 3–4: the files a project doc refers to. The page's JSON holds
 * only file ids; the states (uploading → scanning → clean / infected; removed; not available) come
 * from the server for this reader and are asked for in batches. While one is being uploaded or
 * scanned it is asked for again every few seconds. A preview URL is short-lived and asked for only
 * for a clean file; a download is always an attachment (rule 9).
 */
export interface DocFilesContext {
  /** The state of a file (undefined until the first answer). */
  state: (id: string) => DocFileState | undefined
  /** An upload under way from this page: 0–1. */
  progress: (id: string) => number | null
  /** Ask the server what this file is (batched). */
  want: (id: string) => void
  previewUrl: (id: string) => Promise<string | null>
  download: (id: string) => Promise<void>
  locale: string
}

export const DOC_FILES: InjectionKey<DocFilesContext> = Symbol('docFiles')

export function useDocFiles(): DocFilesContext | null {
  return inject(DOC_FILES, null)
}

export const DOC_MAX_MB = 50
/** An image's alt text, at most this long (RichText::ALT_MAX). */
export const ALT_MAX = 200
export const DOC_MAX_FILES = 20
const POLL_MS = 3000
const POLL_ROUNDS = 60
const PREVIEW_TTL_MS = 4 * 60 * 1000

export interface UploadHooks {
  /** The file has an id: put its node on the page now (optimistic, rule 6). */
  inserted?: (id: string) => void
  /** It did not make it: take the node off again. */
  failed?: (id: string) => void
}

export type UploadRefusal = { code: string; name: string }

export function createDocFiles(
  slug: string,
  api: () => DocsApi,
  docId: () => string | null,
  locale: string,
  onRefused: (refusal: UploadRefusal) => void,
  onDownloadFailed: (infected: boolean) => void,
): DocFilesContext & { upload: (file: File, hooks?: UploadHooks) => Promise<string | null>; reset: () => void } {
  const states = reactive(new Map<string, DocFileState>())
  const progress = reactive(new Map<string, number>())
  const previews = new Map<string, { url: string; at: number }>()
  let pending = new Set<string>()
  let scheduled = false
  let timer: ReturnType<typeof setTimeout> | null = null
  let rounds = 0
  const files = filesApi(slug)

  async function flush(): Promise<void> {
    scheduled = false
    const doc = docId()
    const ids = [...pending].slice(0, 50)
    pending = new Set([...pending].slice(50))
    if (!doc || ids.length === 0) return
    try {
      const { data } = await api().files(doc, ids)
      for (const row of data) if (!progress.has(row.id)) states.set(row.id, row)
    } catch {
      // A failed lookup leaves the placeholder as it was; the next poll (or open) asks again.
    }
    if (pending.size) schedule()
    poll()
  }

  function schedule(): void {
    if (scheduled) return
    scheduled = true
    queueMicrotask(() => void flush())
  }

  function poll(): void {
    if (timer) return
    const waiting = [...states.values()].filter((s) => (s.state === 'scanning' || s.state === 'uploading') && !progress.has(s.id)).map((s) => s.id)
    if (waiting.length === 0 || rounds >= POLL_ROUNDS) return
    timer = setTimeout(() => {
      timer = null
      rounds++
      for (const id of waiting) pending.add(id)
      schedule()
    }, POLL_MS)
  }

  function want(id: string): void {
    if (states.has(id) || progress.has(id)) return
    pending.add(id)
    schedule()
  }

  async function previewUrl(id: string): Promise<string | null> {
    const cached = previews.get(id)
    if (cached && Date.now() - cached.at < PREVIEW_TTL_MS) return cached.url
    if (states.get(id)?.state !== 'clean' || !states.get(id)?.preview) return null
    try {
      const { url } = await files.preview(id)
      previews.set(id, { url, at: Date.now() })
      return url
    } catch {
      return null
    }
  }

  async function download(id: string): Promise<void> {
    try {
      const { url } = await files.download(id)
      window.location.assign(url) // an attachment: the page stays where it is
    } catch (error) {
      onDownloadFailed(error instanceof HttpError && error.code === 'file_infected')
    }
  }

  /** Start (presigned), PUT with progress, complete — then the scan decides (polled). */
  async function upload(file: File, hooks: UploadHooks = {}): Promise<string | null> {
    const doc = docId()
    if (!doc) return null
    if (file.size > DOC_MAX_MB * 1024 * 1024) {
      onRefused({ code: 'doc_file_too_large', name: file.name })
      return null
    }
    const mime = file.type || 'application/octet-stream'
    let id: string
    let started
    try {
      started = await api().startFile(doc, { name: file.name, mime, bytes: file.size })
      id = started.data.id
    } catch (error) {
      onRefused({ code: error instanceof HttpError ? error.code ?? '' : '', name: file.name })
      return null
    }
    states.set(id, { id, state: 'uploading', name: file.name, mime, bytes: file.size })
    progress.set(id, 0)
    hooks.inserted?.(id)
    try {
      await putWithProgress(started.upload, file, (loaded, total) => progress.set(id, total ? loaded / total : 0))
      const { data } = await files.complete(id)
      progress.delete(id)
      states.set(id, { id, state: data.scan_status === 'clean' ? 'clean' : data.scan_status === 'infected' ? 'infected' : 'scanning', name: data.name, mime: data.mime, bytes: data.bytes, preview: data.can.preview })
      rounds = 0
      if (states.get(id)?.state === 'scanning') {
        pending.add(id)
        schedule()
      }
      return id
    } catch (error) {
      progress.delete(id)
      states.delete(id)
      hooks.failed?.(id)
      onRefused({ code: error instanceof UploadError ? `upload_${error.kind}` : error instanceof HttpError ? error.code ?? '' : '', name: file.name })
      return null
    }
  }

  function reset(): void {
    states.clear()
    progress.clear()
    previews.clear()
    pending.clear()
    rounds = 0
    if (timer) clearTimeout(timer)
    timer = null
  }

  return {
    state: (id) => states.get(id),
    progress: (id) => progress.get(id) ?? null,
    want,
    previewUrl,
    download,
    upload,
    reset,
    locale,
  }
}
