import { idempotencyKey, requestJson } from '@/http'
import type { DriveLink, DriveMeta } from './drive/api'

/** M2.2: files on a task (spec 9). The bytes go straight to storage through presigned URLs. */
export interface TaskFile {
  id: string
  name: string
  mime: string
  bytes: number
  scan_status: 'pending' | 'clean' | 'infected' | 'unscanned'
  uploaded_by: { sub: string; name: string }
  created_at: string
  /** M6.6 E3: 'form' — sent with a public form; it opens only once the scan says clean. */
  origin?: 'form' | 'email' | null
  can: { download: boolean; preview: boolean; remove: boolean }
}

export interface StartedUpload {
  data: { id: string }
  upload: { url: string; method: 'PUT'; headers: Record<string, string>; expires_at: string }
}

export function filesApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    /** meta.uploads_available (M6.0 B10): false while this box has no (complete) file store. */
    list: (taskId: string) => requestJson<{ data: TaskFile[]; drive_links?: DriveLink[]; meta?: { uploads_available?: boolean; drive?: DriveMeta } }>('GET', `${base}/tasks/${taskId}/files`),
    start: (taskId: string, file: { name: string; mime: string; bytes: number }) => requestJson<StartedUpload>('POST', `${base}/tasks/${taskId}/files`, file, idempotencyKey()),
    complete: (id: string) => requestJson<{ data: TaskFile }>('POST', `${base}/files/${id}/complete`),
    download: (id: string) => requestJson<{ url: string }>('GET', `${base}/files/${id}/download`),
    preview: (id: string) => requestJson<{ url: string }>('GET', `${base}/files/${id}/preview`),
    remove: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/files/${id}`),
  }
}

/** Why the PUT to storage did not finish: the connection, the store's refusal, or a cancel (×). */
export class UploadError extends Error {
  constructor(readonly kind: 'network' | 'refused' | 'aborted') {
    super(`upload ${kind}`)
  }
}

/**
 * PUTs the bytes to the presigned URL with progress (fetch has none). Resolves when storage took
 * them; rejects with an UploadError on a network error, a refusal or a cancel (the signal). The URL
 * is the only thing that leaves the page.
 */
export function putWithProgress(upload: StartedUpload['upload'], file: Blob, onProgress: (loaded: number, total: number) => void, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open(upload.method, upload.url)
    for (const [name, value] of Object.entries(upload.headers)) xhr.setRequestHeader(name, value)
    xhr.upload.onprogress = (event) => event.lengthComputable && onProgress(event.loaded, event.total)
    xhr.onload = () => (xhr.status >= 200 && xhr.status < 300 ? resolve() : reject(new UploadError('refused')))
    xhr.onerror = () => reject(new UploadError('network'))
    xhr.onabort = () => reject(new UploadError('aborted'))
    signal?.addEventListener('abort', () => xhr.abort(), { once: true })
    xhr.send(file)
  })
}
