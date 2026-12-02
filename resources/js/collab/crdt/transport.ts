import { requestJson } from '@/http'

/**
 * M7.10 (ADR-0024): the REST side of shared editing — /api/v1/w/{slug}/crdt/{subject}/{id}. Updates
 * travel as base64; the server never reads them, it orders (seq), bounds and keeps them.
 */
export type CrdtSubject = 'task_description' | 'doc'

export interface CrdtSnapshot {
  upto_seq: number
  state: string
}

export interface CrdtSlice {
  epoch: number
  /** The last seq handed out for the subject (all epochs). */
  seq: number
  snapshot: CrdtSnapshot | null
  updates: { seq: number; update: string }[]
  more: boolean
}

export interface CrdtState extends CrdtSlice {
  subject: CrdtSubject
  id: string
  can_edit: boolean
  snapshot_due: boolean
  canonical: { description: Record<string, unknown> | null; version: number; description_version: number } | null
}

export interface CrdtAppended {
  seq: number
  epoch: number
  snapshot_due: boolean
}

export interface CrdtTransport {
  state(): Promise<CrdtState>
  pull(epoch: number, after: number): Promise<CrdtSlice>
  /** ifEmpty: only into an empty epoch (the seed) — else 409 crdt_not_empty. */
  append(epoch: number, clientUpdateId: string, update: Uint8Array, ifEmpty?: boolean): Promise<CrdtAppended>
  snapshot(epoch: number, uptoSeq: number, state: Uint8Array): Promise<void>
  checkpoint(epoch: number, seq: number, description: Record<string, unknown>): Promise<{ version: number; description_version: number; checkpoint_seq: number }>
  /** The shared state of this epoch cannot be loaded: a new epoch from the canonical text (editors). */
  reset(epoch: number): Promise<number>
}

export function toBase64(bytes: Uint8Array): string {
  let binary = ''
  for (let i = 0; i < bytes.length; i += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000))
  }
  return btoa(binary)
}

export function fromBase64(text: string): Uint8Array {
  const binary = atob(text)
  const bytes = new Uint8Array(binary.length)
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i)
  return bytes
}

/** The real transport: same-origin JSON with the session and CSRF token (http.ts). */
export function httpTransport(workspaceSlug: string, subject: CrdtSubject, id: string): CrdtTransport {
  const base = `/api/v1/w/${encodeURIComponent(workspaceSlug)}/crdt/${subject}/${encodeURIComponent(id)}`
  return {
    state: async () => (await requestJson<{ data: CrdtState }>('GET', base)).data,
    pull: async (epoch, after) => (await requestJson<{ data: CrdtSlice }>('GET', `${base}/updates?epoch=${epoch}&after=${after}`)).data,
    append: async (epoch, clientUpdateId, update, ifEmpty) =>
      (await requestJson<{ data: CrdtAppended }>('POST', `${base}/updates`, { epoch, client_update_id: clientUpdateId, update: toBase64(update), ...(ifEmpty ? { if_empty: true } : {}) })).data,
    snapshot: async (epoch, uptoSeq, state) => {
      await requestJson('POST', `${base}/snapshots`, { epoch, upto_seq: uptoSeq, state: toBase64(state) })
    },
    checkpoint: async (epoch, seq, description) =>
      (await requestJson<{ data: { version: number; description_version: number; checkpoint_seq: number } }>('POST', `${base}/checkpoint`, { epoch, seq, description })).data,
    reset: async (epoch) => (await requestJson<{ data: { epoch: number } }>('POST', `${base}/reset`, { epoch })).data.epoch,
  }
}
