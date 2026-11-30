import { reactive } from 'vue'

/**
 * M6.5 T6: the template dialogs live once in the shell; any menu opens them — the sidebar's and the
 * header's project menu ("Save as template…"), a task's menu ("Save as task template…"), the
 * sidebar's + and the Projects page's + (the New project gallery).
 */
export const saveTemplateDialog = reactive<{ open: boolean; kind: 'project' | 'task'; id: string; name: string }>({ open: false, kind: 'project', id: '', name: '' })

export function openSaveTemplate(kind: 'project' | 'task', id: string, name: string): void {
  Object.assign(saveTemplateDialog, { open: true, kind, id, name })
}

/** `folderId`: "New project in folder" (M6.10, Figma 152:25801) — the new project lands in that folder. */
export const newProjectDialog = reactive<{ open: boolean; folderId: string | null }>({ open: false, folderId: null })

export function openNewProject(folderId: string | null = null): void {
  newProjectDialog.folderId = typeof folderId === 'string' ? folderId : null
  newProjectDialog.open = true
}

/** Saved or applied: the "New task ▾" menu and the gallery read their lists again. */
export const TEMPLATES_CHANGED = 'venttask:templates-changed'
export function templatesChanged(): void {
  if (typeof window !== 'undefined') window.dispatchEvent(new CustomEvent(TEMPLATES_CHANGED))
}
