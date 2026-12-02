import { getCurrentScope, onScopeDispose } from 'vue'
import { echoChannel } from './channel'
import { createCrdtSession, type CrdtSession, type CrdtSessionOptions } from './session'
import { httpTransport, type CrdtSubject } from './transport'

/**
 * M7.10 (ADR-0024): a Y.Doc kept in step with a subject's CRDT log over REST and the thin Reverb
 * signal, for as long as the caller's scope lives. Load it lazily (its own chunk, with Yjs):
 *
 *   const { useCrdtSync } = await import('@/collab/crdt/useCrdtSync')
 *
 * Status: loading → synced / syncing; offline (keeps the changes, sends them when back);
 * reconnecting (the socket is away); error (a write was refused for good — say so, offer Retry);
 * revoked (no access any more: the session is closed); unavailable (the feature is off: fall back).
 * Awareness (cursors) is bridgeAwareness() over echoPresence(), see awareness.ts — close it on
 * session.onRevoked() (the session closes its own channel then) so a person who lost access
 * leaves the presence list at once.
 */
export interface UseCrdtSyncOptions extends Partial<Omit<CrdtSessionOptions, 'transport' | 'channel'>> {
  workspace: { id: string; slug: string }
  subject: CrdtSubject
  id: string
}

export function useCrdtSync(options: UseCrdtSyncOptions): CrdtSession {
  const session = createCrdtSession({
    ...options,
    transport: httpTransport(options.workspace.slug, options.subject, options.id),
    channel: echoChannel(options.workspace.id, options.subject, options.id),
  })
  void session.start()
  if (getCurrentScope()) onScopeDispose(() => session.destroy())
  return session
}
