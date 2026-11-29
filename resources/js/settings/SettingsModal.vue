<script setup lang="ts">
import { computed, defineAsyncComponent, ref, watch } from 'vue'
import { VtIcon, VtModal, type VtIconName } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useMediaQuery } from '@/composables/useMediaQuery'
import type { WorkspaceItem } from '@/shell'
import { closeSettings, settingsModal, switchSettingsTab, SETTINGS_TABS, type SettingsTab } from './modal'

/**
 * The settings modal (M6.1, Figma 135:15751 · 135:16061 · 135:16380 · 136:16693 · 136:17085): left tabs,
 * the tab on the right; 1000 × 720 on a desktop, a full-screen sheet with the tabs as a list on a phone.
 * Every tab is its own chunk (loaded when opened).
 */
const props = defineProps<{ workspace: WorkspaceItem; ssoBase: string }>()
const { t } = useI18n()
const isPhone = useMediaQuery('(max-width: 767.98px)')

const ICONS: Record<SettingsTab, VtIconName> = {
  profile: 'user',
  appearance: 'eye',
  notifications: 'bell',
  'out-of-office': 'calendar',
  shortcuts: 'command',
  integrations: 'plug',
  'my-data': 'shield',
}
const KEYS: Record<SettingsTab, string> = {
  profile: 'profile',
  appearance: 'appearance',
  notifications: 'notifications',
  'out-of-office': 'outOfOffice',
  shortcuts: 'shortcuts',
  integrations: 'integrations',
  'my-data': 'myData',
}
const PANES = {
  profile: defineAsyncComponent(() => import('./tabs/ProfileTab.vue')),
  appearance: defineAsyncComponent(() => import('./tabs/AppearanceTab.vue')),
  notifications: defineAsyncComponent(() => import('./tabs/NotificationsTab.vue')),
  'out-of-office': defineAsyncComponent(() => import('./tabs/OutOfOfficeTab.vue')),
  shortcuts: defineAsyncComponent(() => import('./tabs/ShortcutsTab.vue')),
  integrations: defineAsyncComponent(() => import('./tabs/IntegrationsTab.vue')),
  'my-data': defineAsyncComponent(() => import('./tabs/MyDataTab.vue')),
}

// Phone: the tab list first; a tab opens over it with a way back to the list.
const phoneList = ref(false)
watch(() => settingsModal.open, (open) => {
  if (open) phoneList.value = false
})
const showList = computed(() => !isPhone.value || phoneList.value)
const showPane = computed(() => !isPhone.value || !phoneList.value)

function choose(tab: SettingsTab) {
  switchSettingsTab(tab)
  phoneList.value = false
}
const title = computed(() => t(`settings.modal.tabs.${KEYS[settingsModal.tab]}`))
const accountUrl = computed(() => `${props.ssoBase.replace(/\/$/, '')}/account/profile?return_to=${encodeURIComponent(`${window.location.origin}/w/${props.workspace.slug}/settings/${settingsModal.tab}`)}`)
</script>

<template>
  <VtModal :open="settingsModal.open" :title="t('settings.modal.title')" @update:open="(v: boolean) => { if (!v) closeSettings() }">
    <div class="sm" :class="{ 'is-phone': isPhone }" data-testid="settings-modal">
      <nav v-if="showList" class="sm__nav" :aria-label="t('settings.modal.title')">
        <p class="sm__heading" aria-hidden="true">{{ t('settings.modal.title') }}</p>
        <ul class="sm__tabs" role="tablist" aria-orientation="vertical">
          <li v-for="tab in SETTINGS_TABS" :key="tab" role="presentation">
            <button
              type="button"
              role="tab"
              class="sm__tab"
              :data-tab="tab"
              :aria-selected="!isPhone && settingsModal.tab === tab ? 'true' : 'false'"
              :aria-controls="`settings-pane-${tab}`"
              @click="choose(tab)"
            >
              <VtIcon :name="ICONS[tab]" :size="16" />
              <span>{{ t(`settings.modal.tabs.${KEYS[tab]}`) }}</span>
              <VtIcon v-if="isPhone" name="chevron-right" :size="14" class="sm__chev" />
            </button>
          </li>
        </ul>
        <a class="sm__sso" :href="accountUrl" target="_blank" rel="noopener">
          <VtIcon name="external" :size="14" />
          <span>{{ t('settings.modal.ssoAccount') }}</span>
        </a>
      </nav>
      <section v-if="showPane" :id="`settings-pane-${settingsModal.tab}`" class="sm__pane" role="tabpanel" :aria-label="title">
        <header class="sm__head">
          <button v-if="isPhone" type="button" class="sm__icon" :aria-label="t('settings.modal.back')" @click="phoneList = true">
            <VtIcon name="chevron-right" :size="16" class="sm__back" />
          </button>
          <div class="sm__titles">
            <h2 class="sm__title">{{ title }}</h2>
            <p class="sm__sub">{{ t(`settings.modal.subtitle.${KEYS[settingsModal.tab]}`) }}</p>
          </div>
          <button type="button" class="sm__icon" data-testid="settings-close" :aria-label="t('settings.modal.close')" @click="closeSettings">
            <VtIcon name="x" :size="16" />
          </button>
        </header>
        <component :is="PANES[settingsModal.tab]" :workspace="workspace" />
      </section>
    </div>
  </VtModal>
</template>

<style scoped>
/* The modal's own header is replaced by the layout below (its title still names the dialog). */
:global(.vt-modal__panel:has(.sm)) {
  max-width: calc(var(--vt-space-14) * 18);
  height: min(calc(var(--vt-space-14) * 13), calc(100vh - var(--vt-space-12)));
  overflow: hidden;
}
:global(.vt-modal__panel:has(.sm) > .vt-modal__header) {
  display: none;
}
:global(.vt-modal__panel:has(.sm) > .vt-modal__body) {
  height: 100%;
  padding: 0;
}
:global(.vt-modal__panel:has(.sm.is-phone)) {
  max-width: none;
  height: 100vh;
  max-height: none;
  border-radius: 0;
}
:global(.vt-modal:has(.sm.is-phone)) {
  padding: 0;
}
.sm {
  box-sizing: border-box;
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 4.25) minmax(0, 1fr);
  height: 100%;
}
.sm.is-phone {
  grid-template-columns: minmax(0, 1fr);
}
.sm__nav {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  padding: var(--vt-space-6) var(--vt-space-3);
  border-right: 1px solid var(--vt-border-subtle);
  background: var(--vt-bg-raised);
}
.is-phone .sm__nav {
  border-right: 0;
}
.sm__heading {
  margin: 0 0 var(--vt-space-3);
  padding: 0 var(--vt-space-2);
  font: var(--vt-type-heading-h3-size) / 1.2 var(--vt-font-display);
}
.sm__tabs {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.sm__tab {
  all: unset;
  box-sizing: border-box;
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  width: 100%;
  min-height: calc(var(--vt-space-8) + var(--vt-space-1));
  padding: 0 var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.sm__tab:hover {
  background: var(--vt-surface-hover);
}
.sm__tab:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.sm__tab[aria-selected='true'] {
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
}
.sm__chev {
  margin-left: auto;
}
.sm__sso {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin-top: auto;
  padding: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-decoration: none;
}
.sm__sso:hover {
  color: var(--vt-text-primary);
}
.sm__pane {
  display: grid;
  grid-template-rows: auto minmax(0, 1fr);
  min-width: 0;
  min-height: 0;
  overflow-y: auto;
  padding: var(--vt-space-6) var(--vt-space-8) var(--vt-space-8);
}
.is-phone .sm__pane {
  padding: var(--vt-space-4);
}
.sm__head {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-3);
  margin-bottom: var(--vt-space-5);
}
.sm__titles {
  flex: 1;
  min-width: 0;
}
.sm__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.sm__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.sm__icon {
  all: unset;
  box-sizing: border-box;
  display: inline-flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.sm__icon:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.sm__icon:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.sm__back {
  transform: rotate(180deg);
}
</style>
