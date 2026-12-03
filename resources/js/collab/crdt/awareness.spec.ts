import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as Y from 'yjs'
import { bridgeAwareness, cleanRelative, type PresenceMember, type PresenceRoom } from './awareness'

class FakeRoom implements PresenceRoom {
  hereH: ((m: PresenceMember[]) => void)[] = []
  joinH: ((m: PresenceMember) => void)[] = []
  leaveH: ((m: PresenceMember) => void)[] = []
  listeners: Record<string, ((p: unknown, from: string | undefined) => void)[]> = {}
  sent: { event: string; payload: unknown }[] = []
  left = false
  here(h: (m: PresenceMember[]) => void) {
    this.hereH.push(h)
  }
  joining(h: (m: PresenceMember) => void) {
    this.joinH.push(h)
  }
  leaving(h: (m: PresenceMember) => void) {
    this.leaveH.push(h)
  }
  whisper(event: string, payload: unknown) {
    this.sent.push({ event, payload })
  }
  listen(event: string, h: (p: unknown, from: string | undefined) => void) {
    ;(this.listeners[event] ??= []).push(h)
  }
  leave() {
    this.left = true
  }
  receive(from: string | undefined, payload: unknown) {
    this.listeners['crdt-cursor']?.forEach((h) => h(payload, from))
  }
}

const pos = { type: null, tname: 'default', item: { client: 7, clock: 3 }, assoc: 0 }
let room: FakeRoom
let bridge: ReturnType<typeof bridgeAwareness>

beforeEach(() => {
  vi.useFakeTimers()
  room = new FakeRoom()
  bridge = bridgeAwareness(new Y.Doc(), room, 'me', ['var(--accent-default)', 'var(--status-success)'])
  room.hereH.forEach((h) => h([{ sub: 'me', name: 'Me' }, { sub: 'anna', name: 'Anna' }]))
})

afterEach(() => {
  bridge.destroy()
  vi.useRealTimers()
})

describe('awareness bridge (M7.10)', () => {
  it('shows a member\'s cursor under the name presence gave, whatever the message says', () => {
    room.receive('anna', { cursor: { anchor: pos, head: pos }, user: { name: 'Mallory' } })
    const states = [...bridge.awareness.getStates().values()].filter((s) => s.user)
    expect(states).toHaveLength(1)
    expect(states[0].user).toEqual({ name: 'Anna', color: 'var(--accent-default)' })
    expect(states[0].cursor.anchor).toEqual(pos)
    expect(bridge.peers()).toEqual([{ sub: 'anna', name: 'Anna', color: 'var(--accent-default)' }])
  })

  it('drops whispers from outside the presence list, without a sender, oversized or malformed', () => {
    room.receive('mallory', { cursor: { anchor: pos, head: pos } })
    room.receive(undefined, { cursor: { anchor: pos, head: pos } })
    room.receive('anna', { cursor: { anchor: { ...pos, tname: 'x'.repeat(3000) }, head: pos } })
    expect([...bridge.awareness.getStates().values()].filter((s) => s.user)).toHaveLength(0)
    room.receive('anna', { cursor: { anchor: { item: { client: 'x', clock: 1 } }, head: pos } })
    expect([...bridge.awareness.getStates().values()].find((s) => s.user)?.cursor).toBeNull()
  })

  it('forgets whoever leaves', () => {
    room.receive('anna', { cursor: { anchor: pos, head: pos } })
    room.leaveH.forEach((h) => h({ sub: 'anna', name: 'Anna' }))
    expect([...bridge.awareness.getStates().values()].filter((s) => s.user)).toHaveLength(0)
  })

  it('whispers only my cursor — no name, no colour — throttled', () => {
    room.sent = []
    bridge.awareness.setLocalStateField('user', { name: 'Forged' })
    bridge.awareness.setLocalStateField('cursor', { anchor: pos, head: pos })
    bridge.awareness.setLocalStateField('cursor', { anchor: pos, head: pos })
    vi.advanceTimersByTime(150)
    expect(room.sent).toHaveLength(1)
    expect(room.sent[0]).toEqual({ event: 'crdt-cursor', payload: { cursor: { anchor: pos, head: pos } } })
  })

  it('keeps only the fields of a relative position', () => {
    expect(cleanRelative({ ...pos, evil: '<script>' })).toEqual(pos)
    expect(cleanRelative('nope')).toBeNull()
    expect(cleanRelative({ assoc: 5 })).toBeNull()
  })
})

describe('awareness bridge — M7.11', () => {
  it('tells its listener when the people change, and drops a revoked person at once', () => {
    const seen: string[][] = []
    bridge.onChange(() => seen.push(bridge.peers().map((p) => p.name)))
    room.joinH.forEach((h) => h({ sub: 'bence', name: 'Bence' }))
    room.receive('bence', { cursor: { anchor: pos, head: pos } })
    bridge.drop('bence')
    room.receive('bence', { cursor: { anchor: pos, head: pos } })
    expect(seen[0]).toEqual(['Anna', 'Bence'])
    expect(seen.at(-1)).toEqual(['Anna'])
    expect([...bridge.awareness.getStates().values()].filter((s) => s.user?.name === 'Bence')).toHaveLength(0)
  })

  it("follows the editor's doc: my state sits under the new doc's client id, and the old doc going away does not end it", () => {
    const old = new Y.Doc()
    bridge.rebind(old)
    const next = new Y.Doc()
    bridge.rebind(next)
    expect(bridge.awareness.clientID).toBe(next.clientID)
    expect(bridge.awareness.getStates().has(old.clientID)).toBe(false)
    expect(bridge.awareness.getLocalState()).not.toBeNull()
    old.destroy()
    next.destroy()
    room.receive('anna', { cursor: { anchor: pos, head: pos } })
    expect([...bridge.awareness.getStates().values()].filter((s) => s.user)).toHaveLength(1)
  })
})
