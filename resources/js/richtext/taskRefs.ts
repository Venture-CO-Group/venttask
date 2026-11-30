import { reactive } from 'vue'
import { router } from '@inertiajs/vue3'
import { requestJson } from '@/http'

/**
 * M6.2 T9 (Figma 139:20343): task links in descriptions and comments. The stored node holds only
 * the task id and its workspace; what a chip shows comes from the server for this viewer, and a task
 * they may not see — private, deleted, elsewhere, never there — is one "restricted task" (rules 1, 2).
 * Cards are cached for a minute and asked for in batches (one request per workspace and tick).
 */
export interface TaskRefCard {
  id: string
  restricted: boolean
  title?: string
  completed?: boolean
  type?: 'task' | 'milestone' | 'approval'
  approval_status?: string | null
  project_id?: string | null
  project_name?: string | null
  section_name?: string | null
  /** M6.6 E2: the embedded card's assignee and due date */
  assignee?: { sub: string; name: string } | null
  due_on?: string | null
}

const TTL = 60_000
const BATCH = 50
const cards = reactive(new Map<string, { card: TaskRefCard; at: number }>())
const waiting = new Map<string, Set<string>>() // slug → ids
let timer: ReturnType<typeof setTimeout> | null = null
let onFailure: (() => void) | null = null

/** My workspaces (id → slug), from the shell: a link into any other workspace is restricted without asking. */
const slugs = new Map<string, string>()
export function setWorkspaces(list: { id: string; slug: string }[]): void {
  slugs.clear()
  for (const w of list) slugs.set(w.id, w.slug)
}
export const slugOf = (workspaceId: string): string | null => slugs.get(workspaceId) ?? null
export const workspaceIdOf = (slug: string): string | null => [...slugs.entries()].find(([, s]) => s === slug)?.[0] ?? null

/** A failed lookup is never silent (rule 6): the shell shows one error toast. */
export function onTaskRefFailure(handler: (() => void) | null): void {
  onFailure = handler
}

const key = (workspaceId: string, id: string) => `${workspaceId}:${id}`

/** The card for a link (reactive); `undefined` while it is being asked for. */
export function cardOf(workspaceId: string, id: string): TaskRefCard | undefined {
  const hit = cards.get(key(workspaceId, id))
  const slug = slugOf(workspaceId)
  if (!slug) return { id, restricted: true }
  if (!hit || Date.now() - hit.at > TTL) ask(slug, id)
  return hit?.card
}

/** Cards just read elsewhere (the link list) — no second request for them. */
export function rememberCards(workspaceId: string, list: TaskRefCard[]): void {
  for (const card of list) cards.set(key(workspaceId, card.id), { card, at: Date.now() })
}

/** Forget what is known (a task changed under the viewer's eyes). */
export function forgetCards(): void {
  cards.clear()
}

function ask(slug: string, id: string): void {
  const set = waiting.get(slug) ?? new Set<string>()
  if (set.has(id)) return
  set.add(id)
  waiting.set(slug, set)
  // The old card (if any) stays until the new answer: a chip never blinks.
  timer ??= setTimeout(flush, 0)
}

async function flush(): Promise<void> {
  timer = null
  const jobs = [...waiting.entries()]
  waiting.clear()
  for (const [slug, set] of jobs) {
    const workspaceId = workspaceIdOf(slug) ?? ''
    const ids = [...set]
    for (let i = 0; i < ids.length; i += BATCH) {
      const chunk = ids.slice(i, i + BATCH)
      try {
        const { data } = await fetchCards(slug, chunk)
        rememberCards(workspaceId, data)
      } catch {
        // Unknown is shown as restricted — never as a guessed title — and said once.
        for (const id of chunk) if (!cards.has(key(workspaceId, id))) cards.set(key(workspaceId, id), { card: { id, restricted: true }, at: Date.now() - TTL + 5_000 })
        onFailure?.()
      }
    }
  }
}

export const fetchCards = (slug: string, ids: string[]) =>
  requestJson<{ data: TaskRefCard[] }>('GET', `/api/v1/w/${encodeURIComponent(slug)}/task-refs?${ids.map((id) => `ids[]=${encodeURIComponent(id)}`).join('&')}`)

/** The real link of a task (U3): ⌘/Ctrl- or middle-click opens it in a new tab. */
export const taskHref = (slug: string, id: string) => `/w/${slug}?task=${id}`

/**
 * A plain click on a task link opens it in the page's panel when the page has one (it answers the
 * cancelable `vt:open-task` event); otherwise it goes to the task. A modified or middle click is the
 * browser's: a new tab or window.
 */
export function followTaskLink(event: MouseEvent, slug: string, id: string): void {
  if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
  event.preventDefault()
  const asked = new CustomEvent('vt:open-task', { detail: { id, slug }, cancelable: true })
  if (window.dispatchEvent(asked)) router.visit(taskHref(slug, id))
}

/**
 * A page with a task panel opens linked tasks there (returns the remover): tasks of its own workspace
 * (`slug()`), or of any of mine when it answers null (My Day spans workspaces).
 */
export function onOpenTask(slug: () => string | null, open: (id: string, slug: string) => void): () => void {
  const listener = (event: Event) => {
    const detail = (event as CustomEvent<{ id: string; slug: string }>).detail
    const mine = slug()
    if (!detail || (mine !== null && detail.slug !== mine)) return
    event.preventDefault()
    open(detail.id, detail.slug)
  }
  window.addEventListener('vt:open-task', listener)
  return () => window.removeEventListener('vt:open-task', listener)
}
