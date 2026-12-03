import { watch } from 'vue'
import { connectionState, realtime } from '@/realtime/connection'
import type { CrdtSubject } from './transport'

/**
 * The thin CRDT signal (ADR-0024): numbers only — the update itself is pulled through the API.
 * M7.11: `crdt.revoked` names whose access is gone (`sub`); `crdt.access` asks everyone to check theirs.
 */
export interface CrdtSignalMessage {
  type: 'crdt' | 'crdt.reset' | 'crdt.revoked' | 'crdt.access'
  subject: CrdtSubject
  id: string
  seq: number
  epoch: number
  sub?: string
}

export type LinkState = 'connected' | 'connecting' | 'unavailable'

export interface CrdtChannel {
  /** A signal arrived. */
  onSignal(handler: (signal: CrdtSignalMessage) => void): void
  /** The subscription (re)started: whatever happened in between must be pulled. */
  onReady(handler: () => void): void
  /** The socket's state (for Synced / Reconnecting). */
  onLink(handler: (state: LinkState) => void): void
  close(): void
}

export function crdtChannelName(workspaceId: string, subject: CrdtSubject, id: string): string {
  return `crdt.${workspaceId}.${subject}.${id}`
}

/** crdt.{ws}.{subject}.{id} on the page's one Reverb connection; without Reverb nothing ever arrives (pull on demand). */
export function echoChannel(workspaceId: string, subject: CrdtSubject, id: string): CrdtChannel {
  const name = crdtChannelName(workspaceId, subject, id)
  const echo = realtime()
  const signals: ((s: CrdtSignalMessage) => void)[] = []
  const readies: (() => void)[] = []
  const links: ((s: LinkState) => void)[] = []
  const subscription = echo?.private(name)
  subscription?.listen('.crdt', (message: CrdtSignalMessage) => signals.forEach((h) => h(message)))
  subscription?.subscribed(() => readies.forEach((h) => h()))
  const stopLink = watch(connectionState, (state) => links.forEach((h) => h(state)))
  return {
    onSignal: (h) => void signals.push(h),
    onReady: (h) => void readies.push(h),
    onLink: (h) => {
      links.push(h)
      h(connectionState.value)
    },
    close: () => {
      stopLink()
      echo?.leaveChannel(`private-${name}`)
    },
  }
}
