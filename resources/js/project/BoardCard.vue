<script setup lang="ts">
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import AssigneesCell from './cells/AssigneesCell.vue'
import { assigneesOf } from './assignees'
import DueCell from './cells/DueCell.vue'
import ApprovalBadge from '@/tasklevel/ApprovalBadge.vue'
import PriorityCell from './cells/PriorityCell.vue'
import type { ResolvedCard } from './lanes'
import type { BoardTask, Member, Priority } from './types'
import type { TaskMenuBinding } from './useTaskMenu'

/**
 * One board card (Figma 113:2662, 139:19947). What it shows follows the card appearance (M6.3 N2):
 * cover, assignee, dates, priority, labels and fields (the chips), subtask counter, attachment count.
 * The board owns dragging, selection and the keyboard; this is the card's face.
 */
const props = defineProps<{
  task: BoardTask
  members: Member[]
  canEdit: boolean
  today: string
  locale: string
  weekStart: number
  timeZone?: string
  chips: { text: string; color: string | null }[]
  me?: string
  card: ResolvedCard
  menu?: TaskMenuBinding<BoardTask>
  hrefOf?: (id: string) => string
}>()
const emit = defineEmits<{ update: [changes: Record<string, unknown>] }>()
const { t } = useI18n()

/** U3: a plain click on the title is the board's (it opens the panel on pointer-up); a modified one the browser's. */
function onLinkClick(event: MouseEvent) {
  if (!(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) && event.button === 0) event.preventDefault()
}
</script>

<template>
  <li class="card" :class="{ 'is-milestone': task.type === 'milestone' }" tabindex="0" :data-card-id="task.id">
    <div v-if="card.cover && task.cover" class="card__cover">
      <img :src="task.cover.url" :alt="task.cover.name" loading="lazy" draggable="false" />
      <span class="card__covername"><VtIcon name="image" :size="12" />{{ task.cover.name }}</span>
    </div>
    <p class="card__title">
      <span v-if="task.type === 'milestone'" class="card__kind card__kind--milestone" :class="{ 'is-done': task.completed }" :title="t('tasklevel.type.milestone')"><span class="sr">{{ t('tasklevel.type.milestone') }}</span></span>
      <span v-else-if="task.type === 'approval'" class="card__kind card__kind--approval" :title="t('tasklevel.type.approval')"><VtIcon name="user-check" :size="12" /><span class="sr">{{ t('tasklevel.type.approval') }}</span></span>
      <a class="card__link" :href="hrefOf ? hrefOf(task.id) : undefined" draggable="false" tabindex="-1" data-testid="task-link" @click="onLinkClick">{{ task.title }}</a>
    </p>
    <ApprovalBadge v-if="task.type === 'approval' && me" :task="task" :me="me" class="card__badge" />
    <!-- M6.10 (Figma 153:25915): a milestone card — the diamond, a warning outline, its date in warning, a "Milestone" badge. -->
    <span v-if="task.type === 'milestone'" class="card__badge card__milestone">{{ t('card.milestone') }}</span>
    <p v-if="chips.length > 0" class="card__chips">
      <span v-for="chip in chips" :key="chip.text" class="card__chip" :class="{ 'is-plain': !chip.color }" :style="chip.color ? { '--chip': chip.color } : undefined">{{ chip.text }}</span>
    </p>
    <div class="card__meta">
      <span v-if="task.blocked" class="card__sub card__sub--blocked" :title="t('project.waiting.blocked')"><VtIcon name="clock" :size="12" /><span class="sr">{{ t('project.waiting.blocked') }}</span></span>
      <span v-if="task.recurrence" class="card__sub" :title="t('project.repeat.repeats')"><VtIcon name="repeat" :size="12" /><span class="sr">{{ t('project.repeat.repeats') }}</span></span>
      <DueCell v-if="card.due" compact :task="task" :today="today" :locale="locale" :week-start="weekStart" :time-zone="timeZone" :disabled="!canEdit" @change="(iso) => emit('update', { due_on: iso })" />
      <span v-if="card.subtasks && task.subtasks.total > 0" class="card__sub" :title="t('project.subtasks', { done: task.subtasks.done, total: task.subtasks.total })">
        <VtIcon name="branch" :size="12" /><span aria-hidden="true">{{ task.subtasks.done }}/{{ task.subtasks.total }}</span>
      </span>
      <span v-if="card.files && (task.files ?? 0) > 0" class="card__sub" :title="t('files.count', { count: task.files ?? 0 })">
        <VtIcon name="paperclip" :size="12" /><span aria-hidden="true">{{ task.files }}</span><span class="sr">{{ t('files.count', { count: task.files ?? 0 }) }}</span>
      </span>
      <span v-if="(task.comments ?? 0) > 0" class="card__sub" :title="t('project.commentCount', { count: task.comments ?? 0 })">
        <VtIcon name="message" :size="12" /><span aria-hidden="true">{{ task.comments }}</span><span class="sr">{{ t('project.commentCount', { count: task.comments ?? 0 }) }}</span>
      </span>
      <span class="card__spacer" />
      <PriorityCell v-if="card.priority" :priority="task.priority" :task-title="task.title" :disabled="!canEdit" @change="(p: Priority) => emit('update', { priority: p })" />
      <button v-if="menu" type="button" class="icon card__more" :aria-label="t('taskMenu.label', { title: task.title })" data-testid="task-more" @click.stop="menu.openFrom(task, $event.currentTarget as HTMLElement)"><VtIcon name="more" :size="14" /></button>
      <AssigneesCell v-if="card.assignee" :assignees="assigneesOf(task)" :members="members" :me="me" :task-title="task.title" :disabled="!canEdit" @change="(list) => emit('update', { assignees: list })" />
    </div>
  </li>
</template>

<style scoped>
.card {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  cursor: grab;
  touch-action: none;
  transition: opacity var(--vt-motion-fast-duration) var(--vt-motion-fast-easing);
  -webkit-touch-callout: none;
  -webkit-user-select: none;
  user-select: none;
}
.card:focus-visible,
.icon:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.card__sub--blocked {
  color: var(--vt-status-warning);
}
.card__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
  margin: 0;
}
.card__chip {
  max-width: 100%;
  padding: 0 var(--vt-space-2);
  overflow: hidden;
  border-radius: var(--vt-radius-full);
  /* H43: app/* hues are for AppIcon / GlowLine only — text takes a text token (AA in both themes); the hue tints the chip. */
  background: color-mix(in srgb, var(--chip) 22%, transparent);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.card__chip.is-plain {
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
}
.card__link {
  color: inherit;
  text-decoration: none;
  -webkit-user-drag: none;
}
.icon {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.icon:hover {
  background: var(--vt-surface-hover);
}
.card__more {
  opacity: 0;
}
.card:hover .card__more,
.card:focus-within .card__more,
.card.is-context .card__more {
  opacity: 1;
}
@media (pointer: coarse) {
  .card__more {
    opacity: 1;
  }
}
.card.is-done .card__title {
  color: var(--vt-text-secondary);
  text-decoration: line-through;
}
.card__cover {
  position: relative;
  height: calc(var(--vt-space-10) * 3);
  margin: calc(var(--vt-space-3) * -1) calc(var(--vt-space-3) * -1) 0;
  overflow: hidden;
  border-radius: var(--vt-radius-md) var(--vt-radius-md) 0 0;
}
.card__cover img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
  pointer-events: none;
}
.card__covername {
  position: absolute;
  bottom: var(--vt-space-2);
  left: var(--vt-space-2);
  display: inline-flex;
  max-width: calc(100% - var(--vt-space-4));
  align-items: center;
  gap: var(--vt-space-1);
  padding: var(--vt-space-1) var(--vt-space-2);
  overflow: hidden;
  border-radius: var(--vt-radius-sm);
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
@media (max-width: 640px) {
  .card__cover {
    height: calc(var(--vt-space-12) * 2);
  }
}
.card__kind {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-3);
  height: var(--vt-space-3);
  margin-right: var(--vt-space-1);
  vertical-align: -1px;
}
.card.is-milestone {
  border-color: var(--vt-status-warning);
}
.card.is-milestone :deep(.due:not([data-state='overdue'])) {
  color: var(--vt-status-warning);
}
.card__milestone {
  padding: calc(var(--vt-space-1) * 0.75) var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
  font: var(--vt-type-caption);
}
.card__kind--milestone {
  box-sizing: border-box;
  width: calc(var(--vt-space-3) - var(--vt-space-1) / 4);
  height: calc(var(--vt-space-3) - var(--vt-space-1) / 4);
  margin: 0 var(--vt-space-2) 0 calc(var(--vt-space-1) / 2);
  border: 1.5px solid var(--vt-status-warning);
  border-radius: calc(var(--vt-radius-sm) / 4);
  transform: rotate(45deg);
}
.card__kind--milestone.is-done {
  background: var(--vt-status-warning);
}
.card__kind--approval {
  color: var(--vt-status-info);
}
.card__badge {
  align-self: flex-start;
}
.card__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  overflow-wrap: anywhere;
}
.card__meta {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.card__spacer {
  flex: 1;
}
.card__sub {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
/* M6.1 (U4): compact density — tighter cards, 8 px gaps. */
:root[data-density='compact'] .card {
  gap: var(--vt-space-1);
  padding: var(--vt-space-2);
}
</style>
