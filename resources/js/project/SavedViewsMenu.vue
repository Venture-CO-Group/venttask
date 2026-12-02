<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { VtButton, VtIcon, VtInput, VtPopover, VtSkeleton } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { searchViews, splitViews, type SavedView, type SavedViewMeta } from './savedViews'

/**
 * M7.3 (Figma 168:26612 dev note 1): the "Views ▾" pill and its menu — search (owner-approved
 * extra), the default view, PERSONAL and SHARED WITH PROJECT groups (active one checked), then Save as
 * view…, Update “name” (disabled with “No changes” when clean) and Manage views…. Loading: skeleton
 * rows (168:27024); none saved: the empty state (168:26988); a guest or a viewer: shared views only and
 * the lock note (168:26998). Long names wrap (DE / RU). ↑ / ↓ move between the entries.
 */
const props = defineProps<{
  views: SavedView[] | null
  meta: SavedViewMeta
  activeId: string | null
  activeName: string | null
  modified: boolean
  canUpdate: boolean
  loadFailed: boolean
  guest: boolean
  locale: string
}>()
const emit = defineEmits<{
  open: []
  select: [id: string | null]
  saveAs: []
  update: []
  manage: []
  retry: []
}>()
const { t } = useI18n()

const open = ref(false)
const query = ref('')
const panel = ref<HTMLElement>()
watch(open, async (now) => {
  if (!now) return
  query.value = ''
  emit('open')
  await nextTick()
  panel.value?.querySelector<HTMLInputElement>('input')?.focus()
})

const found = computed(() => splitViews(searchViews(props.views ?? [], query.value, props.locale)))
const none = computed(() => props.views !== null && props.views.length === 0)
const noMatch = computed(() => !none.value && query.value.trim() !== '' && found.value.personal.length + found.value.shared.length === 0)
const pillName = computed(() => props.activeName ?? t('savedViews.pill.default'))

function choose(id: string | null) {
  open.value = false
  emit('select', id)
}
function run(action: 'saveAs' | 'update' | 'manage') {
  open.value = false
  if (action === 'saveAs') emit('saveAs')
  else if (action === 'update') emit('update')
  else emit('manage')
}

/** ↑ / ↓ between the search field and the entries; Enter in the search opens the first match. */
function onKey(event: KeyboardEvent) {
  const items = [...(panel.value?.querySelectorAll<HTMLElement>('input, [data-sv-item]:not([disabled])') ?? [])]
  const at = items.indexOf(document.activeElement as HTMLElement)
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    const next = items[(at + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length]
    next?.focus()
  } else if (event.key === 'Enter' && (event.target as HTMLElement).tagName === 'INPUT') {
    event.preventDefault()
    const first = found.value.personal[0] ?? found.value.shared[0]
    if (first) choose(first.id)
  }
}
</script>

<template>
  <VtPopover v-model:open="open" :label="t('savedViews.pill.label')" placement="bottom-end" data-testid="saved-views">
    <template #trigger>
      <span class="sv-pill" :title="t('savedViews.pill.open', { name: pillName })" data-testid="saved-views-pill">
        <VtIcon name="layers" :size="14" />
        <span class="sv-pill__name">{{ pillName }}</span>
        <VtIcon name="chevron-down" :size="12" />
      </span>
    </template>
    <div ref="panel" class="sv-menu" data-testid="saved-views-menu" @keydown="onKey">
      <template v-if="views === null && !loadFailed">
        <p class="sv-sr" role="status">{{ t('savedViews.menu.loading') }}</p>
        <div v-for="w in ['80%', '60%', '90%']" :key="w" class="sv-skeleton" aria-hidden="true" data-testid="saved-views-loading">
          <VtSkeleton shape="rect" width="16px" height="16px" />
          <VtSkeleton shape="text" :width="w" />
        </div>
      </template>
      <div v-else-if="loadFailed && views === null" class="sv-failed" role="alert">
        <p>{{ t('savedViews.menu.loadFailed') }}</p>
        <VtButton size="sm" variant="secondary" icon="refresh" @click="emit('retry')">{{ t('actions.retry') }}</VtButton>
      </div>
      <div v-else-if="none" class="sv-empty" data-testid="saved-views-empty">
        <VtIcon name="layers" :size="20" />
        <p class="sv-empty__title">{{ t('savedViews.empty.title') }}</p>
        <p class="sv-empty__text">{{ t('savedViews.empty.text') }}</p>
        <VtButton v-if="meta.can_save_personal" size="sm" icon="plus" data-sv-item data-testid="saved-views-save-current" @click="run('saveAs')">{{ t('savedViews.empty.action') }}</VtButton>
      </div>
      <template v-else>
        <VtInput v-model="query" icon="search" size="md" :placeholder="t('savedViews.menu.search')" :aria-label="t('savedViews.menu.search')" data-testid="saved-views-search" />
        <button v-if="activeId" type="button" class="sv-item" data-sv-item data-testid="saved-view-default" @click="choose(null)">
          <VtIcon name="layout" :size="14" />
          <span class="sv-item__name">{{ t('savedViews.menu.default') }}</span>
        </button>
        <template v-if="found.personal.length > 0">
          <p class="sv-group" :id="`sv-personal`">{{ t('savedViews.menu.personal') }}</p>
          <ul class="sv-list" aria-labelledby="sv-personal">
            <li v-for="v in found.personal" :key="v.id">
              <button type="button" class="sv-item" :class="{ 'is-active': v.id === activeId }" :aria-current="v.id === activeId ? 'true' : undefined" data-sv-item data-testid="saved-view-item" :data-view="v.id" @click="choose(v.id)">
                <VtIcon name="user" :size="14" />
                <span class="sv-item__name">{{ v.name }}</span>
                <VtIcon v-if="v.id === activeId" name="check" :size="14" class="sv-item__check" />
              </button>
            </li>
          </ul>
        </template>
        <template v-if="found.shared.length > 0">
          <p class="sv-group" :id="`sv-shared`">{{ t('savedViews.menu.shared') }}</p>
          <ul class="sv-list" aria-labelledby="sv-shared">
            <li v-for="v in found.shared" :key="v.id">
              <button type="button" class="sv-item" :class="{ 'is-active': v.id === activeId }" :aria-current="v.id === activeId ? 'true' : undefined" data-sv-item data-testid="saved-view-item" :data-view="v.id" @click="choose(v.id)">
                <VtIcon name="users" :size="14" />
                <span class="sv-item__name">{{ v.name }}</span>
                <VtIcon v-if="v.id === activeId" name="check" :size="14" class="sv-item__check" />
              </button>
            </li>
          </ul>
        </template>
        <p v-if="noMatch" class="sv-note" role="status">{{ t('savedViews.menu.noMatch', { query: query.trim() }) }}</p>
      </template>

      <template v-if="views !== null && !none">
        <template v-if="meta.can_save_personal">
          <hr class="sv-divider" />
          <button type="button" class="sv-item" data-sv-item data-testid="saved-views-save-as" @click="run('saveAs')">
            <VtIcon name="plus" :size="14" />
            <span class="sv-item__name">{{ t('savedViews.menu.saveAs') }}</span>
          </button>
          <button v-if="activeId && canUpdate" type="button" class="sv-item" :disabled="!modified" data-sv-item data-testid="saved-views-update" @click="run('update')">
            <VtIcon name="refresh" :size="14" />
            <span class="sv-item__name">{{ t('savedViews.menu.update', { name: activeName ?? '' }) }}</span>
            <span v-if="!modified" class="sv-item__meta">{{ t('savedViews.menu.noChanges') }}</span>
          </button>
          <button type="button" class="sv-item" data-sv-item data-testid="saved-views-manage" @click="run('manage')">
            <VtIcon name="sliders" :size="14" />
            <span class="sv-item__name">{{ t('savedViews.menu.manage') }}</span>
          </button>
        </template>
      </template>
      <template v-if="views !== null && !meta.can_save_personal">
        <hr class="sv-divider" />
        <p class="sv-lock" data-testid="saved-views-readonly"><VtIcon name="lock" :size="12" />{{ guest ? t('savedViews.menu.guestNote') : t('savedViews.menu.viewerNote') }}</p>
      </template>
    </div>
  </VtPopover>
</template>

<style scoped>
.sv-pill {
  display: inline-flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  max-width: calc(var(--vt-space-14) * 4);
  min-height: var(--vt-space-8);
  box-sizing: border-box;
  padding: calc(var(--vt-space-1) * 1.5) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.sv-pill:hover {
  background: var(--vt-surface-hover);
}
.sv-pill__name {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.sv-menu {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  width: calc(var(--vt-space-14) * 5.4);
  max-width: 100%;
  max-height: 70vh;
  overflow: auto;
}
@media (max-width: 767.98px) {
  .sv-menu {
    width: auto;
  }
}
.sv-group {
  margin: var(--vt-space-1) 0 0;
  padding: 0 calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.sv-list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.sv-item {
  all: unset;
  box-sizing: border-box;
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  width: 100%;
  min-height: var(--vt-space-8);
  padding: calc(var(--vt-space-1) * 1.5) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.sv-item:hover,
.sv-item.is-active {
  background: var(--vt-surface-hover);
}
.sv-item:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: -2px;
}
.sv-item:disabled {
  color: var(--vt-text-secondary);
  cursor: default;
  background: none;
}
.sv-item > :deep(svg) {
  flex: none;
}
.sv-item__name {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
}
.sv-item__check {
  color: var(--vt-accent-hover);
}
.sv-item__meta {
  flex: none;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sv-divider {
  width: 100%;
  margin: 0;
  border: 0;
  border-top: 1px solid var(--vt-border-subtle);
}
.sv-note,
.sv-lock {
  margin: 0;
  padding: var(--vt-space-1) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sv-lock {
  display: flex;
  align-items: flex-start;
  gap: calc(var(--vt-space-1) * 1.5);
  padding-inline: 0;
}
.sv-lock :deep(svg) {
  flex: none;
  margin-top: calc(var(--vt-space-1) / 2);
}
.sv-skeleton {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.sv-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-6) var(--vt-space-4);
  border: 1px dashed var(--vt-border);
  border-radius: var(--vt-radius-md);
  text-align: center;
  color: var(--vt-text-secondary);
}
.sv-empty__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.sv-empty__text {
  margin: 0;
  font: var(--vt-type-caption);
}
.sv-failed {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2);
  font: var(--vt-type-body-s);
}
.sv-failed p {
  margin: 0;
}
.sv-sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
