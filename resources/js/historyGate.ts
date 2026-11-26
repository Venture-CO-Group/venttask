/**
 * Lets a page keep a Back / Forward step to itself (e.g. the task panel's ?task= entries) instead of
 * Inertia re-mounting the page — which would lose scroll, selection, drafts and focus.
 *
 * Listeners on `window` run in the order they were added (a capture listener does not jump ahead
 * there), so the only way in front of Inertia's popstate listener is to be added before Inertia
 * starts: installHistoryGate() runs first thing in app.ts, and pages register with onOwnHistory().
 */
type Handler = (event: PopStateEvent) => boolean

const handlers = new Set<Handler>()
let installed = false

export function installHistoryGate(): void {
  if (installed || typeof window === 'undefined') return
  installed = true
  window.addEventListener('popstate', (event) => {
    for (const handler of handlers) {
      if (handler(event)) {
        event.stopImmediatePropagation()
        return
      }
    }
  })
}

/** The handler returns true when it handled the step itself; the returned function unregisters it. */
export function onOwnHistory(handler: Handler): () => void {
  handlers.add(handler)
  return () => handlers.delete(handler)
}
