import * as Y from 'yjs'
import { yXmlFragmentToProsemirrorJSON } from '@tiptap/y-tiptap'
import { shallowRef, ref, type Ref, type ShallowRef } from 'vue'
import { HttpError } from '@/http'
import type { CrdtChannel, CrdtSignalMessage } from './channel'
import { fromBase64, type CrdtSlice, type CrdtState, type CrdtTransport } from './transport'

/**
 * M7.10 (ADR-0024): one Y.Doc kept in step with the server's CRDT log.
 * - Local changes are queued, merged and appended (each batch with its own client_update_id, so a
 *   retry after a lost answer is not applied twice); offline, they wait and go when the link is back.
 * - A signal (or a reconnect) makes it pull what came after the last seq it has.
 * - The server's epoch is the If-Match of the whole text: when the description changed another way,
 *   the session starts again from the canonical JSON (onReset) — what was typed after the last
 *   checkpoint is lost, the UI says so.
 * - A debounced checkpoint (5 s idle, blur, at the latest 30 s) sends the Tiptap JSON; the server
 *   validates it against the allowlist and makes it the description.
 */
export type CrdtStatus = 'loading' | 'synced' | 'syncing' | 'offline' | 'reconnecting' | 'error' | 'revoked' | 'unavailable'

/** Changes made by the server's log (never sent back). */
export const REMOTE = Symbol('crdt-remote')

/** The Yjs fragment Tiptap's Collaboration extension edits (its default field). */
export const FRAGMENT = 'default'

export interface CrdtSessionOptions {
  transport: CrdtTransport
  channel?: CrdtChannel
  /** Fills an empty epoch from the canonical description (deterministically: see seed.ts). */
  seed?: (doc: Y.Doc, canonical: CrdtState['canonical']) => void
  /** The Tiptap JSON to checkpoint (default: the Yjs fragment as ProseMirror JSON). */
  toJson?: (doc: Y.Doc) => Record<string, unknown>
  /** Largest batch to append (the server refuses more than 64 KB). */
  maxBytes?: number
  idleMs?: number
  maxWaitMs?: number
  /** Backoff after a failed send (ms), doubled up to 30 s. */
  retryMs?: number
}

export interface CrdtSession {
  doc: ShallowRef<Y.Doc>
  status: Ref<CrdtStatus>
  canEdit: Ref<boolean>
  epoch: Ref<number>
  /** The seq of the last update this doc holds. */
  seq: Ref<number>
  /** The last write the server refused for good (code), for the error toast. */
  lastError: Ref<string | null>
  start(): Promise<void>
  /** The text was replaced elsewhere: the editor binds to the new doc. */
  onReset(handler: (epoch: number) => void): void
  /** Sends what waits now (e.g. on reconnect). */
  flush(): Promise<void>
  /** Saves the canonical JSON now (blur). */
  checkpoint(): Promise<void>
  pull(): Promise<void>
  /** Tries the waiting changes again (the toast's Retry). */
  retry(): void
  destroy(): void
}

export function createCrdtSession(options: CrdtSessionOptions): CrdtSession {
  const { transport, channel } = options
  const maxBytes = options.maxBytes ?? 60_000
  const idleMs = options.idleMs ?? 5_000
  const maxWaitMs = options.maxWaitMs ?? 30_000
  const baseRetry = options.retryMs ?? 1_000

  const doc = shallowRef(new Y.Doc())
  const status = ref<CrdtStatus>('loading')
  const canEdit = ref(false)
  const epoch = ref(0)
  const seq = ref(0)
  const lastError = ref<string | null>(null)
  const resets: ((epoch: number) => void)[] = []

  let pending: Uint8Array[] = []
  let inflight: { id: string; bytes: Uint8Array; count: number } | null = null
  let sending: Promise<void> | null = null
  let pulling: Promise<void> | null = null
  let pullAgain = false
  let dirty = false
  let destroyed = false
  let link: 'connected' | 'connecting' | 'unavailable' = 'connected'
  let retryDelay = baseRetry
  let retryTimer: ReturnType<typeof setTimeout> | null = null
  let idleTimer: ReturnType<typeof setTimeout> | null = null
  let maxTimer: ReturnType<typeof setTimeout> | null = null
  let flushTimer: ReturnType<typeof setTimeout> | null = null
  let stopDoc: () => void = () => {}

  const settle = () => {
    if (destroyed || status.value === 'revoked' || status.value === 'unavailable' || status.value === 'loading') return
    if (status.value === 'offline' || status.value === 'error') return
    if (link !== 'connected' && link !== 'unavailable') {
      status.value = 'reconnecting'
      return
    }
    status.value = pending.length > 0 || inflight !== null ? 'syncing' : 'synced'
  }

  const bind = (next: Y.Doc) => {
    stopDoc()
    const onUpdate = (update: Uint8Array, origin: unknown) => {
      if (origin === REMOTE || destroyed) return
      pending.push(update)
      dirty = true
      scheduleCheckpoint()
      if (!flushTimer) flushTimer = setTimeout(() => {
        flushTimer = null
        void flush()
      }, 0)
      settle()
    }
    next.on('update', onUpdate)
    stopDoc = () => next.off('update', onUpdate)
  }

  const apply = (slice: CrdtSlice) => {
    const target = doc.value
    Y.transact(target, () => {
      if (slice.snapshot) Y.applyUpdate(target, fromBase64(slice.snapshot.state), REMOTE)
      for (const u of slice.updates) Y.applyUpdate(target, fromBase64(u.update), REMOTE)
    }, REMOTE)
    const last = slice.updates.length > 0 ? slice.updates[slice.updates.length - 1].seq : slice.snapshot?.upto_seq ?? seq.value
    seq.value = slice.more ? Math.max(seq.value, last) : Math.max(seq.value, last, slice.seq)
  }

  /** Something failed: decide whether it is over (revoked), a reset, or worth another try. */
  const failed = async (error: unknown): Promise<'retry' | 'stop'> => {
    if (destroyed) return 'stop'
    if (error instanceof HttpError) {
      if (error.status === 404 || error.status === 403) {
        status.value = 'revoked'
        return 'stop'
      }
      if (error.status === 409 && error.code === 'crdt_epoch_changed') {
        await reset()
        return 'stop'
      }
      if (error.status === 429) {
        scheduleRetry((error.retryAfter ?? 1) * 1000)
        return 'retry'
      }
      if (error.status === 413 || error.status === 422) {
        // Refused for good: the text stays here, the UI says it could not sync (never silent).
        lastError.value = error.code ?? `http_${error.status}`
        status.value = 'error'
        return 'stop'
      }
      lastError.value = error.code ?? `http_${error.status}`
      status.value = 'error'
    } else {
      status.value = 'offline'
    }
    scheduleRetry()
    return 'retry'
  }

  const scheduleRetry = (delay?: number) => {
    if (retryTimer || destroyed) return
    const wait = delay ?? retryDelay
    retryDelay = Math.min(retryDelay * 2, 30_000)
    retryTimer = setTimeout(() => {
      retryTimer = null
      if (status.value === 'offline' || status.value === 'error') status.value = 'syncing'
      void pull().then(() => flush())
    }, wait)
  }

  const recovered = () => {
    retryDelay = baseRetry
    if (status.value === 'offline' || status.value === 'error') {
      status.value = 'syncing'
      lastError.value = null
    }
  }

  /** The next batch: merged updates, at most maxBytes (an oversized single update goes alone). */
  const nextBatch = (): { bytes: Uint8Array; count: number } => {
    let count = 0
    let size = 0
    while (count < pending.length && (count === 0 || size + pending[count].length <= maxBytes)) {
      size += pending[count].length
      count++
    }
    const slice = pending.slice(0, count)
    return { bytes: slice.length === 1 ? slice[0] : Y.mergeUpdates(slice), count }
  }

  const flush = (): Promise<void> => {
    if (sending) return sending
    if (!canEdit.value || destroyed || status.value === 'revoked' || status.value === 'loading') return Promise.resolve()
    sending = (async () => {
      try {
        while (!destroyed && (inflight || pending.length > 0)) {
          if (!inflight) {
            const batch = nextBatch()
            inflight = { id: crypto.randomUUID(), bytes: batch.bytes, count: batch.count }
          }
          const sendEpoch = epoch.value
          try {
            const result = await transport.append(sendEpoch, inflight.id, inflight.bytes)
            if (destroyed || sendEpoch !== epoch.value) return
            pending = pending.slice(inflight.count)
            inflight = null
            recovered()
            if (result.seq === seq.value + 1) seq.value = result.seq
            else if (result.seq > seq.value) void pull() // others wrote in between: catch up
            if (result.snapshot_due) void snapshot()
          } catch (error) {
            if ((await failed(error)) === 'stop' && status.value === 'error' && inflight) {
              // Refused for good (too large): it cannot go, the rest may.
              pending = pending.slice(inflight.count)
              inflight = null
            }
            return
          }
        }
      } finally {
        settle()
      }
    })().finally(() => {
      // After the assignment below even when the body ran without waiting (nothing to send).
      sending = null
      settle()
    })
    return sending
  }

  const pull = (): Promise<void> => {
    if (pulling) {
      pullAgain = true
      return pulling
    }
    if (destroyed || status.value === 'revoked' || status.value === 'loading') return Promise.resolve()
    pulling = (async () => {
      try {
        do {
          pullAgain = false
          let slice: CrdtSlice
          do {
            slice = await transport.pull(epoch.value, seq.value)
            if (destroyed) return
            apply(slice)
          } while (slice.more)
          recovered()
        } while (pullAgain && !destroyed)
      } catch (error) {
        await failed(error)
      }
    })().finally(() => {
      pulling = null
      settle()
    })
    return pulling
  }

  const snapshot = async () => {
    try {
      await transport.snapshot(epoch.value, seq.value, Y.encodeStateAsUpdate(doc.value))
    } catch {
      // Best effort: the next writer is asked again; the log still holds everything.
    }
  }

  const toJson = options.toJson ?? ((d: Y.Doc) => yXmlFragmentToProsemirrorJSON(d.getXmlFragment(FRAGMENT)) as Record<string, unknown>)

  const clearCheckpointTimers = () => {
    if (idleTimer) clearTimeout(idleTimer)
    if (maxTimer) clearTimeout(maxTimer)
    idleTimer = null
    maxTimer = null
  }

  const scheduleCheckpoint = () => {
    if (!canEdit.value) return
    if (idleTimer) clearTimeout(idleTimer)
    idleTimer = setTimeout(() => void checkpoint(), idleMs)
    if (!maxTimer) maxTimer = setTimeout(() => void checkpoint(), maxWaitMs)
  }

  const checkpoint = async (): Promise<void> => {
    clearCheckpointTimers()
    if (!dirty || !canEdit.value || destroyed || status.value === 'revoked') return
    await flush()
    if (pending.length > 0 || inflight) {
      scheduleCheckpoint() // not all of it reached the server yet: later
      return
    }
    dirty = false
    try {
      await transport.checkpoint(epoch.value, seq.value, toJson(doc.value))
    } catch (error) {
      if (error instanceof HttpError && error.status === 409 && error.code === 'crdt_stale_checkpoint') return // a newer one is saved
      dirty = true
      await failed(error)
    }
  }

  const load = async (): Promise<void> => {
    let state: CrdtState
    try {
      state = await transport.state()
    } catch (error) {
      if (error instanceof HttpError && (error.status === 404 || error.status === 403)) {
        // The feature is off (404 for every subject) or the subject is not visible: the caller falls back.
        status.value = error.status === 404 && seq.value === 0 && epoch.value === 0 ? 'unavailable' : 'revoked'
        return
      }
      status.value = 'offline'
      scheduleRetryLoad()
      return
    }
    if (destroyed) return
    epoch.value = state.epoch
    canEdit.value = state.can_edit
    const next = new Y.Doc()
    doc.value = next
    seq.value = 0
    apply(state)
    while (state.more) {
      const slice = await transport.pull(state.epoch, seq.value)
      apply(slice)
      state = { ...state, ...slice }
    }
    const empty = state.snapshot === null && next.store.clients.size === 0
    if (empty && options.seed) {
      // Posted by an editor (everyone seeds the same structs, so racing seeds merge into one);
      // a reader only shows it.
      if (canEdit.value) bind(next)
      Y.transact(next, () => options.seed!(next, state.canonical), canEdit.value ? 'seed' : REMOTE)
      // The seed is the canonical text itself: nothing new to checkpoint.
      dirty = false
      clearCheckpointTimers()
    }
    bind(next)
    status.value = 'syncing'
    settle()
    if (state.snapshot_due) void snapshot()
    void flush()
  }

  let loadTimer: ReturnType<typeof setTimeout> | null = null
  const scheduleRetryLoad = () => {
    if (loadTimer || destroyed) return
    loadTimer = setTimeout(() => {
      loadTimer = null
      status.value = 'loading'
      void load()
    }, retryDelay)
    retryDelay = Math.min(retryDelay * 2, 30_000)
  }

  const reset = async () => {
    // Whatever was not checkpointed in the old epoch is gone with it (ADR-0024).
    pending = []
    inflight = null
    dirty = false
    clearCheckpointTimers()
    const old = doc.value
    stopDoc()
    status.value = 'loading'
    await load()
    old.destroy()
    if (!destroyed) resets.forEach((h) => h(epoch.value))
  }

  channel?.onSignal((signal: CrdtSignalMessage) => {
    if (destroyed || status.value === 'loading') return
    if (signal.epoch > epoch.value) void reset()
    else if (signal.type === 'crdt' && signal.epoch === epoch.value && signal.seq > seq.value) void pull()
  })
  channel?.onReady(() => {
    void pull().then(() => flush())
  })
  channel?.onLink((state) => {
    const was = link
    link = state
    if (state === 'connected' && was !== 'connected') void pull().then(() => flush())
    settle()
  })
  const onOnline = () => {
    recovered()
    void pull().then(() => flush())
  }
  if (typeof window !== 'undefined') window.addEventListener('online', onOnline)

  return {
    doc,
    status,
    canEdit,
    epoch,
    seq,
    lastError,
    start: () => load(),
    onReset: (h) => void resets.push(h),
    flush,
    checkpoint,
    pull,
    retry: () => {
      if (retryTimer) clearTimeout(retryTimer)
      retryTimer = null
      recovered()
      void pull().then(() => flush())
    },
    destroy: () => {
      destroyed = true
      clearCheckpointTimers()
      for (const t of [retryTimer, flushTimer, loadTimer]) if (t) clearTimeout(t)
      stopDoc()
      channel?.close()
      if (typeof window !== 'undefined') window.removeEventListener('online', onOnline)
      doc.value.destroy()
    },
  }
}
