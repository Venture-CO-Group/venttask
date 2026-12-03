<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtEmptyState, VtIcon, VtMenu, VtSkeleton, VtToggle, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import type { ShellProps } from '@/shell'
import RuleEditor from './RuleEditor.vue'
import RunLog from './RunLog.vue'
import { automationsApi, type AutomationsState, type Rule, type RuleInput } from './api'
import { ruleErrors, ruleSummary } from './summary'

/**
 * M7.8 Project · Automations (ADR-0022, Figma 167:26630 + dev notes 1–5). The project admin's list:
 * the switch (optimistic, jumps back with an error toast), the name, the "When … → …" line, the runs
 * of the last 24 hours, Paused · loop / Paused · access with the reason, the row menu (Edit, Run log,
 * Duplicate, Delete with Undo); the paused cards (Edit rule / Resume, Delete rule / Resume); the
 * editor; the run log; the empty state. Everyone else who sees the project reads the list, with a
 * lock note.
 */
const props = defineProps<{ slug: string; projectId: string }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const page = usePage()
const me = computed(() => (page.props as { shell?: ShellProps }).shell?.user?.name ?? '')
const zone = computed(() => (page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC')
const api = computed(() => automationsApi(props.slug, props.projectId))

const ready = ref(false)
const loading = ref(true)
const failed = ref(false)
const state = ref<AutomationsState | null>(null)
const logRule = ref<{ id: string; name: string } | null>(null)
const stamp = ref(0)
const editor = reactive<{ open: boolean; rule: Rule | null; busy: boolean; errors: Record<string, string> }>({ open: false, rule: null, busy: false, errors: {} })

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    state.value = await api.value.list()
  } catch {
    failed.value = true
    toast({ variant: 'error', title: t('automations.loadFailed') })
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  await loadNamespace('automations').catch(() => undefined)
  ready.value = true
  await load()
})

const rules = computed(() => state.value?.rules ?? [])
const manage = computed(() => state.value?.can_manage ?? false)
const paused = computed(() => rules.value.filter((r) => r.status === 'paused'))
const summary = (r: Rule) => (state.value ? ruleSummary(r, state.value.catalogue, t, locale.value) : '')

function replace(rule: Rule): void {
  if (!state.value) return
  const i = state.value.rules.findIndex((r) => r.id === rule.id)
  if (i >= 0) state.value.rules.splice(i, 1, rule)
  else state.value.rules.push(rule)
}

function badge(r: Rule): { label: string; tone: 'neutral' | 'warning' | 'danger' } {
  if (r.status === 'paused') return r.paused_reason === 'rate' ? { label: t('automations.badge.loop'), tone: 'warning' } : { label: t('automations.badge.access'), tone: 'danger' }
  return { label: t('automations.badge.runs', { count: r.runs_24h }), tone: 'neutral' }
}

function pausedLine(r: Rule): string {
  if (r.paused_reason === 'rate') return t('automations.paused.rateLine')
  return r.created_by ? t('automations.paused.accessLine', { name: r.created_by.name || t('automations.summary.someone') }) : t('automations.paused.erasedLine')
}

function menu(): VtMenuItem[] {
  return [
    { key: 'edit', label: t('automations.menu.edit') },
    { key: 'log', label: t('automations.menu.log') },
    { key: 'duplicate', label: t('automations.menu.duplicate') },
    { key: 'delete', label: t('automations.menu.delete'), danger: true },
  ]
}

function onMenu(r: Rule, key: string): void {
  if (key === 'edit') openEditor(r)
  else if (key === 'log') logRule.value = { id: r.id, name: r.name }
  else if (key === 'duplicate') void duplicate(r)
  else if (key === 'delete') void remove(r)
}

function openEditor(rule: Rule | null): void {
  Object.assign(editor, { open: true, rule, busy: false, errors: {} })
}

async function save(input: RuleInput): Promise<void> {
  editor.busy = true
  editor.errors = {}
  try {
    if (editor.rule) {
      replace(await api.value.update(editor.rule.id, editor.rule.version, input))
      toast({ variant: 'success', title: t('automations.toast.saved') })
    } else {
      replace(await api.value.create(input))
      toast({ variant: 'success', title: t('automations.toast.created') })
    }
    editor.open = false
    stamp.value++
  } catch (error) {
    editor.errors = ruleErrors(error)
    if (error instanceof HttpError && error.status === 409) {
      const fresh = (error.body?.current ?? null) as Rule | null
      if (fresh) {
        replace(fresh)
        editor.rule = fresh
      }
      toast({ variant: 'info', title: t('automations.toast.conflict') })
    } else if (Object.keys(editor.errors).length === 0) {
      toast({ variant: 'error', title: t('automations.toast.saveFailed') })
    }
  } finally {
    editor.busy = false
  }
}

/** Rule 6: the switch moves at once and jumps back with an error toast. */
async function toggle(r: Rule, enabled: boolean): Promise<void> {
  const before = { ...r }
  Object.assign(r, { enabled, status: r.paused_reason ? 'paused' : enabled ? 'active' : 'off' })
  try {
    replace(await api.value.setEnabled(r.id, before.version, enabled))
  } catch (error) {
    Object.assign(r, before)
    if (error instanceof HttpError && error.status === 409 && error.body?.current) {
      replace(error.body.current as Rule)
      toast({ variant: 'info', title: t('automations.toast.conflict') })
    } else {
      toast({ variant: 'error', title: t('automations.toast.failed') })
    }
  }
}

async function resume(r: Rule): Promise<void> {
  const before = { ...r }
  Object.assign(r, { status: 'active', enabled: true, paused_reason: null, paused_at: null })
  try {
    replace(await api.value.resume(r.id))
    toast({ variant: 'success', title: t('automations.toast.resumed') })
  } catch (error) {
    Object.assign(r, before)
    const access = error instanceof HttpError && error.status === 422 // something it names is gone
    toast({ variant: 'error', title: access ? t('automations.errors.resume') : t('automations.toast.failed') })
  }
}

async function duplicate(r: Rule): Promise<void> {
  try {
    replace(await api.value.duplicate(r.id, t('automations.copyName', { name: r.name }).slice(0, 120)))
    toast({ variant: 'success', title: t('automations.toast.duplicated') })
  } catch {
    toast({ variant: 'error', title: t('automations.toast.failed') })
  }
}

async function remove(r: Rule): Promise<void> {
  if (!state.value) return
  const list = state.value.rules
  const index = list.findIndex((x) => x.id === r.id)
  list.splice(index, 1)
  if (logRule.value?.id === r.id) logRule.value = null
  try {
    const { undo_token } = await api.value.remove(r.id)
    undo.offer({ token: undo_token, title: t('automations.toast.deleted', { name: r.name }), onUndone: () => void load() })
  } catch {
    list.splice(index, 0, r)
    toast({ variant: 'error', title: t('automations.toast.failed') })
  }
}
</script>

<template>
  <div class="au" data-testid="automations">
    <div class="au__card">
      <header class="au__head">
        <span class="au__icon" aria-hidden="true"><VtIcon name="zap" :size="16" /></span>
        <div class="au__text">
          <h2 class="au__title">{{ ready ? t('automations.title') : '' }}</h2>
          <p v-if="ready" class="au__sub">{{ t('automations.subtitle') }}</p>
        </div>
        <VtButton v-if="ready && manage && rules.length > 0" icon="plus" data-testid="automation-new" @click="openEditor(null)">{{ t('automations.new') }}</VtButton>
      </header>

      <div v-if="!ready || (loading && !state)" class="au__skeleton" aria-busy="true" data-testid="automations-loading">
        <VtSkeleton v-for="i in 2" :key="i" shape="text" width="80%" />
      </div>
      <div v-else-if="failed && !state" class="au__error" role="alert">
        <p>{{ t('automations.loadFailed') }}</p>
        <VtButton variant="secondary" icon="refresh" @click="load">{{ t('actions.retry') }}</VtButton>
      </div>
      <VtEmptyState v-else-if="rules.length === 0" icon="zap" :title="t('automations.empty.title')" :text="t('automations.empty.body')" :heading-level="3" class="au__empty" data-testid="automations-empty">
        <template v-if="manage" #action>
          <VtButton icon="plus" data-testid="automation-new" @click="openEditor(null)">{{ t('automations.new') }}</VtButton>
        </template>
      </VtEmptyState>
      <ul v-else class="au__list" :aria-label="t('automations.title')">
        <li v-for="r in rules" :key="r.id" class="au__row" :data-testid="`automation-row-${r.id}`">
          <VtToggle
            :model-value="r.enabled && r.status !== 'paused'"
            :disabled="!manage || r.status === 'paused'"
            :label="t('automations.toggle', { name: r.name })"
            :data-testid="`automation-toggle-${r.id}`"
            @update:model-value="(v: boolean) => toggle(r, v)"
          />
          <div class="au__body">
            <p class="au__name">{{ r.name }}</p>
            <p class="au__summary">{{ summary(r) }}</p>
            <p v-if="r.status === 'paused'" :class="r.paused_reason === 'rate' ? 'au__warn' : 'au__danger'">{{ pausedLine(r) }}</p>
          </div>
          <VtBadge :tone="badge(r).tone" :dot="r.status === 'paused'" :data-testid="`automation-badge-${r.id}`">{{ badge(r).label }}</VtBadge>
          <VtMenu v-if="manage" :items="menu()" :label="t('automations.menu.label', { name: r.name })" align="end" @select="(item: VtMenuItem) => onMenu(r, item.key)">
            <template #trigger="slot">
              <button type="button" class="au__more" v-bind="slot" :aria-label="t('automations.menu.label', { name: r.name })" :data-testid="`automation-menu-${r.id}`"><VtIcon name="more" :size="16" /></button>
            </template>
          </VtMenu>
          <button v-else type="button" class="au__more" :aria-label="t('automations.menu.log')" @click="logRule = { id: r.id, name: r.name }"><VtIcon name="list" :size="16" /></button>
        </li>
      </ul>
      <p v-if="ready && state && !manage" class="au__lock" data-testid="automations-readonly"><VtIcon name="lock" :size="12" />{{ t('automations.readOnly') }}</p>
    </div>

    <template v-if="manage">
      <div
        v-for="r in paused"
        :key="`p-${r.id}`"
        class="au__paused"
        :class="r.paused_reason === 'rate' ? 'au__paused--warn' : 'au__paused--danger'"
        role="status"
        :data-testid="`automation-paused-${r.id}`"
      >
        <p class="au__paused-title"><VtIcon :name="r.paused_reason === 'rate' ? 'pause' : 'lock'" :size="14" />{{ t('automations.paused.title', { name: r.name }) }}</p>
        <p class="au__paused-body">{{ r.paused_reason === 'rate' ? t('automations.paused.rateBody') : r.created_by ? t('automations.paused.accessBody', { name: r.created_by.name || t('automations.summary.someone') }) : t('automations.paused.erasedBody') }}</p>
        <div class="au__paused-actions">
          <template v-if="r.paused_reason === 'rate'">
            <VtButton variant="secondary" icon="edit" @click="openEditor(r)">{{ t('automations.paused.edit') }}</VtButton>
            <VtButton icon="refresh" :data-testid="`automation-resume-${r.id}`" @click="resume(r)">{{ t('automations.paused.resume') }}</VtButton>
          </template>
          <template v-else>
            <VtButton variant="ghost" icon="trash" @click="remove(r)">{{ t('automations.paused.delete') }}</VtButton>
            <VtButton variant="secondary" icon="refresh" :data-testid="`automation-resume-${r.id}`" @click="resume(r)">{{ t('automations.paused.resume') }}</VtButton>
          </template>
        </div>
      </div>
    </template>

    <RunLog v-if="ready && state && rules.length > 0" :api="api" :rule="logRule" :zone="zone" :stamp="stamp" @clear="logRule = null" />

    <RuleEditor
      v-if="state && manage"
      v-model:open="editor.open"
      :rule="editor.rule"
      :catalogue="state.catalogue"
      :limits="state.limits"
      :busy="editor.busy"
      :errors="editor.errors"
      :me="me"
      @save="save"
    />
  </div>
</template>

<style scoped>
.au {
  display: grid;
  gap: var(--vt-space-4);
  min-width: 0;
}
.au__card {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  min-width: 0;
}
.au__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
}
.au__icon {
  display: grid;
  place-items: center;
  flex: none;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-status-warning);
}
.au__text {
  flex: 1 1 calc(var(--vt-space-14) * 3);
  min-width: 0;
}
.au__title {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.au__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.au__skeleton {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3);
}
.au__error {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.au__error p {
  margin: 0;
}
.au__empty {
  border: 1px dashed var(--vt-border-strong);
  border-radius: var(--vt-radius-md);
}
.au__list {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.au__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  min-width: 0;
}
.au__body {
  flex: 1 1 auto;
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
  min-width: 0;
}
.au__name {
  margin: 0;
  font: var(--vt-type-body-s-medium);
  overflow-wrap: anywhere;
}
.au__summary,
.au__warn,
.au__danger {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  overflow-wrap: anywhere;
}
.au__warn {
  color: var(--vt-status-warning);
}
.au__danger {
  color: var(--vt-status-danger);
}
.au__more {
  display: grid;
  place-items: center;
  flex: none;
  padding: var(--vt-space-1);
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.au__more:hover {
  background: var(--vt-surface-hover);
}
.au__lock {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.au__paused {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
}
.au__paused--warn {
  background: var(--vt-status-warning-soft);
}
.au__paused--danger {
  background: var(--vt-status-danger-soft);
}
.au__paused-title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.au__paused--warn .au__paused-title {
  color: var(--vt-status-warning);
}
.au__paused--danger .au__paused-title {
  color: var(--vt-status-danger);
}
.au__paused-body {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
}
.au__paused-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
@media (max-width: 767.98px) {
  .au__row {
    flex-wrap: wrap;
  }
  .au__body {
    flex-basis: calc(100% - var(--vt-space-14));
  }
}
</style>
