<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { VtAvatar } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import { awayBadge, useAwayWarning } from '@/settings/away'
import type { Away } from '@/settings/api'

/**
 * The @ list (Figma 114:4199; M6.0 B3, 134:15151): people of the workspace on the same surface, rows
 * and font as every menu (the shared `.menu-surface`, app.css), guests marked, keyboard first:
 * ↑ ↓ move, Enter / Tab insert, Esc closes (the editor). Eight rows show; the rest scroll inside.
 */
export interface MentionCandidate {
  id: string
  label: string
  /** Shown to those who may see it (owners / admins) — and matched by the filter. */
  email?: string
  guest?: boolean
  /** M6.1: out of office today — marked in the list, and a warning after the mention (never blocked). */
  away?: Away | null
}

const props = defineProps<{ items: MentionCandidate[]; command: (item: MentionCandidate) => void }>()
const { t, locale } = useI18n()
const lang = () => (locale.value === PSEUDO_LOCALE ? 'en' : locale.value)
const warnAway = useAwayWarning()
function pick(item: MentionCandidate) {
  props.command(item)
  warnAway({ name: item.label, away: item.away })
}
const active = ref(0)
const root = ref<HTMLElement>()
watch(() => props.items, () => (active.value = 0))
watch(active, async (i) => {
  await nextTick()
  root.value?.querySelectorAll<HTMLElement>('[role="option"]')[i]?.scrollIntoView?.({ block: 'nearest' })
})

function onKeyDown(event: KeyboardEvent): boolean {
  // ⌘/Ctrl+Enter is "send", never "pick".
  if (props.items.length === 0 || event.metaKey || event.ctrlKey) return false
  if (event.key === 'ArrowDown') active.value = (active.value + 1) % props.items.length
  else if (event.key === 'ArrowUp') active.value = (active.value - 1 + props.items.length) % props.items.length
  else if (event.key === 'Enter' || event.key === 'Tab') pick(props.items[active.value]!)
  else return false
  return true
}
defineExpose({ onKeyDown })
</script>

<template>
  <div ref="root" class="mentions menu-surface" role="listbox" :aria-label="t('collab.mention.label')">
    <p class="mentions__head menu-surface__heading">{{ t('collab.mention.people') }}</p>
    <p v-if="items.length === 0" class="mentions__empty">{{ t('collab.mention.none') }}</p>
    <div class="mentions__rows">
      <button
        v-for="(item, i) in items"
        :key="item.id"
        type="button"
        role="option"
        class="menu-surface__item"
        :aria-selected="i === active"
        @mousedown.prevent="pick(item)"
        @mouseenter="active = i"
      >
        <VtAvatar :name="item.label" size="xs" alt="" />
        <span class="menu-surface__label">{{ item.label }}</span>
        <span v-if="item.guest" class="menu-surface__meta">{{ t('collab.mention.guest') }}</span>
        <span v-if="item.away" class="menu-surface__meta mentions__away">{{ awayBadge(t, lang(), item.away) }}</span>
      </button>
    </div>
  </div>
</template>

<style scoped>
.mentions {
  width: calc(var(--vt-space-14) * 4.5);
  max-width: calc(100vw - 2 * var(--vt-space-2));
}
.mentions__rows {
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-1) / 2);
  /* eight 36 px rows with their 2 px gaps; the rest scroll inside */
  max-height: calc((var(--vt-space-8) + var(--vt-space-1)) * 8 + var(--vt-space-1) * 3.5);
  overflow-y: auto;
}
.mentions__away {
  color: var(--vt-status-warning);
}
.mentions__empty {
  margin: 0;
  padding: var(--vt-space-2) var(--vt-space-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
</style>
