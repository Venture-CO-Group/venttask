import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError, postJson } from '@/http'

/** UI/UX plan §6: success + Undo stays 8 s with a countdown; the same kind within 2 s merges. */
export const UNDO_TOAST_MS = 8000

export interface UndoOffer {
  /** The UndoToken the server issued with the change (POST /api/v1/undo/{token}). */
  token: string
  title: string
  /** A second line under the title (e.g. "3 projects moved to “No folder”."). */
  description?: string
  /** Merge with offers of the same kind ("3 tasks moved"); one Undo redeems every token. */
  coalesce?: { key: string; render: (count: number) => { title: string; description?: string } }
  /** Called after the server undid the change (reload the affected data). */
  onUndone?: () => void
  /** How long the toast stays (ms) when a Figma frame says otherwise (e.g. 10 s, 155:26242). */
  duration?: number
}

export interface UndoApi {
  offer: (offer: UndoOffer) => number
  redeem: (token: string, onUndone?: () => void) => Promise<void>
  /** ⌘Z: undo the latest offer while its toast is still on screen. */
  undoLatest: () => boolean
}

// Shared by every component: the shell's ⌘Z reaches an offer a page made.
let latest: number | null = null

export function useUndo(post: (url: string) => Promise<unknown> = postJson): UndoApi {
  const { toast, toasts, act } = useToast()
  const { t } = useI18n()

  async function redeem(token: string, onUndone?: () => void): Promise<void> {
    try {
      await post(`/api/v1/undo/${encodeURIComponent(token)}`)
      onUndone?.()
    } catch (error) {
      // 410 expired, 404 unknown or already used: the change stays, and the user is told so.
      if (error instanceof HttpError && (error.status === 410 || error.status === 404)) {
        toast({ variant: 'error', title: t('toast.undoExpired') })
        return
      }
      // 409: someone changed a task since; nothing was undone (their work is not overwritten).
      if (error instanceof HttpError && error.status === 409) {
        toast({ variant: 'error', title: t('toast.undoConflict') })
        return
      }
      // 419: the session (or its CSRF token) expired — retrying cannot help, a reload can.
      if (error instanceof HttpError && error.status === 419) {
        toast({ variant: 'error', title: t('toast.sessionExpired'), action: { label: t('actions.reload'), onAction: () => window.location.reload() } })
        return
      }
      toast({
        variant: 'error',
        title: t('toast.undoFailed'),
        action: { label: t('actions.retry'), onAction: () => void redeem(token, onUndone) },
      })
    }
  }

  function offer(o: UndoOffer): number {
    latest = toast({
      variant: 'undo',
      duration: o.duration ?? UNDO_TOAST_MS,
      title: o.title,
      description: o.description,
      coalesce: o.coalesce,
      action: { label: t('actions.undo'), onAction: () => void redeem(o.token, o.onUndone) },
    })
    return latest
  }

  function undoLatest(): boolean {
    const id = latest
    if (id === null || !toasts.some((x) => x.id === id)) return false
    latest = null
    act(id)
    return true
  }

  return { offer, redeem, undoLatest }
}
