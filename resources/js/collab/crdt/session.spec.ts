import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as Y from 'yjs'
import { Editor, getSchema } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'
import { HttpError } from '@/http'
import type { CrdtChannel, CrdtSignalMessage, LinkState } from './channel'
import { crdtExtensions } from './extensions'
import { seedFromJson } from './seed'
import { createCrdtSession, FRAGMENT, type CrdtSession } from './session'
import { toBase64, type CrdtSlice, type CrdtState, type CrdtTransport } from './transport'

/**
 * A stand-in for the server's CRDT log (ADR-0024): seq per subject, epochs, idempotency on
 * client_update_id, snapshots, checkpoints — and the signal to every other listener.
 */
class FakeServer {
  epoch = 1
  lastSeq = 0
  log: { seq: number; epoch: number; id: string; update: Uint8Array }[] = []
  snapshotState: { epoch: number; upto: number; state: Uint8Array } | null = null
  canonical: Record<string, unknown> | null = null
  version = 1
  checkpoints: { seq: number; description: Record<string, unknown> }[] = []
  channels: FakeChannel[] = []
  offline = false
  revoked = new Set<string>()
  snapshotEvery = 500
  appendCalls = 0
  resetCalls = 0
  checkpointSeq = 0
  descriptionVersion = 1
  forbidWrites = new Set<string>()
  refuseCheckpoint = false

  transport(who: string, canEdit = true): CrdtTransport {
    const guard = () => {
      if (this.offline) throw new TypeError('Failed to fetch')
      if (this.revoked.has(who)) throw new HttpError(404, null)
    }
    const slice = (after: number): CrdtSlice => {
      const snap = this.snapshotState && this.snapshotState.epoch === this.epoch && after < this.snapshotState.upto ? this.snapshotState : null
      const from = snap ? snap.upto : after
      return {
        epoch: this.epoch,
        seq: this.lastSeq,
        snapshot: snap ? { upto_seq: snap.upto, state: toBase64(snap.state) } : null,
        updates: this.log.filter((u) => u.epoch === this.epoch && u.seq > from).map((u) => ({ seq: u.seq, update: toBase64(u.update) })),
        more: false,
      }
    }
    return {
      state: async () => {
        guard()
        return { ...slice(0), subject: 'task_description', id: 'T', can_edit: canEdit, snapshot_due: false, canonical: { description: this.canonical, version: this.version, description_version: this.descriptionVersion } } as CrdtState
      },
      pull: async (epoch, after) => {
        guard()
        if (epoch !== this.epoch) throw new HttpError(409, 'crdt_epoch_changed', { epoch: this.epoch })
        return slice(after)
      },
      append: async (epoch, id, update, ifEmpty) => {
        this.appendCalls++
        guard()
        if (!canEdit || this.forbidWrites.has(who)) throw new HttpError(403, null)
        const seen = this.log.find((u) => u.id === id)
        if (seen) return { seq: seen.seq, epoch: this.epoch, snapshot_due: false }
        if (epoch !== this.epoch) throw new HttpError(409, 'crdt_epoch_changed', { epoch: this.epoch })
        if (ifEmpty && this.log.some((u) => u.epoch === this.epoch)) throw new HttpError(409, 'crdt_not_empty')
        if (update.length > 65_536) throw new HttpError(413, 'crdt_update_too_large')
        const seq = ++this.lastSeq
        this.log.push({ seq, epoch, id, update })
        this.signal(who, { type: 'crdt', subject: 'task_description', id: 'T', seq, epoch })
        const since = this.log.filter((u) => u.epoch === this.epoch && u.seq > (this.snapshotState?.upto ?? 0)).length
        return { seq, epoch, snapshot_due: since >= this.snapshotEvery }
      },
      snapshot: async (epoch, upto, state) => {
        guard()
        this.snapshotState = { epoch, upto, state }
      },
      checkpoint: async (epoch, seq, description) => {
        guard()
        if (epoch !== this.epoch) throw new HttpError(409, 'crdt_epoch_changed', { epoch: this.epoch })
        if (this.refuseCheckpoint) throw new HttpError(422, 'validation_failed')
        if (seq < this.checkpointSeq) throw new HttpError(409, 'crdt_stale_checkpoint')
        this.checkpointSeq = seq
        this.checkpoints.push({ seq, description })
        this.canonical = description
        return { version: this.version, description_version: ++this.descriptionVersion, checkpoint_seq: seq }
      },
      reset: async (epoch) => {
        guard()
        this.resetCalls++
        if (epoch === this.epoch) this.replace(this.canonical ?? { type: 'doc', content: [] }, false)
        return this.epoch
      },
    }
  }

  channel(who: string): FakeChannel {
    const c = new FakeChannel(who)
    this.channels.push(c)
    return c
  }

  signal(from: string, message: CrdtSignalMessage) {
    for (const c of this.channels) if (c.who !== from) c.emit(message)
  }

  /** A write from elsewhere (/v1 PATCH, the assistant): a new epoch and crdt.reset. */
  replace(description: Record<string, unknown>, newVersion = true) {
    this.canonical = description
    if (newVersion) this.version++
    this.epoch++
    for (const c of this.channels) c.emit({ type: 'crdt.reset', subject: 'task_description', id: 'T', seq: this.lastSeq, epoch: this.epoch })
  }
}

class FakeChannel implements CrdtChannel {
  private signals: ((s: CrdtSignalMessage) => void)[] = []
  private readies: (() => void)[] = []
  private links: ((s: LinkState) => void)[] = []
  constructor(public who: string) {}
  onSignal(h: (s: CrdtSignalMessage) => void) {
    this.signals.push(h)
  }
  onReady(h: () => void) {
    this.readies.push(h)
  }
  onLink(h: (s: LinkState) => void) {
    this.links.push(h)
  }
  emit(m: CrdtSignalMessage) {
    this.signals.forEach((h) => h(m))
  }
  link(s: LinkState) {
    this.links.forEach((h) => h(s))
  }
  closed = false
  close() {
    this.closed = true
  }
}

const schema = getSchema([StarterKit])
const words = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })
const text = (s: CrdtSession) => s.doc.value.getXmlFragment(FRAGMENT).toString()

/** Lets queued promises and zero-delay timers run until things settle. */
async function settle(rounds = 20) {
  for (let i = 0; i < rounds; i++) {
    await vi.advanceTimersByTimeAsync(0)
  }
}

function typeInto(session: CrdtSession, words: string, at = 0) {
  const fragment = session.doc.value.getXmlFragment(FRAGMENT)
  let paragraph = fragment.get(0) as Y.XmlElement | undefined
  if (!paragraph) {
    paragraph = new Y.XmlElement('paragraph')
    fragment.insert(0, [paragraph])
  }
  let node = paragraph.get(0) as Y.XmlText | undefined
  if (!node) {
    node = new Y.XmlText()
    paragraph.insert(0, [node])
  }
  node.insert(Math.min(at, node.length), words)
}

let server: FakeServer
const sessions: CrdtSession[] = []
function open(who: string, opts: { canEdit?: boolean; seed?: boolean } = {}) {
  const s = createCrdtSession({
    transport: server.transport(who, opts.canEdit ?? true),
    channel: server.channel(who),
    seed: opts.seed === false ? undefined : seedFromJson(schema),
    retryMs: 100,
  })
  sessions.push(s)
  return s
}

beforeEach(() => {
  vi.useFakeTimers()
  server = new FakeServer()
})

afterEach(() => {
  sessions.splice(0).forEach((s) => s.destroy())
  vi.useRealTimers()
})

describe('CRDT session (M7.10)', () => {
  it('merges concurrent edits of two people into the same text on both sides', async () => {
    const a = open('anna')
    const b = open('bence')
    await a.start()
    await b.start()
    typeInto(a, 'Hello')
    await settle()
    expect(text(b)).toContain('Hello')

    // Both type at the same moment, before either hears of the other.
    typeInto(a, ' Anna', 5)
    typeInto(b, ' Bence', 5)
    await settle()
    expect(text(a)).toBe(text(b))
    expect(text(a)).toContain('Anna')
    expect(text(a)).toContain('Bence')
    expect(a.status.value).toBe('synced')
    expect(b.status.value).toBe('synced')
  })

  it('seeds an untouched description once, even when two editors open it at the same time', async () => {
    server.canonical = words('Canonical')
    const a = open('anna')
    const b = open('bence')
    await Promise.all([a.start(), b.start()])
    await settle()
    await a.pull()
    await b.pull()
    await settle()
    expect(text(a)).toBe(text(b))
    expect(text(a).match(/Canonical/g)).toHaveLength(1)
    // Opening is not an edit: no checkpoint of the seed.
    await vi.advanceTimersByTimeAsync(31_000)
    expect(server.checkpoints).toHaveLength(0)
  })

  it('keeps typing offline and sends it all when back — once (retries reuse the client_update_id)', async () => {
    const a = open('anna')
    const b = open('bence')
    await a.start()
    await b.start()
    server.offline = true
    typeInto(a, 'Offline words')
    await settle()
    expect(a.status.value).toBe('offline')
    expect(text(a)).toContain('Offline words')
    expect(text(b)).not.toContain('Offline words')

    server.offline = false
    await vi.advanceTimersByTimeAsync(200)
    await settle()
    expect(a.status.value).toBe('synced')
    expect(text(b)).toContain('Offline words')
    expect(server.log).toHaveLength(1)
  })

  it('pulls what was missed after a reconnect, and says Reconnecting while the socket is away', async () => {
    const a = open('anna')
    const b = open('bence')
    await a.start()
    await b.start()
    server.channels.find((c) => c.who === 'bence')!.link('connecting')
    expect(b.status.value).toBe('reconnecting')
    // B's socket is away: the signal for A's edit never reaches B.
    const bChannel = server.channels.find((c) => c.who === 'bence')!
    server.channels = server.channels.filter((c) => c !== bChannel)
    typeInto(a, 'While you were away')
    await settle()
    expect(text(b)).not.toContain('While you were away')
    server.channels.push(bChannel)
    bChannel.link('connected')
    await settle()
    expect(text(b)).toContain('While you were away')
    expect(b.status.value).toBe('synced')
  })

  it('starts again from the canonical text when it was replaced elsewhere (epoch reset)', async () => {
    const a = open('anna')
    await a.start()
    typeInto(a, 'Typed here')
    await settle()
    const resets: number[] = []
    a.onReset((epoch) => resets.push(epoch))
    const before = a.doc.value
    server.replace(words('From the API'))
    await settle()
    expect(resets).toEqual([2])
    expect(a.doc.value).not.toBe(before)
    expect(a.epoch.value).toBe(2)
    expect(text(a)).toContain('From the API')
    expect(text(a)).not.toContain('Typed here')
  })

  it('closes for good when access is gone (404): revoked, nothing more is sent', async () => {
    const a = open('anna')
    await a.start()
    let revoked = 0
    a.onRevoked(() => revoked++)
    server.revoked.add('anna')
    typeInto(a, 'Too late')
    await settle()
    expect(a.status.value).toBe('revoked')
    expect(server.channels.find((c) => c.who === 'anna')!.closed).toBe(true)
    expect(revoked).toBe(1)
    const calls = server.appendCalls
    typeInto(a, ' again')
    await vi.advanceTimersByTimeAsync(1_000)
    expect(server.appendCalls).toBe(calls)
  })

  it('reports a refused write as an error — never silently', async () => {
    const a = open('anna')
    await a.start()
    typeInto(a, 'x'.repeat(70_000))
    await settle()
    expect(a.status.value).toBe('error')
    expect(a.lastError.value).toBe('crdt_update_too_large')
    // Back on the canonical text: later changes are not stuck behind the refused one.
    expect(text(a)).not.toContain('xxxx')
    typeInto(a, 'small')
    await settle()
    expect(server.log.at(-1)?.epoch).toBe(a.epoch.value)
    expect(a.status.value).toBe('synced')
  })

  it('checkpoints the Tiptap JSON after 5 s idle, with the seq it covers', async () => {
    const a = open('anna')
    await a.start()
    typeInto(a, 'Saved text')
    await settle()
    expect(server.checkpoints).toHaveLength(0)
    await vi.advanceTimersByTimeAsync(5_000)
    await settle()
    expect(server.checkpoints).toHaveLength(1)
    expect(server.checkpoints[0].seq).toBe(server.lastSeq)
    expect(JSON.stringify(server.checkpoints[0].description)).toContain('Saved text')
  })

  it('checkpoints at the latest after 30 s of continuous typing', async () => {
    const a = open('anna')
    await a.start()
    for (let i = 0; i < 8; i++) {
      typeInto(a, `w${i} `)
      await vi.advanceTimersByTimeAsync(4_000)
    }
    await settle()
    expect(server.checkpoints.length).toBeGreaterThanOrEqual(1)
  })

  it('uploads a snapshot when the server asks for one, and a late joiner loads from it', async () => {
    server.snapshotEvery = 3
    const a = open('anna')
    await a.start()
    for (const w of ['one ', 'two ', 'three ']) {
      typeInto(a, w)
      await settle()
    }
    expect(server.snapshotState?.upto).toBe(3)
    const late = open('carla')
    await late.start()
    expect(text(late)).toBe(text(a))
  })

  it('lets a reader follow live but never send', async () => {
    const a = open('anna')
    const viewer = open('viktor', { canEdit: false })
    await a.start()
    await viewer.start()
    typeInto(a, 'Live')
    await settle()
    expect(text(viewer)).toContain('Live')
    expect(viewer.canEdit.value).toBe(false)
    typeInto(viewer, 'mine')
    await settle()
    expect(server.log.map((u) => u.id)).toHaveLength(1)
  })

  it('recovers from a broken update in the log: an editor asks for a new epoch from the canonical text', async () => {
    server.canonical = words('Canonical')
    const a = open('anna')
    await a.start()
    await settle()
    // A broken update lands in the log (the server never reads them).
    server.log.push({ seq: ++server.lastSeq, epoch: server.epoch, id: 'bad', update: new Uint8Array([1, 2]) })
    const fresh = open('bence')
    await fresh.start()
    await settle()
    expect(server.resetCalls).toBe(1)
    expect(fresh.epoch.value).toBe(2)
    expect(fresh.lastError.value).toBe('crdt_corrupt')
    expect(text(fresh)).toContain('Canonical')
    expect(['synced', 'syncing']).toContain(fresh.status.value)
  })

  it('shows a reader the canonical text when the shared state is broken — and says so', async () => {
    server.canonical = words('Canonical')
    server.log.push({ seq: ++server.lastSeq, epoch: server.epoch, id: 'bad', update: new Uint8Array([1, 2]) })
    const viewer = open('viktor', { canEdit: false })
    await viewer.start()
    await settle()
    expect(server.resetCalls).toBe(0)
    expect(viewer.status.value).toBe('error')
    expect(viewer.lastError.value).toBe('crdt_corrupt')
    expect(text(viewer)).toContain('Canonical')
  })

  it('lets only one of two editors who open an untouched text at once seed it', async () => {
    server.canonical = words('Canonical')
    const a = open('anna')
    const b = open('bence')
    await Promise.all([a.start(), b.start()])
    await settle()
    await a.pull()
    await b.pull()
    expect(server.log).toHaveLength(1)
    expect(text(a)).toBe(text(b))
    expect(text(a).match(/Canonical/g)).toHaveLength(1)
  })

  it('checkpoints with a seq that covers its own sent changes even when others wrote in between', async () => {
    const a = open('anna')
    const b = open('bence')
    await a.start()
    await b.start()
    typeInto(a, 'Anna ')
    typeInto(b, 'Bence ')
    await settle()
    await b.checkpoint()
    typeInto(a, 'more ')
    await settle()
    await a.checkpoint()
    const last = server.checkpoints.at(-1)!
    expect(last.seq).toBe(server.lastSeq)
    expect(JSON.stringify(last.description)).toContain('more')
  })

  it('stays a live reader when the edit right is gone (403), instead of closing', async () => {
    const a = open('anna')
    await a.start()
    // Writes now answer 403; reads still work.
    server.forbidWrites.add('anna')
    typeInto(a, 'Not mine any more')
    await settle()
    expect(a.status.value).not.toBe('revoked')
    expect(a.canEdit.value).toBe(false)
    expect(a.lastError.value).toBe('forbidden')
    expect(server.channels.find((c) => c.who === 'anna')!.closed).toBe(false)
  })

  it('never resets on a checkpoint refused by the allowlist; the text stays and keeps syncing', async () => {
    const a = open('anna')
    const b = open('bence')
    await a.start()
    await b.start()
    server.refuseCheckpoint = true
    typeInto(a, 'Kept here')
    await settle()
    await a.checkpoint()
    expect(a.status.value).toBe('error')
    expect(server.resetCalls).toBe(0)
    expect(text(a)).toContain('Kept here')
    expect(text(b)).toContain('Kept here')
    typeInto(a, ' and more')
    await settle()
    expect(text(b)).toContain('and more')
  })

  it('takes no snapshot while changes are still waiting', async () => {
    server.snapshotEvery = 1
    const a = open('anna')
    await a.start()
    server.offline = true
    typeInto(a, 'waiting')
    await settle()
    expect(server.snapshotState).toBeNull()
    server.offline = false
    await vi.advanceTimersByTimeAsync(200)
    await settle()
    expect(server.snapshotState?.upto).toBe(server.lastSeq)
  })

  it('drives two Tiptap editors bound to their sessions to the same document', async () => {
    const a = open('anna')
    const b = open('bence')
    await a.start()
    await b.start()
    const editor = (s: CrdtSession) =>
      new Editor({ extensions: [StarterKit.configure({ undoRedo: false }), ...crdtExtensions(s.doc.value)] })
    const ea = editor(a)
    const eb = editor(b)
    ea.commands.insertContent('Anna writes. ')
    eb.commands.insertContent('Bence writes. ')
    await settle()
    expect(ea.getJSON()).toEqual(eb.getJSON())
    expect(ea.getText()).toContain('Anna writes.')
    expect(ea.getText()).toContain('Bence writes.')
    ea.destroy()
    eb.destroy()
  })
})

describe('CRDT session — access signals (M7.11)', () => {
  function openAs(who: string) {
    const s = createCrdtSession({ transport: server.transport(who), channel: server.channel(who), seed: seedFromJson(schema), retryMs: 100, me: who })
    sessions.push(s)
    return s
  }

  it('closes at once on crdt.revoked naming me; the others only hear who left', async () => {
    const a = openAs('anna')
    const b = openAs('bence')
    await a.start()
    await b.start()
    let closed = 0
    const gone: string[] = []
    a.onRevoked(() => closed++)
    b.onPeerRevoked((sub) => gone.push(sub))
    for (const c of server.channels) c.emit({ type: 'crdt.revoked', subject: 'task_description', id: 'T', seq: 0, epoch: 1, sub: 'anna' })
    await settle()
    expect(a.status.value).toBe('revoked')
    expect(closed).toBe(1)
    expect(server.channels.find((c) => c.who === 'anna')!.closed).toBe(true)
    expect(b.status.value).not.toBe('revoked')
    expect(gone).toEqual(['anna'])
  })

  it('checks its access on crdt.access: whoever gets 404 closes, the others keep going', async () => {
    const a = openAs('anna')
    const b = openAs('bence')
    await a.start()
    await b.start()
    server.revoked.add('anna')
    for (const c of server.channels) c.emit({ type: 'crdt.access', subject: 'task_description', id: 'T', seq: 0, epoch: 1 })
    await settle()
    expect(a.status.value).toBe('revoked')
    expect(b.status.value).toBe('synced')
  })

  it('ignores a revoked signal without a sub', async () => {
    const a = openAs('anna')
    await a.start()
    server.channels[0].emit({ type: 'crdt.revoked', subject: 'task_description', id: 'T', seq: 0, epoch: 1 })
    await settle()
    expect(a.status.value).toBe('synced')
  })
})
