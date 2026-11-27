import { idempotencyKey, requestJson } from '@/http'

/** M2.2: files on a task (spec 9). The bytes go straight to storage through presigned URLs. */
export interface TaskFile {
  id: string
  name: string
  mime: string
  bytes: number
  scan_status: 'pending' | 'clean' | 'infected' | 'unscanned'
  uploaded_by: { sub: string; name: string }
  created_at: string
  can: { download: boolean; preview: boolean; remove: boolean }
}

export interface StartedUpload {
  data: { id: string }
  upload: { url: string; method: 'PUT'; headers: Record<string, string>; expires_at: string }
}

export function filesApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}`
  return {
    list: (taskId: string) => requestJson<{ data: TaskFile[] }>('GET', `${base}/tasks/${taskId}/files`),
    start: (taskId: string, file: { name: string; mime: string; bytes: number }) => requestJson<StartedUpload>('POST', `${base}/tasks/${taskId}/files`, file, idempotencyKey()),
    complete: (id: string) => requestJson<{ data: TaskFile }>('POST', `${base}/files/${id}/complete`),
    download: (id: string) => requestJson<{ url: string }>('GET', `${base}/files/${id}/download`),
    preview: (id: string) => requestJson<{ url: string }>('GET', `${base}/files/${id}/preview`),
    remove: (id: string) => requestJson<{ undo_token: string }>('DELETE', `${base}/files/${id}`),
  }
}

/**
 * PUTs the bytes to the presigned URL with progress (fetch has none). Resolves when storage took
 * them; rejects on a network error or a refusal. The URL is the only thing that leaves the page.
 */
export function putWithProgress(upload: StartedUpload['upload'], file: Blob, onProgress: (share: number) => void): Promise<void> {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open(upload.method, upload.url)
    for (const [name, value] of Object.entries(upload.headers)) xhr.setRequestHeader(name, value)
    xhr.upload.onprogress = (event) => event.lengthComputable && onProgress(event.loaded / event.total)
    xhr.onload = () => (xhr.status >= 200 && xhr.status < 300 ? resolve() : reject(new Error(`upload ${xhr.status}`)))
    xhr.onerror = () => reject(new Error('upload network'))
    xhr.send(file)
  })
}
