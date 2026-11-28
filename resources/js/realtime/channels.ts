import { getCurrentScope, onScopeDispose, ref, type Ref } from 'vue'
import { realtime } from './connection'

/** The thin realtime message (ADR-0012): read the resource again through the API. */
export interface Change {
  type: 'task' | 'project' | 'my_day' | 'inbox' | 'import'
  id: string
  change: string
  actor: string
  workspace_id: string
}

export interface Member {
  sub: string
  name: string
}

const listeners = new Map<string, number>()

/**
 * Listens for changes on a private channel (project.{ws}.{id} or user.{sub}) while the caller
 * lives. `onReady` runs each time the subscription (re)starts — after a reconnect, or when the
 * page loaded before it was listening: whatever happened in between must be read again.
 */
export function onChanges(channel: string, handler: (change: Change) => void, onReady?: () => void): () => void {
  const echo = realtime()
  if (!echo) return () => {}
  const subscription = echo.private(channel)
  const listener = (change: Change) => handler(change)
  subscription.listen('.changed', listener)
  let first = true
  if (onReady) subscription.subscribed(() => {
    // The first subscription follows the page's own load closely; later ones are reconnects.
    if (!first || document.visibilityState === 'visible') onReady()
    first = false
  })
  listeners.set(channel, (listeners.get(channel) ?? 0) + 1)
  let done = false
  const stop = () => {
    if (done) return
    done = true
    subscription.stopListening('.changed', listener)
    const left = (listeners.get(channel) ?? 1) - 1
    listeners.set(channel, left)
    if (left === 0) echo.leaveChannel(`private-${channel}`)
  }
  if (getCurrentScope()) onScopeDispose(stop)
  return stop
}

/**
 * Who else is here (presence-{channel}), and a whisper to them — e.g. which task one is looking
 * at. Myself is left out of `others`.
 */
export function usePresence(channel: string, me: string) {
  const members: Ref<Member[]> = ref([])
  const viewing: Ref<Record<string, string | null>> = ref({})
  const echo = realtime()
  if (!echo) return { others: members, viewing, look: (_taskId: string | null) => {} }
  const room = echo.join(channel)
  let mine: string | null = null
  room
    .here((list: Member[]) => {
      members.value = list.filter((m) => m.sub !== me)
      if (mine) room.whisper('viewing', { task: mine }) // a whisper before joining went nowhere
    })
    .joining((m: Member) => {
      if (m.sub !== me && !members.value.some((x) => x.sub === m.sub)) members.value = [...members.value, m]
      // A newcomer learns what I am looking at.
      if (mine) room.whisper('viewing', { task: mine })
    })
    .leaving((m: Member) => {
      members.value = members.value.filter((x) => x.sub !== m.sub)
      const { [m.sub]: _gone, ...rest } = viewing.value
      viewing.value = rest
    })
    // Who whispered comes from Reverb (the authenticated member), never from the message itself.
    .listenForWhisper('viewing', (e: { task?: unknown }, meta?: { user_id?: string }) => {
      const from = meta?.user_id
      if (!from || from === me || !members.value.some((m) => m.sub === from)) return
      viewing.value = { ...viewing.value, [from]: typeof e.task === 'string' ? e.task : null }
    })
  const look = (taskId: string | null) => {
    mine = taskId
    room.whisper('viewing', { task: taskId })
  }
  if (getCurrentScope()) onScopeDispose(() => echo.leaveChannel(`presence-${channel}`))
  return { others: members, viewing, look }
}
