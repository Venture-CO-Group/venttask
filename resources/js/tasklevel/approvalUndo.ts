import { reactive } from 'vue'

/**
 * M6.10 (Figma 153:25694 dev note 2): after a decision the row offers Undo for the server's 60 s
 * window. The token is kept here per task — the panel, My Day and the Inbox show the same one — and
 * forgotten when it runs out or was used.
 */
const tokens = reactive(new Map<string, string>())
export const UNDO_WINDOW_MS = 60_000

export function keepUndo(taskId: string, token: string | null | undefined): void {
  if (!token) return
  tokens.set(taskId, token)
  setTimeout(() => tokens.get(taskId) === token && tokens.delete(taskId), UNDO_WINDOW_MS)
}
export const undoFor = (taskId: string): string | null => tokens.get(taskId) ?? null
export const dropUndo = (taskId: string): void => void tokens.delete(taskId)
