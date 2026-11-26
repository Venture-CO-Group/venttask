import { ref, type Ref } from 'vue'

/**
 * The offline queue (M1.5, Figma 121:9510). A write marked as queueable that cannot reach the
 * server waits here — on this device (localStorage), in order — and is sent when the connection
 * is back. Several edits of one task become one write. Only the writes that are safe to replay are
 * marked: field edits (If-Match), moves, new tasks (Idempotency-Key), My Day plans.
 */
export interface OfflineLabel {
  key: string
  params?: Record<string, string | number>
}

export interface QueuedWrite {
  id: string
  method: 'POST' | 'PATCH' | 'PUT' | 'DELETE'
  url: string
  body?: Record<string, unknown>
  headers: Record<string, string>
  label: OfflineLabel
  /** For a task PATCH: the field values my change was made on (to tell their change from mine). */
  base?: Record<string, unknown>
  queuedAt: string
  /** Whose write it is: only that person's session ever sends it. */
  owner: string
}

/** Thrown by a queueable write that went to the queue instead: keep the screen as it is. */
export class QueuedOffline extends Error {
  constructor(public readonly write: QueuedWrite) {
    super('Queued until the connection is back.')
  }
}

/*
 * One queue per person (security review B1): a write is only ever sent by the session of the
 * person who made it — never by whoever signs in next on the same browser. Sign-out clears it.
 */
let owner = ''
const storeOf = (sub: string) => `vt-offline-queue:${sub}`

function read(sub: string): QueuedWrite[] {
  try {
    const saved = JSON.parse(localStorage.getItem(storeOf(sub)) ?? '[]')
    return Array.isArray(saved) ? saved.filter((q: QueuedWrite) => q && q.owner === sub) : []
  } catch {
    return []
  }
}

export const queued: Ref<QueuedWrite[]> = ref([])
export const online: Ref<boolean> = ref(typeof navigator === 'undefined' ? true : navigator.onLine)
/** The session ended (401/419): the queue waits for a new sign-in — this is not "offline". */
export const signInRequired: Ref<boolean> = ref(false)

/** The signed-in person (app shell): their own waiting writes, nobody else's. */
export function useQueueOf(sub: string): void {
  if (sub === owner) return
  owner = sub
  queued.value = sub && typeof window !== 'undefined' ? read(sub) : []
  signInRequired.value = false
}

/** Sign-out: nothing of this person's waits on a shared device. */
export function forgetQueue(): void {
  try {
    for (const key of Object.keys(localStorage)) if (key.startsWith('vt-offline-queue')) localStorage.removeItem(key)
  } catch {
    // storage unavailable: nothing was saved there either
  }
  queued.value = []
}

function save(): void {
  if (!owner) return
  try {
    localStorage.setItem(storeOf(owner), JSON.stringify(queued.value))
  } catch {
    // Private mode or full storage: the queue still lives in memory for this page.
  }
}

/** Adds a write; a later edit of the same task merges into its earlier one (same If-Match). */
export function enqueue(write: Omit<QueuedWrite, 'id' | 'queuedAt' | 'owner'>): QueuedWrite {
  const earlier = write.method === 'PATCH' ? queued.value.find((q) => q.method === 'PATCH' && q.url === write.url) : undefined
  if (earlier) {
    earlier.body = { ...earlier.body, ...write.body }
    earlier.base = { ...write.base, ...earlier.base }
    earlier.label = write.label
    queued.value = [...queued.value]
    save()
    return earlier
  }
  const entry: QueuedWrite = { ...write, id: crypto.randomUUID(), queuedAt: new Date().toISOString(), owner }
  queued.value = [...queued.value, entry]
  save()
  return entry
}

export function currentOwner(): string {
  return owner
}

export function dequeue(id: string): void {
  queued.value = queued.value.filter((q) => q.id !== id)
  save()
}

export function setOnline(value: boolean): void {
  online.value = value
}

/**
 * The field values still waiting to be sent for one task: what the screen must keep showing over
 * anything the server says until they are sent (a late re-read must not undo an offline edit).
 */
export function pendingFields(taskId: string): Record<string, unknown> {
  return queued.value
    .filter((q) => q.method === 'PATCH' && q.url.endsWith(`/tasks/${taskId}`))
    .reduce<Record<string, unknown>>((acc, q) => ({ ...acc, ...q.body }), {})
}
