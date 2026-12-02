import { watch } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { HttpError, requestJson } from '@/http'
import { changedFields } from '@/realtime/fields'
import type { TaskPayload } from '@/project/api'
import { currentOwner, dequeue, online, queued, setOnline, signInRequired, type QueuedWrite } from './queue'

type Translate = (key: string, values?: Record<string, string | number>) => string

/**
 * Sends the offline queue when the connection is back (Figma 121:9510): one write after the
 * other, in the order they were made. A task someone else changed meanwhile (409) keeps their
 * fields and gets mine on top of their version — said in an info toast; a write the server
 * refuses for good (gone, forbidden, invalid) is dropped and named. Pages hear `vt:synced` and
 * read their data again.
 */
let flushing = false
let retry: ReturnType<typeof setInterval> | undefined

type Outcome = 'sent' | 'dropped' | 'stop' | 'signin'

/** Deep equality independent of key order (a description comes back from jsonb with its keys reordered). */
export function sameValue(a: unknown, b: unknown): boolean {
  if (a === b) return true
  if (a === null || b === null || a === undefined || b === undefined) return (a ?? null) === (b ?? null)
  if (typeof a !== 'object' || typeof b !== 'object') return false
  if (Array.isArray(a) !== Array.isArray(b)) return false
  if (Array.isArray(a)) return a.length === (b as unknown[]).length && a.every((v, i) => sameValue(v, (b as unknown[])[i]))
  const ka = Object.keys(a as object)
  const kb = Object.keys(b as object)
  return ka.length === kb.length && ka.every((k) => sameValue((a as Record<string, unknown>)[k], (b as Record<string, unknown>)[k]))
}

async function send(write: QueuedWrite, t: Translate, toast: ReturnType<typeof useToast>['toast']): Promise<Outcome> {
  const what = () => t(write.label.key, write.label.params)
  try {
    await requestJson(write.method, write.url, write.body, write.headers)
    return 'sent'
  } catch (error) {
    if (!(error instanceof HttpError)) return 'stop' // still no network
    if (error.status === 401 || error.status === 419) return 'signin'
    const current = error.body?.current as TaskPayload | undefined
    if (error.status === 409 && write.method === 'PATCH' && current && write.body) {
      // Their fields stay; mine that they did not touch go on top of their version.
      const theirs = write.base ? Object.keys(write.body).filter((f) => f in write.base! && !sameValue((current as unknown as Record<string, unknown>)[f], write.base![f])) : []
      const mine = Object.fromEntries(Object.entries(write.body).filter(([f]) => !theirs.includes(f)))
      const named = changedFields(write.base ?? {}, current).filter(Boolean)
      if (Object.keys(mine).length === 0) {
        toast({ variant: 'info', title: named.length ? t('offline.changedMeanwhile', { field: named[0]! }) : t('project.toast.conflict') })
        return 'sent'
      }
      try {
        await requestJson('PATCH', write.url, mine, {
          ...write.headers,
          'If-Match': `"${current.version}"`,
          // A description of mine that they did not change goes on top of its current version too.
          ...('description' in mine && current.description_version ? { 'If-Match-Description': `"${current.description_version}"` } : {}),
        })
      } catch (again) {
        // Never a silent loss (rule 6): only a saved edit is called kept.
        if (!(again instanceof HttpError)) return 'stop'
        if (again.status === 401 || again.status === 419) return 'signin'
        toast({ variant: 'error', title: t('offline.notSaved', { what: what() }) })
        return 'dropped'
      }
      toast({
        variant: 'info',
        title: named.length ? t('offline.changedMeanwhile', { field: named[0]! }) : t('project.toast.conflict'),
        description: t('offline.keptYours'),
      })
      return 'sent'
    }
    toast({ variant: 'error', title: t('offline.dropped', { what: what() }) })
    return 'dropped'
  }
}

export async function flush(t: Translate, toast: ReturnType<typeof useToast>['toast']): Promise<void> {
  if (flushing || signInRequired.value || queued.value.length === 0) return
  flushing = true
  let synced = 0
  try {
    for (const write of [...queued.value]) {
      // Never someone else's write (the queue is per person; this is the last line of defence).
      if (!write.owner || write.owner !== currentOwner()) {
        dequeue(write.id)
        continue
      }
      const outcome = await send(write, t, toast)
      if (outcome === 'stop') {
        setOnline(false)
        return
      }
      if (outcome === 'signin') {
        // Online, just signed out: say so once, keep the queue for this person's next session.
        signInRequired.value = true
        toast({ variant: 'error', title: t('offline.signInAgain'), action: { label: t('actions.reload'), onAction: () => window.location.reload() } })
        return
      }
      dequeue(write.id)
      if (outcome === 'sent') synced++
    }
    setOnline(true)
    if (synced > 0) toast({ variant: 'success', title: t('offline.synced', { count: synced }) })
    window.dispatchEvent(new CustomEvent('vt:synced'))
  } finally {
    flushing = false
  }
}

/** Once per page (app shell): send on reconnect, on load, and — offline — try again every 15 s. */
let installed = false
export function installOfflineSync(t: Translate): void {
  if (installed || typeof window === 'undefined') return
  installed = true
  const { toast } = useToast()
  const tryNow = async () => {
    if (queued.value.length > 0) return flush(t, toast)
    if (online.value) return
    // Nothing waiting: just find out whether the server answers again.
    try {
      const response = await fetch('/up', { method: 'HEAD', cache: 'no-store' })
      if (response.ok) setOnline(true)
    } catch {
      // still offline
    }
  }
  window.addEventListener('online', () => {
    setOnline(true)
    void tryNow()
  })
  window.addEventListener('offline', () => setOnline(false))
  watch(online, (now) => {
    clearInterval(retry)
    if (!now) retry = setInterval(() => void tryNow(), 15_000)
    else void tryNow()
  })
  if (online.value) void tryNow()
}
