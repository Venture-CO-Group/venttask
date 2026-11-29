<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtPopover } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import AssigneePicker from './AssigneePicker.vue'
import { useAwayWarning } from '@/settings/away'
import type { Member } from '../types'

/** The assignee picker of a row or card (UI/UX 5.3: a cell opens its picker, not the panel). */
const props = defineProps<{ assignee: string | null; members: Member[]; disabled?: boolean; taskTitle: string }>()
const emit = defineEmits<{ change: [sub: string | null] }>()
const { t } = useI18n()
const open = ref(false)

const current = computed(() => props.members.find((m) => m.sub === props.assignee) ?? null)
const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => Array.from(w)[0]?.toUpperCase()).join('') || '?'

const warnAway = useAwayWarning()
function choose(sub: string | null) {
  open.value = false
  if (sub === props.assignee) return
  emit('change', sub)
  // M6.1: assigned anyway (never blocked); the toast offers the person who covers.
  warnAway(props.members.find((m) => m.sub === sub), (delegate) => emit('change', delegate))
}
</script>

<template>
  <span v-if="disabled" class="avatar" :class="{ 'is-empty': !current }" :title="current?.name">
    <span v-if="current" aria-hidden="true">{{ initials(current.name) }}</span>
    <span class="sr">{{ current ? t('project.assignee.is', { name: current.name }) : t('project.assignee.none') }}</span>
  </span>
  <VtPopover v-else v-model:open="open" :label="t('project.assignee.pick', { title: taskTitle })" placement="bottom-end">
    <template #trigger>
      <span class="avatar" :class="{ 'is-empty': !current }" :title="current?.name ?? t('project.assignee.none')">
        <span v-if="current" aria-hidden="true">{{ initials(current.name) }}</span>
        <span class="sr">{{ current ? t('project.assignee.is', { name: current.name }) : t('project.assignee.none') }}</span>
      </span>
    </template>
    <AssigneePicker :assignee="assignee" :members="members" @choose="choose" />
  </VtPopover>
</template>

<style scoped>
.avatar {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
  font: var(--vt-type-mono-s);
}
.avatar.is-empty {
  border: 1px dashed var(--vt-border-strong);
  background: transparent;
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
