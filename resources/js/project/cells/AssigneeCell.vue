<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtPopover } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { Member } from '../types'

/** The assignee picker of a row or card (UI/UX 5.3: a cell opens its picker, not the panel). */
const props = defineProps<{ assignee: string | null; members: Member[]; disabled?: boolean; taskTitle: string }>()
const emit = defineEmits<{ change: [sub: string | null] }>()
const { t } = useI18n()
const open = ref(false)

const current = computed(() => props.members.find((m) => m.sub === props.assignee) ?? null)
const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => Array.from(w)[0]?.toUpperCase()).join('') || '?'

function choose(sub: string | null) {
  open.value = false
  if (sub !== props.assignee) emit('change', sub)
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
    <ul class="pick">
      <li><button type="button" class="pick__item" @click="choose(null)">{{ t('project.assignee.none') }}</button></li>
      <li v-for="m in members" :key="m.sub">
        <button type="button" class="pick__item" :aria-pressed="m.sub === assignee" @click="choose(m.sub)">
          <span class="avatar" aria-hidden="true">{{ initials(m.name) }}</span>{{ m.name }}
        </button>
      </li>
    </ul>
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
.pick {
  display: flex;
  flex-direction: column;
  max-height: calc(var(--vt-space-14) * 5);
  margin: 0;
  padding: 0;
  overflow: auto;
  list-style: none;
}
.pick__item {
  all: unset;
  box-sizing: border-box;
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  width: 100%;
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.pick__item:hover,
.pick__item:focus-visible,
.pick__item[aria-pressed='true'] {
  background: var(--vt-surface-hover);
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
