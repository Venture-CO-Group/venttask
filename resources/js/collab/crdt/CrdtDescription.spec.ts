import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { HttpError } from '@/http'
import CrdtDescription from './CrdtDescription.vue'
import type { PresenceMember, PresenceRoom } from './awareness'
import type { CrdtChannel, CrdtSignalMessage, LinkState } from './channel'
import type { CrdtState, CrdtTransport } from './transport'

/**
 * M7.11 (Figma 167:26638): the task panel's shared description — presence row, carets' colours,
 * status line and badges, read-only, access lost, reset and failure toasts. The REST log, the
 * signal channel and the presence room are stand-ins; the session and the editor are real.
 */
const noRects = () => Object.assign([], { item: () => null }) as unknown as DOMRectList
const rect = () => new DOMRect(0, 0, 0, 0)
for (const proto of [Range.prototype, Text.prototype, Element.prototype] as unknown as Record<string, unknown>[]) {
  proto.getClientRects ??= noRects
  proto.getBoundingClientRect ??= rect
}

const words = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

class Fake {
  epoch = 1
  canEdit = true
  gone = false
  failAppend: HttpError | null = null
  unavailable = false
  failState: Error | null = null
  canonical: Record<string, unknown> | null = words('Goal: launch the landing pages')
  transport(): CrdtTransport {
    const guard = () => {
      if (this.unavailable || this.gone) throw new HttpError(404, null)
    }
    const slice = { epoch: this.epoch, seq: 0, snapshot: null, updates: [], more: false }
    return {
      state: async () => {
        guard()
        if (this.failState) throw this.failState
        return { ...slice, epoch: this.epoch, subject: 'task_description', id: 'T', can_edit: this.canEdit, snapshot_due: false, canonical: { description: this.canonical, version: 1, description_version: 1 } } as CrdtState
      },
      pull: async (epoch) => {
        guard()
        if (epoch !== this.epoch) throw new HttpError(409, 'crdt_epoch_changed', { epoch: this.epoch })
        return { ...slice, epoch: this.epoch, seq: 1 }
      },
      append: async () => {
        guard()
        if (this.failAppend) throw this.failAppend
        return { seq: 1, epoch: this.epoch, snapshot_due: false }
      },
      snapshot: async () => {},
      checkpoint: async () => ({ version: 1, description_version: 2, checkpoint_seq: 1 }),
      reset: async () => this.epoch,
    } as CrdtTransport
  }
}

class Channel implements CrdtChannel {
  signals: ((s: CrdtSignalMessage) => void)[] = []
  links: ((s: LinkState) => void)[] = []
  closed = false
  onSignal(h: (s: CrdtSignalMessage) => void) {
    this.signals.push(h)
  }
  onReady() {}
  onLink(h: (s: LinkState) => void) {
    this.links.push(h)
  }
  emit(m: CrdtSignalMessage) {
    this.signals.forEach((h) => h(m))
  }
  link(s: LinkState) {
    this.links.forEach((h) => h(s))
  }
  close() {
    this.closed = true
  }
}

class Room implements PresenceRoom {
  hereH: ((m: PresenceMember[]) => void)[] = []
  joinH: ((m: PresenceMember) => void)[] = []
  leaveH: ((m: PresenceMember) => void)[] = []
  cursor: ((p: unknown, from: string | undefined) => void)[] = []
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
  whisper() {}
  listen(_: string, h: (p: unknown, from: string | undefined) => void) {
    this.cursor.push(h)
  }
  leave() {
    this.left = true
  }
}

let fake: Fake
let channel: Channel
let room: Room

function render(locale = 'en') {
  return mount(CrdtDescription, {
    attachTo: document.body,
    props: { workspace: { id: 'W', slug: 'acme' }, taskId: 'T', me: 'me', people: [], transport: fake.transport(), channel, room },
    global: { provide: { [I18N_KEY as symbol]: createI18n(locale) } },
  })
}

beforeEach(() => {
  fake = new Fake()
  channel = new Channel()
  room = new Room()
  useToast().clear()
})
enableAutoUnmount(afterEach)
afterEach(() => {
  vi.useRealTimers()
  document.body.innerHTML = ''
})

describe('CrdtDescription (M7.11)', () => {
  it('loads the shared text, says it is synced, and names who else is editing', async () => {
    const w = render()
    await flushPromises()
    expect(w.text()).toContain('Goal: launch the landing pages')
    expect(w.find('[data-testid="crdt-synced"]').text()).toBe('Synced · all changes saved')
    room.hereH.forEach((h) => h([{ sub: 'me', name: 'Me' }, { sub: 'anna', name: 'Anna' }, { sub: 'bence', name: 'Bence' }]))
    await flushPromises()
    expect(w.find('[data-testid="crdt-presence"]').text()).toContain('Anna and Bence are editing')
    room.joinH.forEach((h) => h({ sub: 'cili', name: 'Cili' }))
    room.joinH.forEach((h) => h({ sub: 'dani', name: 'Dani' }))
    await flushPromises()
    expect(w.find('[data-testid="crdt-presence"]').text()).toContain('Anna, Bence, and 2 others are editing')
  })

  it('says it in the viewer\'s language', async () => {
    const w = render('hu')
    await flushPromises()
    room.hereH.forEach((h) => h([{ sub: 'anna', name: 'Anna' }, { sub: 'bence', name: 'Bence' }]))
    await flushPromises()
    expect(w.find('[data-testid="crdt-presence"]').text()).toContain('Anna és Bence szerkesztik')
  })

  it('drops someone from the presence row the moment the server says they lost access', async () => {
    const w = render()
    await flushPromises()
    room.hereH.forEach((h) => h([{ sub: 'anna', name: 'Anna' }, { sub: 'bence', name: 'Bence' }]))
    channel.emit({ type: 'crdt.revoked', subject: 'task_description', id: 'T', seq: 0, epoch: 1, sub: 'bence' })
    await flushPromises()
    expect(w.find('[data-testid="crdt-presence"]').text()).toContain('Anna is editing')
  })

  it('a reader follows live, without a caret or a tool row, and is told why', async () => {
    fake.canEdit = false
    const w = render()
    await flushPromises()
    expect(w.find('[data-testid="crdt-readonly"]').text()).toContain('can’t edit the description')
    expect(w.find('.rte__area').attributes('contenteditable')).toBe('false')
    expect(w.find('.rte__bar').exists()).toBe(false)
  })

  it('closes on losing access: the danger card, the text left to copy, presence left, Close panel', async () => {
    const w = render()
    await flushPromises()
    channel.emit({ type: 'crdt.revoked', subject: 'task_description', id: 'T', seq: 0, epoch: 1, sub: 'me' })
    await flushPromises()
    const card = w.find('[data-testid="crdt-revoked"]')
    expect(card.attributes('role')).toBe('alert')
    expect(card.text()).toContain('You no longer have access to this task')
    expect(channel.closed).toBe(true)
    expect(room.left).toBe(true)
    expect(w.find('.rte__area').attributes('contenteditable')).toBe('false')
    expect(w.text()).toContain('Goal: launch the landing pages')
    await card.find('button').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('shows the info toast when the description was changed elsewhere and loads the latest version', async () => {
    const w = render()
    await flushPromises()
    fake.epoch = 2
    fake.canonical = words('Rewritten by Claude')
    channel.emit({ type: 'crdt.reset', subject: 'task_description', id: 'T', seq: 0, epoch: 2 })
    await flushPromises()
    await flushPromises()
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'info', title: 'Description was updated elsewhere' })
    expect(w.text()).toContain('Rewritten by Claude')
  })

  it('never fails silently: a refused sync is a danger toast with Retry that stays', async () => {
    fake.failState = new HttpError(500, 'server_error')
    const w = render()
    await flushPromises()
    const toast = useToast().toasts.at(-1)!
    expect(toast).toMatchObject({ variant: 'error', title: 'Couldn’t sync the description', description: 'Your text is kept on this device. Retrying…', duration: 0 })
    expect(toast.action?.label).toBe('Retry')
    expect(w.find('[data-testid="crdt-error"]').exists()).toBe(false) // not loaded yet: "Connecting…"
  })

  it('offline on load: the warning badge and the note', async () => {
    fake.failState = new TypeError('Failed to fetch')
    const w = render()
    await flushPromises()
    expect(w.find('[data-testid="crdt-offline"]').text()).toBe('Offline')
    expect(w.find('[data-testid="crdt-offline-note"]').text()).toContain('You’re offline. Keep typing')
  })

  it('keeps one failure toast through the retries and takes it away once synced', async () => {
    vi.useFakeTimers()
    fake.failState = new HttpError(500, 'server_error')
    render()
    await vi.advanceTimersByTimeAsync(0)
    expect(useToast().toasts.filter((x) => x.variant === 'error')).toHaveLength(1)
    await vi.advanceTimersByTimeAsync(1_100) // the retry fails again
    expect(useToast().toasts.filter((x) => x.variant === 'error')).toHaveLength(1)
    fake.failState = null
    await vi.advanceTimersByTimeAsync(2_100) // the next one gets through
    expect(useToast().toasts.filter((x) => x.variant === 'error')).toHaveLength(0)
  })

  it('reconnecting: the info badge, presence dimmed with when they were last seen', async () => {
    const w = render()
    await flushPromises()
    room.hereH.forEach((h) => h([{ sub: 'anna', name: 'Anna' }]))
    channel.link('connecting')
    await flushPromises()
    expect(w.find('[data-testid="crdt-reconnecting"]').text()).toBe('Reconnecting…')
    expect(w.find('.crdt').classes()).toContain('is-reconnecting')
    expect(w.find('[data-testid="crdt-presence"]').text()).toMatch(/Anna \(last seen \d+ seconds? ago\)/)
    channel.link('connected')
    await flushPromises()
    expect(w.find('[data-testid="crdt-reconnecting"]').exists()).toBe(false)
  })

  it('hands back to the classic editor when the feature is off for this subject', async () => {
    fake.unavailable = true
    const w = render()
    await flushPromises()
    expect(w.emitted('unavailable')).toHaveLength(1)
  })
})
