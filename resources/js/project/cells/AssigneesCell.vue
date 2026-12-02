<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtButton, VtDrawer, VtPopover } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useMediaQuery } from '@/composables/useMediaQuery'
import AssigneesPicker from './AssigneesPicker.vue'
import AssigneeStack from './AssigneeStack.vue'
import { useAssigneeAwayWarning } from './awayList'
import { useBlockedAssignees } from './assigneeContext'
import type { Member } from '../types'

/**
 * M7.2a (Figma 182:28657, 182:28818): the assignees of a board card or a list row — the avatar stack
 * (or an empty slot); it opens the multi-select picker, a bottom sheet on a phone. Read-only: the stack
 * only (who may not edit sees who is assigned, never a picker).
 */
const props = defineProps<{
  assignees: string[]
  members: Member[]
  disabled?: boolean
  taskTitle: string
  me?: string
  blocked?: string[]
  /** The task's projects, when known (board and list rows carry none: nobody is locked there). */
  projects?: { project_id: string }[] | null
}>()
const emit = defineEmits<{ change: [list: string[]] }>()
const { t } = useI18n()
const open = ref(false)
const isPhone = useMediaQuery('(max-width: 767.98px)')
const warnAway = useAssigneeAwayWarning()
const injected = useBlockedAssignees(() => props.projects)
const blockedSubs = computed(() => props.blocked ?? injected.value)

const label = computed(() => t('project.assignees.pick', { title: props.taskTitle }))
function change(list: string[]) {
  const before = props.assignees
  emit('change', list)
  // M6.1: someone out of office is assigned anyway; the warning offers the person who covers.
  warnAway(props.members, before, list, (next) => emit('change', next))
}
</script>

<template>
  <span v-if="disabled" class="cell">
    <AssigneeStack v-if="assignees.length" :assignees="assignees" :members="members" />
    <span v-else class="cell__empty" :title="t('project.assignee.none')"><span class="sr">{{ t('project.assignee.none') }}</span></span>
  </span>
  <template v-else-if="isPhone">
    <button type="button" class="cell cell__trigger" :aria-label="label" data-testid="assignees-trigger" @click.stop="open = true">
      <AssigneeStack v-if="assignees.length" :assignees="assignees" :members="members" />
      <span v-else class="cell__empty" />
    </button>
    <VtDrawer :open="open" side="bottom" handle :title="t('project.assignees.sheetTitle', { count: assignees.length })" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (open = v)">
      <AssigneesPicker v-if="open" :assignees="assignees" :members="members" :me="me" :blocked="blockedSubs" phone @change="change" />
      <template #footer>
        <VtButton block icon="check" data-testid="assignees-done" @click="open = false">{{ t('project.assignees.done') }}</VtButton>
      </template>
    </VtDrawer>
  </template>
  <VtPopover v-else v-model:open="open" :label="label" placement="bottom-end">
    <template #trigger>
      <span class="cell cell__trigger" data-testid="assignees-trigger" :title="label">
        <AssigneeStack v-if="assignees.length" :assignees="assignees" :members="members" />
        <span v-else class="cell__empty"><span class="sr">{{ t('project.assignee.none') }}</span></span>
      </span>
    </template>
    <AssigneesPicker v-if="open" :assignees="assignees" :members="members" :me="me" :blocked="blockedSubs" @change="change" />
  </VtPopover>
</template>

<style scoped>
.cell {
  display: inline-flex;
  align-items: center;
}
.cell__trigger {
  all: unset;
  display: inline-flex;
  align-items: center;
  border-radius: var(--vt-radius-full);
  cursor: pointer;
}
.cell__trigger:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.cell__empty {
  display: inline-block;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border: 1px dashed var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
