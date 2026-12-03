import { computed, type ComputedRef } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { requestJson } from '@/http'
import type { ShellProps, WorkspaceItem } from '@/shell'

/**
 * M7.13 (ADR-0026; Figma 167:26646): copy a task into another of my workspaces. The workspaces come
 * from the server (the shell's switcher list, computed from my memberships); the target's projects
 * and sections from the target itself (`copy-destinations`, under its own scope).
 */
export const COPY_OPTIONS = ['subtasks', 'description', 'labels', 'custom_fields', 'due_dates'] as const
export type CopyOption = (typeof COPY_OPTIONS)[number]

export interface CopyDestination {
  id: string
  name: string
  /** Editor or more there: a task may be added (the others are "View only"). */
  can_add: boolean
  sections: { id: string; name: string }[]
}

export interface CopyBody {
  workspace_id: string
  project_id: string | null
  section_id: string | null
  options: Record<CopyOption, boolean>
}

export interface CopyAnswer {
  data: {
    id: string
    workspace: { id: string; slug: string; name: string }
    project: { id: string; name: string } | null
    section: { id: string; name: string } | null
    tasks: number
  }
  skipped: { labels: string[]; fields: string[]; assignees: number }
  undo_token: string
  undo_expires_at: string
}

export const copyWorkspaceApi = {
  destinations: (slug: string) => requestJson<{ projects: CopyDestination[] }>('GET', `/api/v1/w/${slug}/copy-destinations`),
  /** One Idempotency-Key per attempt: a Retry sends the same key and body (the copy happens once). */
  copy: (slug: string, taskId: string, body: CopyBody, key: string) =>
    requestJson<CopyAnswer>('POST', `/api/v1/w/${slug}/tasks/${taskId}/copy-to-workspace`, body, { 'Idempotency-Key': key }),
}

/** My workspaces as the server lists them (the shell prop); [] outside an Inertia page. Call in setup. */
export function myWorkspaces(): ComputedRef<WorkspaceItem[]> {
  let page: ReturnType<typeof usePage<{ shell: ShellProps | null }>> | null = null
  try {
    page = usePage<{ shell: ShellProps | null }>()
  } catch {
    page = null
  }
  return computed(() => page?.props?.shell?.workspaces ?? [])
}

/** Where the copy may go: every workspace of mine but this one. */
export function otherWorkspaces(all: WorkspaceItem[], currentSlug: string): WorkspaceItem[] {
  return all.filter((w) => w.slug !== currentSlug)
}
