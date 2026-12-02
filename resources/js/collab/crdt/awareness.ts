import { Awareness } from 'y-protocols/awareness'
import type * as Y from 'yjs'
import { realtime } from '@/realtime/connection'
import type { CrdtSubject } from './transport'
import { crdtChannelName } from './channel'

/**
 * M7.10 (ADR-0024): cursors and selections over Reverb whispers on presence-crdt.{ws}.{subject}.{id}.
 * Only relative positions travel; who someone is comes from Reverb's authenticated presence
 * (sub + name from the server), never from the message — the whisper's sender is Reverb's
 * user_id, and a whisper from anyone not in the presence list is dropped. Not stored anywhere.
 * The y-protocols Awareness it fills is what Tiptap's CollaborationCaret reads (M7.11).
 */
export interface PresenceMember {
  sub: string
  name: string
}

export interface PresenceRoom {
  here(handler: (members: PresenceMember[]) => void): void
  joining(handler: (member: PresenceMember) => void): void
  leaving(handler: (member: PresenceMember) => void): void
  whisper(event: string, payload: unknown): void
  /** The handler gets the payload and the sender's authenticated id from Reverb. */
  listen(event: string, handler: (payload: unknown, from: string | undefined) => void): void
  leave(): void
}

export interface CrdtPeer {
  sub: string
  name: string
  color: string
}

/** A relative position as Y.relativePositionToJSON makes it — anything else is dropped. */
type RelJson = { type?: { client: number; clock: number } | null; tname?: string | null; item?: { client: number; clock: number } | null; assoc?: number }

const MAX_WHISPER = 2_000

function id(value: unknown): { client: number; clock: number } | null | undefined {
  if (value === null || value === undefined) return value as null | undefined
  if (typeof value !== 'object') return undefined
  const v = value as Record<string, unknown>
  return Number.isSafeInteger(v.client) && Number.isSafeInteger(v.clock) && (v.client as number) >= 0 && (v.clock as number) >= 0
    ? { client: v.client as number, clock: v.clock as number }
    : undefined
}

/** Keeps only the fields of a relative position, each well-formed; null when it is not one. */
export function cleanRelative(value: unknown): RelJson | null {
  if (!value || typeof value !== 'object') return null
  const v = value as Record<string, unknown>
  const out: RelJson = {}
  for (const key of ['type', 'item'] as const) {
    const parsed = id(v[key])
    if (parsed === undefined && v[key] !== undefined) return null
    if (parsed !== undefined) out[key] = parsed
  }
  if (v.tname !== undefined && v.tname !== null) {
    if (typeof v.tname !== 'string' || v.tname.length > 64) return null
    out.tname = v.tname
  }
  if (v.assoc !== undefined) {
    if (v.assoc !== 0 && v.assoc !== -1 && v.assoc !== 1) return null
    out.assoc = v.assoc
  }
  return out
}

/** A stable client id per person for their remote state (a hash; a clash with a random Yjs id is as unlikely as two random ones). */
function peerClientId(sub: string): number {
  let h = 2166136261
  for (let i = 0; i < sub.length; i++) h = Math.imul(h ^ sub.charCodeAt(i), 16777619)
  return h >>> 0
}

/**
 * Bridges a Y.Doc's Awareness and a presence room. `colors` are CSS values from design tokens
 * (e.g. var(--…)); a person keeps the same one while present.
 */
export function bridgeAwareness(doc: Y.Doc, room: PresenceRoom, me: string, colors: readonly string[], intervalMs = 100): { awareness: Awareness; peers: () => CrdtPeer[]; destroy: () => void } {
  const awareness = new Awareness(doc)
  const members = new Map<string, PresenceMember>()
  const order: string[] = []
  const colorOf = (sub: string) => colors[Math.max(0, order.indexOf(sub)) % Math.max(1, colors.length)] ?? ''

  const setRemote = (sub: string, cursor: { anchor: RelJson; head: RelJson } | null) => {
    const member = members.get(sub)
    if (!member) return
    const clientId = peerClientId(sub)
    const existed = awareness.states.has(clientId)
    awareness.states.set(clientId, { user: { name: member.name, color: colorOf(sub) }, cursor })
    awareness.meta.set(clientId, { clock: (awareness.meta.get(clientId)?.clock ?? 0) + 1, lastUpdated: Date.now() })
    const change = { added: existed ? [] : [clientId], updated: existed ? [clientId] : [], removed: [] }
    awareness.emit('change', [change, 'remote'])
    awareness.emit('update', [change, 'remote'])
  }

  const dropRemote = (sub: string) => {
    const clientId = peerClientId(sub)
    if (!awareness.states.has(clientId)) return
    awareness.states.delete(clientId)
    awareness.meta.delete(clientId)
    const change = { added: [], updated: [], removed: [clientId] }
    awareness.emit('change', [change, 'remote'])
    awareness.emit('update', [change, 'remote'])
  }

  const add = (m: PresenceMember) => {
    if (m.sub === me || typeof m.sub !== 'string') return
    members.set(m.sub, { sub: m.sub, name: String(m.name ?? '') })
    if (!order.includes(m.sub)) order.push(m.sub)
  }

  room.here((list) => {
    list.forEach(add)
    sendLocal(true)
  })
  room.joining((m) => {
    add(m)
    sendLocal(true) // the newcomer learns where I am
  })
  room.leaving((m) => {
    members.delete(m.sub)
    dropRemote(m.sub)
  })
  room.listen('crdt-cursor', (payload, from) => {
    if (!from || from === me || !members.has(from)) return
    if (JSON.stringify(payload ?? null).length > MAX_WHISPER) return
    const p = (payload ?? {}) as Record<string, unknown>
    if (p.cursor === null) return setRemote(from, null)
    const c = (p.cursor ?? {}) as Record<string, unknown>
    const anchor = cleanRelative(c.anchor)
    const head = cleanRelative(c.head)
    setRemote(from, anchor && head ? { anchor, head } : null)
  })

  // Mine: only the cursor leaves this browser (no name, no colour — the others know who I am).
  let last = ''
  let timer: ReturnType<typeof setTimeout> | null = null
  const sendLocal = (force = false) => {
    const cursor = (awareness.getLocalState()?.cursor ?? null) as unknown
    const payload = { cursor: cursor ? { anchor: cleanRelative((cursor as Record<string, unknown>).anchor), head: cleanRelative((cursor as Record<string, unknown>).head) } : null }
    const text = JSON.stringify(payload)
    if (!force && text === last) return
    last = text
    room.whisper('crdt-cursor', payload)
  }
  const onLocal = (_: unknown, origin: unknown) => {
    if (origin !== 'local') return
    if (timer) return
    timer = setTimeout(() => {
      timer = null
      sendLocal()
    }, intervalMs)
  }
  awareness.on('update', onLocal)
  // Remote cursors expire after 30 s without news (Awareness's own timeout): say "still here".
  const heartbeat = setInterval(() => sendLocal(true), 15_000)

  return {
    awareness,
    peers: () => [...members.values()].map((m) => ({ sub: m.sub, name: m.name, color: colorOf(m.sub) })),
    destroy: () => {
      if (timer) clearTimeout(timer)
      clearInterval(heartbeat)
      awareness.off('update', onLocal)
      awareness.destroy()
      room.leave()
    },
  }
}

/** The presence room of a subject on the page's Reverb connection (null without Reverb). */
export function echoPresence(workspaceId: string, subject: CrdtSubject, id: string): PresenceRoom | null {
  const echo = realtime()
  if (!echo) return null
  const name = crdtChannelName(workspaceId, subject, id)
  const room = echo.join(name)
  return {
    here: (h) => void room.here(h),
    joining: (h) => void room.joining(h),
    leaving: (h) => void room.leaving(h),
    whisper: (event, payload) => void room.whisper(event, payload as Record<string, unknown>),
    listen: (event, h) => void room.listenForWhisper(event, (e: unknown, meta?: { user_id?: string }) => h(e, meta?.user_id)),
    leave: () => echo.leaveChannel(`presence-${name}`),
  }
}
