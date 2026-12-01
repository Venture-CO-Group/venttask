<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import { VtBadge, VtIcon, VtProgressBar, VtToggle, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { requestJson } from '@/http'
import AppShell from '@/layouts/AppShell.vue'
import SettingsNav from '@/settings/SettingsNav.vue'
import type { WorkspaceItem } from '@/shell'

/**
 * Workspace settings → AI (extra 7, owner 2026-11-30; no Figma frame of its own — HUMAN-QUEUE H62:
 * the card follows the AI card of 146:24278). Owners and admins turn the Claude assistant on or off;
 * members read it with a lock note; guests have no settings pages (404). This month's and today's
 * requests against the quotas (set for the server, read-only here) with when they reset, in the
 * person's time zone. "Waiting for the AI key" while the Null driver is bound (H44). The switch is
 * optimistic and jumps back with an error toast on a refusal (rule 6).
 */
interface Usage {
  used: number
  quota: number
  resets_at: string
}
interface State {
  can_manage: boolean
  enabled: boolean
  available: boolean
  month: Usage
  day: Usage
}
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const page = usePage()
const zone = computed(() => (page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC')
const base = computed(() => `/api/v1/w/${encodeURIComponent(props.workspace.slug)}`)

const ready = ref(false)
const state = ref<State | null>(null)

onMounted(async () => {
  await loadNamespace('assistant').catch(() => undefined)
  ready.value = true
  try {
    state.value = (await requestJson<{ data: State }>('GET', `${base.value}/assistant/settings`)).data
  } catch {
    toast({ variant: 'error', title: t('assistant.settings.loadFailed') })
  }
})

async function setEnabled(enabled: boolean): Promise<void> {
  const s = state.value
  if (!s) return
  const before = s.enabled
  s.enabled = enabled
  try {
    s.enabled = (await requestJson<{ data: { enabled: boolean } }>('PATCH', `${base.value}/workspace-integrations/ai`, { enabled })).data.enabled
  } catch {
    s.enabled = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

function resets(kind: 'day' | 'month', iso: string): string {
  const at = new Date(iso)
  try {
    return kind === 'day'
      ? t('assistant.settings.resetsDay', { time: new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: zone.value }).format(at), zone: zone.value })
      : t('assistant.settings.resetsMonth', { date: new Intl.DateTimeFormat(locale.value, { month: 'short', day: 'numeric', timeZone: zone.value }).format(at) })
  } catch {
    return ''
  }
}
const rows = computed(() => {
  const s = state.value
  if (!s) return []
  return (['month', 'day'] as const).map((kind) => ({ kind, usage: s[kind], label: t(`assistant.settings.${kind}`) }))
})
</script>

<template>
  <Head :title="t('settings.nav.ai')" />
  <AppShell :workspace="workspace" :title="t('settings.nav.ai')" active="settings">
    <div class="st">
      <SettingsNav :workspace="workspace" active="ai" />
      <section class="st__main" data-testid="ai-settings">
        <header>
          <h2 class="as__title">{{ t('settings.nav.ai') }}</h2>
          <p v-if="ready" class="as__sub">{{ t('assistant.settings.subtitle') }}</p>
        </header>
        <p v-if="!ready || !state" class="as__sub">{{ t('project.loading') }}</p>
        <template v-else>
          <p v-if="!state.can_manage" class="as__note" role="status" data-testid="ai-settings-readonly"><VtIcon name="lock" :size="14" />{{ t('assistant.settings.readOnly') }}</p>

          <section class="as__card" aria-labelledby="as-ai">
            <div class="as__head">
              <span class="as__icon" aria-hidden="true"><VtIcon name="sparkle" :size="20" /></span>
              <div class="as__text">
                <h3 id="as-ai" class="as__name">{{ t('assistant.settings.title') }}</h3>
                <p class="as__body">{{ t('assistant.settings.body') }}</p>
              </div>
              <span v-if="!state.available" class="as__pill"><VtBadge tone="warning" dot data-testid="ai-settings-waiting">{{ t('assistant.settings.waiting') }}</VtBadge></span>
              <VtToggle :model-value="state.enabled" :disabled="!state.can_manage" :label="t('assistant.settings.toggle')" data-testid="ai-settings-toggle" @update:model-value="(v: boolean) => setEnabled(v)" />
            </div>

            <dl class="as__usage">
              <div v-for="row in rows" :key="row.kind" class="as__row" :data-testid="`ai-usage-${row.kind}`">
                <dt class="as__label">{{ row.label }}</dt>
                <dd class="as__value">
                  <span class="as__count">{{ t('assistant.settings.used', { used: row.usage.used, quota: row.usage.quota }) }}</span>
                  <VtProgressBar
                    :value="Math.min(row.usage.used, row.usage.quota)"
                    :max="Math.max(1, row.usage.quota)"
                    :tone="row.usage.used >= row.usage.quota ? 'warning' : 'accent'"
                    :label="row.label"
                    :value-text="t('assistant.settings.used', { used: row.usage.used, quota: row.usage.quota })"
                  />
                  <span class="as__reset">{{ resets(row.kind, row.usage.resets_at) }}</span>
                </dd>
              </div>
            </dl>
            <p class="as__hint">{{ t('assistant.settings.limits') }}</p>
          </section>
        </template>
      </section>
    </div>
  </AppShell>
</template>

<style scoped>
.st {
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 3.5) minmax(0, 1fr);
  gap: var(--vt-space-6);
}
.st__main {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
  gap: var(--vt-space-4);
  min-width: 0;
}
.as__title {
  margin: 0 0 var(--vt-space-1);
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.as__sub {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.as__note {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.as__card {
  display: grid;
  gap: var(--vt-space-4);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-bg-raised);
}
.as__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
}
.as__icon {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-10);
  height: var(--vt-space-10);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
}
.as__text {
  display: grid;
  flex: 1 1 calc(var(--vt-space-14) * 4);
  gap: var(--vt-space-1);
  min-width: 0;
}
.as__name {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m-medium);
}
.as__body,
.as__hint,
.as__reset,
.as__label {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
/* The soft badge is see-through: surface-1 under it keeps the amber text AA on the light theme (H60). */
.as__pill {
  display: inline-flex;
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-1);
}
.as__usage {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-14) * 4)), 1fr));
  gap: var(--vt-space-3);
  margin: 0;
}
.as__row {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.as__value {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
}
.as__count {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
@media (max-width: 1023.98px) {
  .st {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
