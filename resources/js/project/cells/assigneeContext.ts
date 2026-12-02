import { computed, inject, provide, type ComputedRef, type InjectionKey, type Ref } from 'vue'

/**
 * M7.2a (Figma 182:28632, rule 2): who may not be assigned in this project (a private project: its
 * non-members). The page reads it; every assignee picker under it asks here.
 *
 * Only for a task that lives in this project alone: a task also in another project may take someone
 * who sees that other project (the server decides), so then nobody is locked. A task whose placements
 * are not known (board and list rows carry none) locks nobody either — the server still refuses.
 */
interface BlockedContext {
  projectId: string
  blocked: Ref<string[]> | ComputedRef<string[]>
}
const BLOCKED: InjectionKey<BlockedContext> = Symbol('assignee-blocked')

export function provideBlockedAssignees(projectId: string, blocked: Ref<string[]> | ComputedRef<string[]>): void {
  provide(BLOCKED, { projectId, blocked })
}

export function useBlockedAssignees(projects: () => { project_id: string }[] | null | undefined): ComputedRef<string[]> {
  const context = inject(BLOCKED, null)
  return computed(() => {
    const placed = projects()
    if (!context || !placed || placed.length !== 1 || placed[0]!.project_id !== context.projectId) return []
    return context.blocked.value
  })
}
