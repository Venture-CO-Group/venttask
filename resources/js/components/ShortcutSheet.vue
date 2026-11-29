<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { VtIcon, VtModal } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { SHORTCUTS, SHORTCUT_GROUPS, isMacPlatform, keycaps } from '@/composables/useHotkeys'

/**
 * The keyboard shortcut sheet (M6.1 U1, Figma 137:17730): `?` anywhere (never while typing), the
 * avatar menu and ⌘K open it. Generated from the one registry (useHotkeys SHORTCUTS) — a shortcut
 * cannot ship without appearing here. The search filters rows; Esc closes. A Mac shows ⌘ ⌥ ⇧,
 * everything else Ctrl Alt Shift.
 */
const open = defineModel<boolean>('open', { default: false })
const { t, locale } = useI18n()
const query = ref('')
const search = ref<HTMLInputElement>()
const mac = isMacPlatform()

const groups = computed(() => {
  const needle = query.value.trim().toLocaleLowerCase(locale.value)
  return SHORTCUT_GROUPS.map((group) => ({
    group,
    items: SHORTCUTS.filter((s) => s.group === group).filter((s) => needle === '' || t(`shortcuts.${s.id}`).toLocaleLowerCase(locale.value).includes(needle)),
  })).filter((g) => g.items.length > 0)
})

watch(
  open,
  async (isOpen) => {
    if (!isOpen) return
    query.value = ''
    await nextTick()
    search.value?.focus()
  },
  { immediate: true },
)
</script>

<template>
  <VtModal :open="open" :title="t('shortcuts.sheet.title')" @update:open="(v: boolean) => (open = v)">
    <div class="ks" data-testid="shortcut-sheet">
      <header class="ks__head">
        <h2 class="ks__title">{{ t('shortcuts.sheet.title') }}</h2>
        <label class="ks__search">
          <VtIcon name="search" :size="16" />
          <span class="ks__sr">{{ t('shortcuts.sheet.search') }}</span>
          <input ref="search" v-model="query" type="search" class="ks__input" :placeholder="t('shortcuts.sheet.search')" data-testid="shortcut-search" />
        </label>
        <button type="button" class="ks__close" :aria-label="t('shell.dismiss')" @click="open = false"><VtIcon name="x" :size="16" /></button>
      </header>
      <div v-if="groups.length > 0" class="ks__grid">
        <section v-for="g in groups" :key="g.group" class="ks__group" :aria-labelledby="`ks-${g.group}`">
          <h3 :id="`ks-${g.group}`" class="ks__heading">{{ t(`shortcuts.group.${g.group}`) }}</h3>
          <dl class="ks__list">
            <div v-for="s in g.items" :key="s.id" class="ks__row" :data-shortcut="s.id">
              <dt class="ks__label">{{ t(`shortcuts.${s.id}`) }}</dt>
              <dd class="ks__keys">
                <span v-for="(combo, i) in s.keys" :key="combo" class="ks__combo">
                  <span v-if="i > 0" class="ks__or">{{ t('shortcuts.or') }}</span>
                  <kbd v-for="(cap, j) in keycaps(combo, mac)" :key="j" class="ks__kbd">{{ cap }}</kbd>
                </span>
              </dd>
            </div>
          </dl>
        </section>
      </div>
      <p v-else class="ks__empty">{{ t('shortcuts.sheet.empty') }}</p>
      <p class="ks__note">{{ mac ? t('shortcuts.sheet.noteMac') : t('shortcuts.sheet.noteOther') }}</p>
    </div>
  </VtModal>
</template>

<style scoped>
/* The sheet draws its own header (title, search, close); the modal's title still names the dialog. */
:global(.vt-modal__panel:has(.ks)) {
  max-width: calc(var(--vt-space-14) * 18.5);
}
:global(.vt-modal__panel:has(.ks) > .vt-modal__header) {
  display: none;
}
.ks {
  display: grid;
  gap: var(--vt-space-5);
}
.ks__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
}
.ks__title {
  flex: 1;
  margin: 0;
  font: var(--vt-type-heading-h2);
  font-family: var(--vt-font-display);
}
.ks__search {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  width: calc(var(--vt-space-14) * 4.5);
  max-width: 100%;
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-secondary);
}
.ks__search:focus-within {
  border-color: var(--vt-accent);
}
.ks__input {
  flex: 1;
  min-width: 0;
  height: calc(var(--vt-space-8) + var(--vt-space-1));
  border: 0;
  outline: none;
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.ks__close {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.ks__close:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.ks__close:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.ks__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-14) * 3.75), 1fr));
  gap: var(--vt-space-5) var(--vt-space-6);
}
.ks__heading {
  margin: 0 0 var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.ks__list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
}
.ks__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
}
.ks__label {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.ks__keys {
  display: flex;
  flex: none;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--vt-space-1);
  margin: 0;
}
.ks__combo {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
}
.ks__or {
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
.ks__kbd {
  min-width: var(--vt-space-5);
  padding: 0 var(--vt-space-1);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
  text-align: center;
}
.ks__note,
.ks__empty {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ks__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
