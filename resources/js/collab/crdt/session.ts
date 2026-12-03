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
 * - A signal (or a reconnect) makes it pull what came after the last seq it has. `seq` always
 *   means "every update up to here is in this doc".
 * - The server's epoch is the If-Match of the whole text: when the description changed another way,
 *   the session starts again from the canonical JSON (onReset) — what was typed after the last
 *   checkpoint is lost, the UI says so.
 * - An empty epoch is seeded from the canonical JSON by the first editor only (if_empty): a second
 *   editor opening it at the same moment loses the race and loads the winner's seed.
 * - State that cannot be loaded (a broken update or snapshot — the server never reads them) is
 *   never fatal: an editor asks for a new epoch from the canonical text; a reader shows the
 *   canonical text and says it could not sync.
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
  /** Fills an empty doc from the canonical description (see seed.ts). */
  seed?: (doc: Y.Doc, canonical: CrdtState['canonical']) => void
  /** The Tiptap JSON to checkpoint (default: the Yjs fragment as ProseMirror JSON). */
  toJson?: (doc: Y.Doc) => Record<string, unknown>
  /** Largest batch to append (the server refuses more than 64 KB). */
  maxBytes?: number
  idleMs?: number
  maxWaitMs?: number
  /** Backoff after a failed send (ms), doubled up to 30 s. */
  retryMs?: number
  /** M7.11: my sub — a crdt.revoked naming it closes this session. */
  me?: string
}

export interface CrdtSession {
  doc: ShallowRef<Y.Doc>
  status: Ref<CrdtStatus>
  canEdit: Ref<boolean>
  epoch: Ref<number>
  /** Every update up to this seq is in the doc. */
  seq: Ref<number>
  /** Why the last write or load failed (a code), for the error toast; null when all is well. */
  lastError: Ref<string | null>
  start(): Promise<void>
  /** The doc was replaced (another epoch, or the shared state was rebuilt): the editor binds to the new one. */
  onReset(handler: (epoch: number) => void): void
  /** Access is gone: the channel is closed; close presence too (awareness bridge). */
  onRevoked(handler: () => void): void
  /** M7.11: someone else lost access (crdt.revoked with their sub): drop them from presence. */
  onPeerRevoked(handler: (sub: string) => void): void
  /** Sends what waits now (e.g. on reconnect). */
  flush(): Promise<void>
  /** Saves the canonical JSON now (blur). */
  checkpoint(): Promise<void>
  pull(): Promise<void>
  /** Tries the waiting changes again (the toast's Retry). */
  retry(): void
  destroy(): void
}

class Corrupt extends Error {}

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
  const revokes: (() => void)[] = []
  const peerRevokes: ((sub: string) => void)[] = []

  let pending: Uint8Array[] = []
  let inflight: { id: string; bytes: Uint8Array; count: number } | null = null
  let sending: Promise<void> | null = null
  let pulling: Promise<void> | null = null
  let resetting: Promise<void> | null = null
  let pullAgain = false
  let dirty = false
  let destroyed = false
  /** A reader's doc filled from the canonical text only: replaced as soon as real state arrives. */
  let localSeed = false
  let corruptRestarts = 0
  let snapshotWanted = false
  let link: 'connected' | 'connecting' | 'unavailable' = 'connected'
  let retryDelay = baseRetry
  let retryTimer: ReturnType<typeof setTimeout> | null = null
  let idleTimer: ReturnType<typeof setTimeout> | null = null
  let maxTimer: ReturnType<typeof setTimeout> | null = null
  let flushTimer: ReturnType<typeof setTimeout> | null = null
  let loadTimer: ReturnType<typeof setTimeout> | null = null
  let stopDoc: () => void = () => {}

  const closed = () => destroyed || status.value === 'revoked'

  const settle = () => {
    if (closed() || status.value === 'unavailable' || status.value === 'loading') return
    if (status.value === 'offline' || status.value === 'error') return
    if (link !== 'connected' && link !== 'unavailable') {
      status.value = 'reconnecting'
      return
    }
    status.value = pending.length > 0 || inflight !== null ? 'syncing' : 'synced'
  }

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

  const bind = (next: Y.Doc) => {
    stopDoc()
    const onUpdate = (update: Uint8Array, origin: unknown) => {
      if (origin === REMOTE || closed() || !canEdit.value) return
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

  const replaceDoc = (next: Y.Doc) => {
    const old = doc.value
    stopDoc()
    doc.value = next
    bind(next)
    if (old !== next) old.destroy()
  }

  /** Applies a slice of the log; a broken update or snapshot throws Corrupt. */
  const apply = (slice: CrdtSlice) => {
    if (localSeed && (slice.snapshot || slice.updates.length > 0)) {
      // Real state arrived for a reader who only showed the canonical text: start from it instead.
      localSeed = false
      replaceDoc(new Y.Doc())
      resets.forEach((h) => h(epoch.value))
    }
    const target = doc.value
    try {
      Y.transact(target, () => {
        if (slice.snapshot) Y.applyUpdate(target, fromBase64(slice.snapshot.state), REMOTE)
        for (const u of slice.updates) Y.applyUpdate(target, fromBase64(u.update), REMOTE)
      }, REMOTE)
    } catch {
      throw new Corrupt('crdt_corrupt')
    }
    const last = slice.updates.length > 0 ? slice.updates[slice.updates.length - 1].seq : slice.snapshot?.upto_seq ?? seq.value
    seq.value = slice.more ? Math.max(seq.value, last) : Math.max(seq.value, last, slice.seq)
  }

  const revoke = () => {
    if (status.value === 'revoked') return
    status.value = 'revoked'
    pending = []
    inflight = null
    clearCheckpointTimers()
    for (const t of [retryTimer, flushTimer, loadTimer]) if (t) clearTimeout(t)
    channel?.close()
    revokes.forEach((h) => h())
  }

  /** 403 on a write: still a reader (follows live), no longer an editor — what waited cannot go. */
  const readOnly = () => {
    canEdit.value = false
    pending = []
    inflight = null
    dirty = false
    clearCheckpointTimers()
    lastError.value = 'forbidden'
  }

  /** Something failed: decide whether it is over (revoked), a reset, or worth another try. */
  const failed = async (error: unknown): Promise<'retry' | 'stop'> => {
    if (closed()) return 'stop'
    if (error instanceof Corrupt) {
      await recoverCorrupt()
      return 'stop'
    }
    if (error instanceof HttpError) {
      if (error.status === 404) {
        revoke()
        return 'stop'
      }
      if (error.status === 403) {
        readOnly()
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
        // Refused for good (a single change over 64 KB): the others never get it, and every later
        // change of this doc would depend on it — start again from the canonical text, and say so.
        await reset()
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
    if (retryTimer || closed()) return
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
    if (!canEdit.value || closed() || status.value === 'loading' || resetting) return Promise.resolve()
    sending = (async () => {
      while (!closed() && (inflight || pending.length > 0)) {
        if (!inflight) {
          const batch = nextBatch()
          inflight = { id: crypto.randomUUID(), bytes: batch.bytes, count: batch.count }
        }
        const sendEpoch = epoch.value
        try {
          const result = await transport.append(sendEpoch, inflight.id, inflight.bytes)
          if (closed() || sendEpoch !== epoch.value || !inflight) return
          pending = pending.slice(inflight.count)
          inflight = null
          recovered()
          if (result.seq === seq.value + 1) seq.value = result.seq
          else if (result.seq > seq.value) void pull() // others wrote in between: catch up
          if (result.snapshot_due) snapshotWanted = true
        } catch (error) {
          await failed(error)
          return
        }
      }
    })().finally(() => {
      // After the assignment above even when the body ran without waiting (nothing to send).
      sending = null
      settle()
      // A change queued while a reset ran goes now.
      if (pending.length > 0 && !inflight && !retryTimer && !closed() && status.value !== 'error' && status.value !== 'offline') void flush()
      else if (snapshotWanted) void maybeSnapshot()
    })
    return sending
  }

  const pull = (): Promise<void> => {
    if (pulling) {
      pullAgain = true
      return pulling
    }
    if (closed() || status.value === 'loading' || resetting) return Promise.resolve()
    pulling = (async () => {
      try {
        do {
          pullAgain = false
          let slice: CrdtSlice
          do {
            slice = await transport.pull(epoch.value, seq.value)
            if (closed()) return
            apply(slice)
          } while (slice.more)
          recovered()
        } while (pullAgain && !closed())
      } catch (error) {
        await failed(error)
      }
    })().finally(() => {
      pulling = null
      settle()
    })
    return pulling
  }

  /**
   * A snapshot holds only what the log holds: never with changes still waiting (they might be
   * refused), and only right after a pull — so upto_seq truly covers the doc's content.
   */
  const maybeSnapshot = async () => {
    if (!snapshotWanted || pending.length > 0 || inflight || closed()) return
    await pull()
    if (!snapshotWanted || pending.length > 0 || inflight || closed() || status.value !== 'synced') return
    snapshotWanted = false
    await snapshot()
  }

  const snapshot = async () => {
    try {
      await transport.snapshot(epoch.value, seq.value, Y.encodeStateAsUpdate(doc.value))
    } catch {
      // Best effort: the next writer is asked again; the log still holds everything.
    }
  }

  const toJson = options.toJson ?? ((d: Y.Doc) => yXmlFragmentToProsemirrorJSON(d.getXmlFragment(FRAGMENT)) as Record<string, unknown>)

  const checkpoint = async (): Promise<void> => {
    clearCheckpointTimers()
    if (!dirty || !canEdit.value || closed() || resetting) return
    await flush()
    // The checkpoint claims every update up to seq: make seq cover my own sent ones too.
    await pull()
    if (pending.length > 0 || inflight || closed() || status.value === 'offline' || status.value === 'error') {
      if (!closed()) scheduleCheckpoint() // not all of it reached the server, or seq is not current: later
      return
    }
    dirty = false
    try {
      await transport.checkpoint(epoch.value, seq.value, toJson(doc.value))
    } catch (error) {
      // A newer checkpoint (at a higher seq) already holds everything this doc sent.
      if (error instanceof HttpError && error.status === 409 && error.code === 'crdt_stale_checkpoint') return
      dirty = true
      if (error instanceof HttpError && (error.status === 422 || error.status === 413)) {
        // The text is off the allowlist or too long: it stays here and keeps syncing; it is not
        // saved as the description — said, never silent, and not retried until the next change.
        lastError.value = error.code ?? `http_${error.status}`
        status.value = 'error'
        return
      }
      await failed(error)
    }
  }

  /** Reads the subject and its log into a fresh doc; seeds an empty epoch (editors: if_empty). */
  const load = async (attempt = 0): Promise<void> => {
    let state: CrdtState
    const next = new Y.Doc()
    try {
      state = await transport.state()
      if (destroyed) return
      epoch.value = state.epoch
      canEdit.value = state.can_edit
      replaceDoc(next)
      pending = [] // anything typed into the old doc while this loaded belongs to the old epoch
      inflight = null
      seq.value = 0
      localSeed = false
      apply(state)
      while (state.more) {
        const slice = await transport.pull(state.epoch, seq.value)
        apply(slice)
        state = { ...state, ...slice }
      }
      const empty = state.snapshot === null && next.store.clients.size === 0
      if (empty && options.seed) {
        const seeded = () => Y.transact(next, () => options.seed!(next, state.canonical), REMOTE)
        if (canEdit.value) {
          seeded()
          if (next.store.clients.size > 0) {
            try {
              const result = await transport.append(state.epoch, crypto.randomUUID(), Y.encodeStateAsUpdate(next), true)
              seq.value = Math.max(seq.value, result.seq)
            } catch (error) {
              // Another editor's seed got in first: load theirs (never two copies of the text).
              if (error instanceof HttpError && error.status === 409 && error.code === 'crdt_not_empty' && attempt < 3) return load(attempt + 1)
              throw error
            }
          }
        } else {
          seeded()
          localSeed = true
        }
      }
    } catch (error) {
      if (destroyed) return
      if (error instanceof HttpError && (error.status === 404 || error.status === 403)) {
        // The feature is off (404 for every subject) or the subject is not visible: the caller falls back.
        if (epoch.value === 0) status.value = 'unavailable'
        else revoke()
        return
      }
      if (error instanceof HttpError && error.status === 409 && error.code === 'crdt_epoch_changed' && attempt < 3) return load(attempt + 1)
      if (error instanceof Corrupt) {
        await recoverCorrupt(true)
        return
      }
      lastError.value = error instanceof HttpError ? error.code ?? `http_${error.status}` : null
      status.value = error instanceof HttpError ? 'error' : 'offline'
      scheduleRetryLoad()
      return
    }
    status.value = 'syncing'
    settle()
    if (state.snapshot_due) {
      snapshotWanted = true
      void maybeSnapshot()
    }
  }

  const scheduleRetryLoad = () => {
    if (loadTimer || closed()) return
    loadTimer = setTimeout(() => {
      loadTimer = null
      status.value = 'loading'
      void load()
    }, retryDelay)
    retryDelay = Math.min(retryDelay * 2, 30_000)
  }

  /**
   * The shared state cannot be loaded. An editor asks the server for a new epoch from the
   * canonical text (at most twice in a row, then it stops and says so); a reader shows the
   * canonical text it was given. Never silent: lastError says crdt_corrupt either way.
   */
  const recoverCorrupt = async (duringLoad = false): Promise<void> => {
    if (canEdit.value && corruptRestarts < 2) {
      corruptRestarts++
      try {
        await transport.reset(epoch.value)
      } catch (error) {
        if (error instanceof HttpError && (error.status === 404 || error.status === 403)) return revoke()
      }
      if (duringLoad) await load()
      else await reset()
      lastError.value = 'crdt_corrupt'
      return
    }
    // Read only from here: the canonical text, no syncing.
    const fallback = new Y.Doc()
    replaceDoc(fallback)
    try {
      const state = await transport.state()
      if (options.seed) Y.transact(fallback, () => options.seed!(fallback, state.canonical), REMOTE)
    } catch {
      // nothing more to show
    }
    canEdit.value = false
    lastError.value = 'crdt_corrupt'
    status.value = 'error'
    resets.forEach((h) => h(epoch.value))
  }

  const reset = (): Promise<void> => {
    if (resetting) return resetting
    resetting = (async () => {
      // Whatever was not checkpointed in the old epoch is gone with it (ADR-0024).
      pending = []
      inflight = null
      dirty = false
      clearCheckpointTimers()
      status.value = 'loading'
      await load()
    })().finally(() => {
      resetting = null
      if (!closed()) resets.forEach((h) => h(epoch.value))
      void flush()
    })
    return resetting
  }

  channel?.onSignal((signal: CrdtSignalMessage) => {
    if (closed()) return
    // M7.11: access signals come first, whatever the state.
    if (signal.type === 'crdt.revoked') {
      if (typeof signal.sub !== 'string' || signal.sub === '') return
      if (options.me && signal.sub === options.me) revoke()
      else peerRevokes.forEach((h) => h(signal.sub as string))
      return
    }
    if (signal.type === 'crdt.access') {
      // Who sees it changed: the API decides — a 404 on this pull closes the session.
      if (status.value !== 'loading') void pull()
      return
    }
    if (status.value === 'loading') return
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
    start: async () => {
      await load()
      if (status.value === 'synced' || status.value === 'syncing') corruptRestarts = 0
    },
    onReset: (h) => void resets.push(h),
    onRevoked: (h) => void revokes.push(h),
    onPeerRevoked: (h) => void peerRevokes.push(h),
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
