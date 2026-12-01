<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { VtAvatar, VtCheckbox, VtIcon, VtInput } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { fold, type PlanLine } from './api'

/**
 * M6.9 (Figma 162:26644 + dev note 4): a plan step that needs a person Claude could not match — a
 * warning block "Assign “…” to “Anna” — 2 matches" with a searchable "Pick a member" list of the
 * workspace's members (name and project membership — never an e-mail; members only). Unticking the
 * step resolves it as well; Apply waits for the rest (AssistantDialog).
 */
const props = defineProps<{ line: PlanLine; text: string; meta?: string; selected: boolean; picked: string | null; members: { sub: string; name: string }[]; open: boolean; pickLabel: string }>()
const emit = defineEmits<{ toggle: [on: boolean]; open: []; pick: [sub: string] }>()
const { t } = useI18n()
const query = ref('')
const search = ref<HTMLElement | null>(null)

const pickedName = computed(() => props.members.find((m) => m.sub === props.picked)?.name ?? null)
const candidates = computed(() => {
  const q = fold(query.value.trim())
  return props.members.filter((m) => q === '' || fold(m.name).includes(q)).slice(0, 50)
})
function membership(sub: string): string | null {
  const inProject = props.line.view.in_project
  if (!inProject) return null
  return inProject.includes(sub) ? (props.line.view.project ?? '') : t('assistant.pick.notInProject')
}
async function toggleOpen() {
  if (!props.open) query.value = props.line.view.unknown_assignee ?? ''
  emit('open')
  await nextTick()
  search.value?.querySelector('input')?.focus()
}
</script>

<template>
  <div class="ps" data-testid="assistant-person">
    <div class="ps__head">
      <VtCheckbox :model-value="selected" @update:model-value="(v: boolean) => emit('toggle', v)"><span class="ps__sr">{{ text }}</span></VtCheckbox>
      <VtIcon name="user" :size="14" class="ps__icon" aria-hidden="true" />
      <span class="ps__text">{{ text }}</span>
    </div>
    <span v-if="meta" class="ps__meta">{{ meta }}</span>
    <button type="button" class="ps__button" :aria-expanded="open" :aria-label="pickLabel" data-testid="assistant-pick" @click="toggleOpen">
      <span :class="{ 'is-placeholder': !pickedName }">{{ pickedName ?? t('assistant.value.pick') }}</span>
      <VtIcon name="chevron-down" :size="12" aria-hidden="true" />
    </button>
    <div v-if="open" ref="search" class="ps__picker">
      <VtInput v-model="query" size="sm" icon="search" :aria-label="t('assistant.pick.search')" :placeholder="t('assistant.pick.search')" data-testid="assistant-pick-search" />
      <ul class="ps__options" role="listbox" :aria-label="pickLabel">
        <li v-for="m in candidates" :key="m.sub" role="option" :aria-selected="picked === m.sub">
          <button type="button" class="ps__option" :class="{ 'is-on': picked === m.sub }" :data-sub="m.sub" data-testid="assistant-pick-option" @click="emit('pick', m.sub)">
            <VtAvatar :name="m.name" size="sm" alt="" />
            <span class="ps__option-text"
              ><span class="ps__name">{{ m.name }}</span><span v-if="membership(m.sub) !== null" class="ps__meta">{{ membership(m.sub) }}</span></span
            >
            <VtIcon v-if="picked === m.sub" name="check" :size="14" aria-hidden="true" class="ps__check" />
          </button>
        </li>
        <li v-if="!candidates.length" class="ps__meta ps__none">{{ t('assistant.pick.none') }}</li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
/* 162:26644: warning-soft with a warning line, 10 px corners; the list is a popover surface. */
.ps {
  display: grid;
  justify-items: start;
  gap: var(--vt-space-2);
  width: 100%;
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
  border: 1px solid var(--vt-status-warning);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-status-warning-soft);
}
.ps__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  width: 100%;
}
.ps__icon {
  flex: none;
  color: var(--vt-text-secondary);
}
.ps__text {
  flex: 1 1 auto;
  min-width: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  overflow-wrap: anywhere;
}
.ps__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ps__button {
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  padding: calc(var(--vt-space-1) * 1.5) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.ps__button .is-placeholder {
  color: var(--vt-text-secondary);
}
.ps__button:focus-visible,
.ps__option:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.ps__picker {
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
  width: min(100%, calc(var(--vt-space-14) * 5.36));
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
  box-shadow: var(--vt-elevation-popover);
}
.ps__options {
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
  max-height: calc(var(--vt-space-14) * 3.5);
  margin: 0;
  padding: 0;
  overflow: auto;
  list-style: none;
}
.ps__option {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  width: 100%;
  padding: calc(var(--vt-space-1) * 1.5) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  text-align: left;
  cursor: pointer;
}
.ps__option:hover,
.ps__option.is-on {
  background: var(--vt-surface-hover);
}
.ps__option-text {
  display: grid;
  flex: 1 1 auto;
  min-width: 0;
}
.ps__name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.ps__check {
  flex: none;
  color: var(--vt-accent-hover);
}
.ps__none {
  padding: var(--vt-space-2);
}
.ps__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
