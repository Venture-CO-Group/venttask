<script setup lang="ts">
import { useI18n } from '@/i18n'
import { SHORTCUTS, SHORTCUT_GROUPS, keycaps } from '@/composables/useHotkeys'
import type { WorkspaceItem } from '@/shell'

/**
 * Settings · Keyboard shortcuts (M6.1, U1): generated from the one registry (useHotkeys.ts SHORTCUTS),
 * the same list the `?` sheet shows — a shortcut added there appears here, in all five languages.
 */
defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const groups = SHORTCUT_GROUPS.map((group) => ({ group, items: SHORTCUTS.filter((s) => s.group === group) }))
</script>

<template>
  <div class="sc" data-testid="settings-shortcuts">
    <section v-for="g in groups" :key="g.group" class="sc__group" :aria-labelledby="`sc-${g.group}`">
      <h3 :id="`sc-${g.group}`" class="sc__heading">{{ t(`shortcuts.group.${g.group}`) }}</h3>
      <dl class="sc__list">
        <div v-for="s in g.items" :key="s.id" class="sc__row" :data-shortcut="s.id">
          <dt class="sc__label">{{ t(`shortcuts.${s.id}`) }}</dt>
          <dd class="sc__keys">
            <span v-for="(combo, i) in s.keys" :key="combo" class="sc__combo">
              <span v-if="i > 0" class="sc__or">{{ t('shortcuts.or') }}</span>
              <kbd v-for="(cap, j) in keycaps(combo)" :key="j" class="sc__kbd">{{ cap }}</kbd>
            </span>
          </dd>
        </div>
      </dl>
    </section>
  </div>
</template>

<style scoped>
.sc {
  display: grid;
  align-content: start;
  gap: var(--vt-space-5);
}
.sc__heading {
  margin: 0 0 var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.sc__list {
  display: grid;
  margin: 0;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.sc__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.sc__row:last-child {
  border-bottom: 0;
}
.sc__label {
  font: var(--vt-type-body-s);
}
.sc__keys {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  margin: 0;
}
.sc__combo {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
}
.sc__or {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sc__kbd {
  min-width: var(--vt-space-5);
  padding: 0 var(--vt-space-1);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-3);
  color: var(--vt-text-primary);
  font: var(--vt-type-mono-s);
  text-align: center;
}
</style>
