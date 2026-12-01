import { reactive } from 'vue'

/**
 * M6.5 T6: the template dialogs live once in the shell; any menu opens them — the sidebar's and the
 * header's project menu ("Save as template…"), a task's menu ("Save as task template…"), the
 * sidebar's + and the Projects page's + (the New project gallery).
 */
export const saveTemplateDialog = reactive<{ open: boolean; kind: 'project' | 'task'; id: string; name: string; projectId: string | null; projectName: string | null; due: string | null }>({
  open: false, kind: 'project', id: '', name: '', projectId: null, projectName: null, due: null,
})

/** M6.10 (Figma 156:26299): a task's dialog knows its project ("Available in: This project") and its due day (the "+N days"). */
export function openSaveTemplate(kind: 'project' | 'task', id: string, name: string, extra: { projectId?: string | null; projectName?: string | null; due?: string | null } = {}): void {
  Object.assign(saveTemplateDialog, { open: true, kind, id, name, projectId: extra.projectId ?? null, projectName: extra.projectName ?? null, due: extra.due ?? null })
}

/** M6.10 (Figma 156:26037): the template manager — opened from "New task ▾" (task templates of this project). */
export const templateManager = reactive<{ open: boolean; projectId: string | null; projectName: string; tab: 'task' | 'project'; focus: string | null }>({
  open: false, projectId: null, projectName: '', tab: 'task', focus: null,
})

export function openTemplateManager(projectId: string | null, projectName: string, tab: 'task' | 'project' = 'task', focus: string | null = null): void {
  Object.assign(templateManager, { open: true, projectId, projectName, tab, focus })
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
