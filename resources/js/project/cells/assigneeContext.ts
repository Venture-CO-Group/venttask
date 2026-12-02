import { computed, inject, provide, type ComputedRef, type InjectionKey, type Ref } from 'vue'

/**
 * M7.2a (Figma 182:28632, rule 2): in a private project only its members can be assigned. The page
 * knows who is not a member (when it can tell); every assignee picker under it reads it from here.
 */
const BLOCKED: InjectionKey<Ref<string[]> | ComputedRef<string[]>> = Symbol('assignee-blocked')

export function provideBlockedAssignees(blocked: Ref<string[]> | ComputedRef<string[]>): void {
  provide(BLOCKED, blocked)
}

export function useBlockedAssignees(): ComputedRef<string[]> {
  const blocked = inject(BLOCKED, null)
  return computed(() => blocked?.value ?? [])
}
