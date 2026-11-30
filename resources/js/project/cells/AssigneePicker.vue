<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { VtIcon } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import { awayBadge } from '@/settings/away'
import type { Member } from '../types'

/**
 * Figma 114:5098 "Assignee": search, people (me first), Unassigned. Invites come with M3.1.
 * M6.1: someone out of office shows "Out until …" (Figma 135:16380); the parent warns after choosing.
 */
const props = defineProps<{ assignee: string | null; members: Member[]; me?: string }>()
const emit = defineEmits<{ choose: [sub: string | null] }>()
const { t, locale } = useI18n()
const lang = () => (locale.value === PSEUDO_LOCALE ? 'en' : locale.value)
const query = ref('')
const input = ref<HTMLInputElement>()
onMounted(() => void nextTick(() => input.value?.focus()))

const people = computed(() => {
  const q = query.value.trim().toLocaleLowerCase()
  const list = props.members.filter((m) => q === '' || m.name.toLocaleLowerCase().includes(q))
  return [...list].sort((a, b) => (a.sub === props.me ? -1 : b.sub === props.me ? 1 : 0))
})
const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => Array.from(w)[0]?.toUpperCase()).join('') || '?'
</script>

<template>
  <div class="picker">
    <label class="picker__search">
      <VtIcon name="search" :size="14" />
      <input ref="input" v-model="query" type="search" :placeholder="t('project.panel.searchPeople')" :aria-label="t('project.panel.searchPeople')" />
    </label>
    <ul class="picker__list">
      <li v-for="m in people" :key="m.sub">
        <button type="button" class="picker__item" :aria-pressed="m.sub === assignee" @click="emit('choose', m.sub)">
          <span class="picker__avatar" aria-hidden="true">{{ initials(m.name) }}</span>
          <span class="picker__name">{{ m.sub === me ? t('project.panel.me', { name: m.name }) : m.name }}</span>
          <span v-if="m.role === 'guest'" class="picker__meta">{{ t('workspace.role.guest') }}</span>
          <span v-if="m.away" class="picker__meta picker__away" data-testid="picker-away"><VtIcon name="calendar" :size="12" />{{ awayBadge(t, lang(), m.away) }}</span>
          <VtIcon v-if="m.sub === assignee" name="check" :size="14" />
        </button>
      </li>
      <li v-if="people.length === 0" class="picker__empty">{{ t('project.panel.noPeople') }}</li>
    </ul>
    <button type="button" class="picker__item picker__none" @click="emit('choose', null)">
      <VtIcon name="ban" :size="14" />{{ t('project.assignee.none') }}
    </button>
  </div>
</template>

<style scoped>
.picker {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  width: calc(var(--vt-space-14) * 4);
}
.picker__search {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
}
.picker__search input {
  flex: 1;
  min-width: 0;
  border: 0;
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  outline: none;
}
.picker__list {
  display: flex;
  flex-direction: column;
  max-height: calc(var(--vt-space-14) * 4);
  margin: 0;
  padding: 0;
  overflow: auto;
  list-style: none;
}
.picker__item {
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
.picker__item:hover,
.picker__item:focus-visible,
.picker__item[aria-pressed='true'] {
  background: var(--vt-surface-hover);
}
.picker__none {
  border-top: 1px solid var(--vt-border-subtle);
  border-radius: 0;
  color: var(--vt-text-secondary);
}
.picker__avatar {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
  font: var(--vt-type-mono-s);
}
.picker__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.picker__away {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-status-warning);
}
.picker__meta,
.picker__empty {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.picker__empty {
  padding: var(--vt-space-2);
}
</style>
