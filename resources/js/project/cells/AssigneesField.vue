<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtButton, VtDrawer, VtIcon, VtPopover } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import { useMediaQuery } from '@/composables/useMediaQuery'
import AssigneesPicker from './AssigneesPicker.vue'
import AssigneeStack from './AssigneeStack.vue'
import { useAssigneeAwayWarning } from './awayList'
import { useBlockedAssignees } from './assigneeContext'
import { namesOf } from '../assignees'
import type { Member } from '../types'

/**
 * M7.2a (Figma 182:28657 panel field, 182:28787): the task panel's Assignees value — the stack and
 * "Anna (primary), Bence, Tamás +2"; unassigned: "Unassigned" and Assign; without the edit right the
 * stack and a lock note, no picker. Opens the multi-select picker (a bottom sheet on a phone).
 */
const props = defineProps<{
  assignees: string[]
  members: Member[]
  canEdit: boolean
  me?: string
  taskTitle: string
  blocked?: string[]
  /** The task's projects: the private-project lock applies only to a task in this project alone. */
  projects?: { project_id: string }[] | null
}>()
const emit = defineEmits<{ change: [list: string[]] }>()
const { t, locale } = useI18n()
const open = ref(false)
const isPhone = useMediaQuery('(max-width: 767.98px)')
const warnAway = useAssigneeAwayWarning()
const injected = useBlockedAssignees(() => props.projects)
const blockedSubs = computed(() => props.blocked ?? injected.value)

const people = computed(() => namesOf(props.assignees, props.members, t('lanes.formerMember')))
const first = (name: string) => name.split(/\s+/).filter(Boolean)[0] ?? name
const summary = computed(() => {
  const [primary, ...others] = people.value
  if (!primary) return t('project.assignee.none')
  // One assignee: the full name, as before M7.2a ("primary" says nothing alone).
  if (others.length === 0) return primary.name
  const lang = locale.value === PSEUDO_LOCALE ? 'en' : locale.value
  const rest = new Intl.ListFormat(lang, { type: 'unit', style: 'short' }).format(others.slice(0, 2).map((p) => first(p.name)))
  const hidden = others.length - 2
  return hidden > 0 ? t('project.assignees.summaryMore', { primary: first(primary.name), rest, hidden }) : t('project.assignees.summaryMany', { primary: first(primary.name), rest })
})
const label = computed(() => t('project.assignees.pick', { title: props.taskTitle }))
function change(list: string[]) {
  const before = props.assignees
  emit('change', list)
  warnAway(props.members, before, list, (next) => emit('change', next))
}
</script>

<template>
  <div class="af" data-testid="assignees-field">
    <template v-if="!canEdit">
      <span class="af__row">
        <AssigneeStack v-if="assignees.length" :assignees="assignees" :members="members" />
        <VtIcon v-else name="user" :size="14" class="af__muted" />
        <span class="af__summary" :class="{ 'is-empty': !assignees.length }">{{ summary }}</span>
      </span>
      <span class="af__note" data-testid="assignees-readonly"><VtIcon name="lock" :size="12" />{{ t('project.assignees.readOnly') }}</span>
    </template>
    <template v-else-if="isPhone">
      <button type="button" class="af__row af__trigger" :aria-label="label" data-testid="assignees-trigger" @click="open = true">
        <AssigneeStack v-if="assignees.length" :assignees="assignees" :members="members" />
        <VtIcon v-else name="user" :size="14" class="af__muted" />
        <span class="af__summary" :class="{ 'is-empty': !assignees.length }">{{ summary }}</span>
        <VtIcon :name="assignees.length ? 'chevron-down' : 'plus'" :size="12" class="af__muted" />
      </button>
      <VtDrawer :open="open" side="bottom" handle :title="t('project.assignees.sheetTitle', { count: assignees.length })" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (open = v)">
        <AssigneesPicker v-if="open" :assignees="assignees" :members="members" :me="me" :blocked="blockedSubs" phone @change="change" />
        <template #footer>
          <VtButton block icon="check" data-testid="assignees-done" @click="open = false">{{ t('project.assignees.done') }}</VtButton>
        </template>
      </VtDrawer>
    </template>
    <VtPopover v-else v-model:open="open" :label="label" placement="bottom-start">
      <template #trigger>
        <span class="af__row af__trigger" data-testid="assignees-trigger">
          <AssigneeStack v-if="assignees.length" :assignees="assignees" :members="members" />
          <VtIcon v-else name="user" :size="14" class="af__muted" />
          <span class="af__summary" :class="{ 'is-empty': !assignees.length }">{{ summary }}</span>
          <VtIcon v-if="assignees.length" name="chevron-down" :size="12" class="af__muted" />
          <span v-else class="af__assign"><VtIcon name="plus" :size="16" />{{ t('project.assignees.assign') }}</span>
        </span>
      </template>
      <AssigneesPicker v-if="open" :assignees="assignees" :members="members" :me="me" :blocked="blockedSubs" @change="change" />
    </VtPopover>
  </div>
</template>

<style scoped>
.af {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-width: 0;
  width: 100%;
}
.af__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  padding: var(--vt-space-1) 0;
}
.af__trigger {
  all: unset;
  box-sizing: border-box;
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  width: 100%;
  min-width: 0;
  padding: var(--vt-space-1) 0;
  border-radius: var(--vt-radius-sm);
  cursor: pointer;
}
.af__trigger:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.af__summary {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.af__summary.is-empty {
  /* M7.12 e2e WCAG audit: tertiary is 3.6:1 on the dark panel — secondary is AA (the H43 pattern). */
  color: var(--vt-text-secondary);
}
.af__muted {
  flex: none;
  color: var(--vt-text-tertiary);
}
.af__assign {
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
}
.af__trigger:hover .af__assign,
.af__trigger:hover .af__summary {
  color: var(--vt-accent);
}
.af__note {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
</style>
