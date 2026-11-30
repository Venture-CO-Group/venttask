<script setup lang="ts">
import { computed } from 'vue'
import { VtAvatar, VtIcon } from '@venture-co-group/ui'
import { PSEUDO_LOCALE, useI18n } from '@/i18n'
import { shortDate } from '@/project/dates'
import { cardOf, followTaskLink, slugOf, taskHref } from './taskRefs'

/**
 * M6.6 E2 (Figma 144:23628 pin 2): a task embedded in a project doc as a live card — status mark,
 * title, then project · section (or Done) · assignee · due, and the assignee's avatar. The same
 * per-viewer card as the task chip (M6.2 T9): a task the reader may not see is the "Restricted
 * task" card, with nothing that tells whether it exists (rules 1, 2). In the editor it is static.
 */
const props = defineProps<{ id: string; workspace: string; static?: boolean }>()
const { t, locale } = useI18n()
const card = computed(() => cardOf(props.workspace, props.id))
const slug = computed(() => slugOf(props.workspace))
const facts = computed(() => {
  const c = card.value
  if (!c || c.restricted) return ''
  return [
    c.project_name ?? '',
    c.completed ? t('richtext.taskRef.done') : (c.section_name ?? ''),
    c.assignee?.name ?? '',
    c.due_on ? t('docs.card.due', { date: shortDate(c.due_on, locale.value === PSEUDO_LOCALE ? 'en' : locale.value) }) : '',
  ].filter((x) => x !== '').join(' · ')
})
</script>

<template>
  <div v-if="!card" class="tcard tcard--muted" data-testid="task-card" data-state="loading">
    <VtIcon name="hash" :size="14" /><span class="tcard__title">{{ t('richtext.taskRef.loading') }}</span>
  </div>
  <div v-else-if="card.restricted" class="tcard tcard--muted" data-testid="task-card" data-state="restricted">
    <VtIcon name="eye" :size="14" /><span class="tcard__title">{{ t('richtext.taskRef.restricted') }}</span>
  </div>
  <component
    :is="static || !slug ? 'div' : 'a'"
    v-else
    class="tcard"
    :class="{ 'is-done': card.completed }"
    :href="static || !slug ? undefined : taskHref(slug, id)"
    data-testid="task-card"
    data-state="visible"
    @click="!static && slug ? followTaskLink($event, slug, id) : undefined"
  >
    <span class="tcard__mark" :class="`tcard__mark--${card.type ?? 'task'}`" aria-hidden="true" />
    <span class="tcard__main">
      <span class="tcard__title">{{ card.title }}</span>
      <span v-if="facts" class="tcard__facts">{{ facts }}</span>
    </span>
    <VtAvatar v-if="card.assignee" :name="card.assignee.name" size="sm" alt="" />
  </component>
</template>

<style scoped>
.tcard {
  display: flex;
  gap: var(--vt-space-3);
  align-items: center;
  margin: 0 0 var(--vt-space-2);
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  text-decoration: none;
}
a.tcard:hover,
a.tcard:focus-visible {
  background: var(--vt-surface-hover);
}
.tcard__main {
  display: grid;
  flex: 1;
  gap: calc(var(--vt-space-1) / 2);
  min-width: 0;
}
.tcard__title {
  overflow: hidden;
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tcard.is-done .tcard__title {
  text-decoration: line-through;
}
.tcard__facts {
  overflow: hidden;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tcard__mark {
  flex: none;
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1.5px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
}
.tcard.is-done .tcard__mark {
  border-color: var(--vt-status-success);
  background: var(--vt-status-success);
}
.tcard__mark--milestone {
  border-color: var(--vt-status-warning);
  border-radius: 2px;
  transform: rotate(45deg) scale(0.8);
}
.tcard__mark--approval {
  border-color: var(--vt-status-info);
  border-radius: var(--vt-radius-sm);
}
.tcard--muted {
  border-color: transparent;
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
}
</style>
