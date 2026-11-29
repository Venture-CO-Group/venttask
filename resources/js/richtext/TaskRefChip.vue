<script setup lang="ts">
import { computed } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { cardOf, followTaskLink, slugOf, taskHref } from './taskRefs'

/**
 * A task link (M6.2 T9, Figma 139:20343): a live chip — status mark by type (circle, diamond,
 * approval square), the title, then its section or "Done". A real link: a plain click opens the
 * task in the panel, ⌘/Ctrl- or middle-click in a new tab. A task the viewer may not see is the
 * "Restricted task" chip: no title, no project, nothing that says whether it exists (rules 1, 2).
 * In the editor (`static`) it is not a link.
 */
const props = defineProps<{ id: string; workspace: string; static?: boolean }>()
const { t } = useI18n()
const card = computed(() => cardOf(props.workspace, props.id))
const slug = computed(() => slugOf(props.workspace))
const status = computed(() => (card.value?.completed ? t('richtext.taskRef.done') : (card.value?.section_name ?? '')))
</script>

<template>
  <span v-if="!card" class="tref tref--loading" data-testid="task-ref" data-state="loading" :aria-label="t('richtext.taskRef.loading')">
    <VtIcon name="hash" :size="12" /><span class="tref__title">{{ t('richtext.taskRef.loading') }}</span>
  </span>
  <span v-else-if="card.restricted" class="tref tref--restricted" data-testid="task-ref" data-state="restricted">
    <VtIcon name="eye-off" :size="12" /><span class="tref__title">{{ t('richtext.taskRef.restricted') }}</span>
  </span>
  <component
    :is="static || !slug ? 'span' : 'a'"
    v-else
    class="tref"
    :class="{ 'is-done': card.completed }"
    :href="static || !slug ? undefined : taskHref(slug, id)"
    data-testid="task-ref"
    data-state="visible"
    @click="!static && slug ? followTaskLink($event, slug, id) : undefined"
  >
    <span class="tref__mark" :class="`tref__mark--${card.type ?? 'task'}`" aria-hidden="true" />
    <span class="tref__title">{{ card.title }}</span>
    <span v-if="status" class="tref__status">· {{ status }}</span>
  </component>
</template>

<style scoped>
.tref {
  display: inline-flex;
  gap: calc(var(--vt-space-1) * 1.5);
  align-items: center;
  max-width: 100%;
  padding: calc(var(--vt-space-1) / 2) var(--vt-space-2);
  box-sizing: border-box;
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-accent-soft);
  color: var(--vt-accent);
  font: var(--vt-type-body-s);
  font-weight: var(--vt-weight-medium);
  text-decoration: none;
  vertical-align: baseline;
  white-space: nowrap;
}
a.tref:hover,
a.tref:focus-visible {
  background: var(--vt-surface-hover);
}
.tref__title {
  overflow: hidden;
  text-overflow: ellipsis;
}
.tref.is-done .tref__title {
  text-decoration: line-through;
}
.tref__status {
  flex: none;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tref__mark {
  flex: none;
  width: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1.5px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
}
.tref.is-done .tref__mark {
  border-color: var(--vt-status-success);
  background: var(--vt-status-success);
}
.tref__mark--milestone {
  border-color: var(--vt-status-warning);
  border-radius: 1px;
  transform: rotate(45deg) scale(0.85);
}
.tref__mark--approval {
  border-color: var(--vt-status-info);
  border-radius: calc(var(--vt-radius-sm) / 2);
}
.tref--restricted,
.tref--loading {
  border-color: transparent;
  background: var(--vt-surface-3);
  /* Figma draws text/tertiary here; secondary keeps AA contrast on surface/3 in both themes. */
  color: var(--vt-text-secondary);
}
</style>
