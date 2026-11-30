<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtSegmented, VtSelect, VtToggle, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n, PSEUDO_LOCALE } from '@/i18n'
import { EVENT_GROUPS, INBOX_ALWAYS, inboxApi, type Channel, type NotificationSettings } from '@/inbox/api'
import PushCard from '@/push/PushCard.vue'
import type { WorkspaceItem } from '@/shell'

/**
 * Settings · Notifications (spec 10; M6.1 moved it into the settings modal; M6.7 E5 / I4, Figma
 * 136:16693 + dev notes): this device's browser notifications, the channel matrix per event (Inbox /
 * E-mail / Browser — the Inbox cannot be switched off for mentions and assignments), quiet hours and
 * work days (they hold e-mail and push, never the Inbox), and the summary e-mail (off / daily /
 * weekly). Every change is saved at once and jumps back with an error toast on a refusal.
 */
defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const settings = ref<NotificationSettings | null>(null)
const ready = ref(false)
const lang = computed(() => (locale.value === PSEUDO_LOCALE ? 'en' : locale.value))

onMounted(async () => {
  await loadNamespace('notifsettings').catch(() => undefined)
  ready.value = true
  try {
    settings.value = (await inboxApi.settings()).data
  } catch {
    toast({ variant: 'error', title: t('notifsettings.loadFailed') })
  }
})

async function save(change: Partial<NotificationSettings>): Promise<void> {
  if (!settings.value) return
  const before = JSON.parse(JSON.stringify(settings.value)) as NotificationSettings
  settings.value = { ...settings.value, ...change, events: { ...settings.value.events, ...(change.events ?? {}) } }
  try {
    settings.value = (await inboxApi.saveSettings(change)).data
  } catch {
    settings.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
function toggle(group: string, channel: Channel, on: boolean) {
  const current = settings.value!.events[group]!
  void save({ events: { [group]: { ...current, [channel]: on } } })
}

// Figma's order first (what needs me now), then the rest.
const ROWS = ['mentioned', 'assigned', 'approvals', 'reminders', 'followed', 'commented', 'status', 'messages', 'due', 'invited', 'files', 'import'] as const
const rows = ROWS.filter((g) => (EVENT_GROUPS as readonly string[]).includes(g))
const CHANNELS = [
  { key: 'app', label: 'notifsettings.inbox' },
  { key: 'email', label: 'notifsettings.email' },
  { key: 'push', label: 'notifsettings.browser' },
] as const

const hours = Array.from({ length: 24 }, (_, h) => `${String(h).padStart(2, '0')}:00`).map((v) => ({ value: v, label: v }))

// ISO days, Monday first; the names from Intl in the reader's language (2026-11-30 is a Monday).
const DAYS = [1, 2, 3, 4, 5, 6, 7]
const dayName = (iso: number, style: 'long' | 'narrow') => new Intl.DateTimeFormat(lang.value, { weekday: style, timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 10, 29 + iso)))
function toggleDay(day: number) {
  const days = settings.value!.workdays
  const next = days.includes(day) ? days.filter((d) => d !== day) : [...days, day].sort((a, b) => a - b)
  if (next.length === 0) return // at least one work day
  void save({ workdays: next })
}

const summary = computed(() => {
  const s = settings.value
  if (!s) return 'off'
  return s.digest.enabled ? s.digest.frequency : 'off'
})
const summaryOptions = computed(() => {
  const s = settings.value
  const time = s?.digest.time ?? '08:00'
  const first = Math.min(...(s?.workdays.length ? s.workdays : [1]))
  return [
    { value: 'off', label: t('notifsettings.summary.off') },
    { value: 'daily', label: t('notifsettings.summary.daily', { time }) },
    { value: 'weekly', label: t('notifsettings.summary.weekly', { day: dayName(first, 'long'), time }) },
  ]
})
function chooseSummary(value: string) {
  const digest = settings.value!.digest
  void save({ digest: value === 'off' ? { ...digest, enabled: false } : { ...digest, enabled: true, frequency: value as 'daily' | 'weekly' } })
}
</script>

<template>
  <div class="nt" data-testid="settings-notifications">
    <p v-if="!ready || !settings" class="nt__state">{{ t('project.loading') }}</p>
    <template v-else>
      <PushCard />

      <table class="grid" data-testid="notification-matrix">
        <thead>
          <tr>
            <th scope="col"><span class="nt__sr">{{ t('notifsettings.event') }}</span></th>
            <th v-for="c in CHANNELS" :key="c.key" scope="col">{{ t(c.label) }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="group in rows" :key="group">
            <th scope="row">
              {{ t(`notifsettings.events.${group}`) }}
              <span v-if="group === 'commented'" class="grid__note">{{ t('notifsettings.batched') }}</span>
            </th>
            <td v-for="c in CHANNELS" :key="c.key">
              <input
                type="checkbox"
                class="grid__check"
                :checked="c.key === 'app' && INBOX_ALWAYS.includes(group) ? true : settings.events[group]?.[c.key] ?? false"
                :disabled="c.key === 'app' && INBOX_ALWAYS.includes(group)"
                :title="c.key === 'app' && INBOX_ALWAYS.includes(group) ? t('notifsettings.alwaysInbox') : undefined"
                :aria-label="t('notifsettings.toggle', { event: t(`notifsettings.events.${group}`), channel: t(c.label) })"
                :data-testid="`notify-${group}-${c.key}`"
                @change="toggle(group, c.key, ($event.target as HTMLInputElement).checked)"
              />
            </td>
          </tr>
        </tbody>
      </table>

      <div class="nt__when">
        <section class="nt__block" aria-labelledby="nt-quiet">
          <div class="nt__head">
            <h3 id="nt-quiet" class="nt__title">{{ t('notifsettings.quiet.title') }}</h3>
            <VtToggle :model-value="settings.quiet.enabled" :label="t('notifsettings.quiet.toggle')" data-testid="quiet-toggle" @update:model-value="(v) => save({ quiet: { ...settings!.quiet, enabled: v } })" />
          </div>
          <div class="nt__range">
            <label class="nt__field"><span>{{ t('notifsettings.quiet.from') }}</span>
              <VtSelect :model-value="settings.quiet.from" :options="hours" size="sm" :disabled="!settings.quiet.enabled" data-testid="quiet-from" @update:model-value="(v) => save({ quiet: { ...settings!.quiet, from: String(v) } })" />
            </label>
            <label class="nt__field"><span>{{ t('notifsettings.quiet.to') }}</span>
              <VtSelect :model-value="settings.quiet.to" :options="hours" size="sm" :disabled="!settings.quiet.enabled" data-testid="quiet-to" @update:model-value="(v) => save({ quiet: { ...settings!.quiet, to: String(v) } })" />
            </label>
          </div>
          <p class="nt__hint">{{ t('notifsettings.quiet.text') }}</p>
        </section>
        <section class="nt__block" aria-labelledby="nt-days">
          <h3 id="nt-days" class="nt__title">{{ t('notifsettings.workdays.title') }}</h3>
          <div class="nt__days" role="group" :aria-labelledby="'nt-days'">
            <button
              v-for="day in DAYS"
              :key="day"
              type="button"
              class="nt__day"
              :class="{ 'is-on': settings.workdays.includes(day) }"
              :aria-pressed="settings.workdays.includes(day)"
              :aria-label="dayName(day, 'long')"
              :title="dayName(day, 'long')"
              :data-testid="`workday-${day}`"
              @click="toggleDay(day)"
            >
              {{ dayName(day, 'narrow') }}
            </button>
          </div>
          <p class="nt__hint">{{ t('notifsettings.workdays.text') }}</p>
        </section>
      </div>

      <section class="nt__block" aria-labelledby="nt-summary">
        <h3 id="nt-summary" class="nt__title">{{ t('notifsettings.summary.title') }}</h3>
        <div class="nt__summary">
          <VtSegmented :model-value="summary" :options="summaryOptions" :label="t('notifsettings.summary.title')" data-testid="summary-choice" @update:model-value="chooseSummary" />
          <label class="nt__field nt__field--inline"><span>{{ t('notifsettings.summary.sendAt') }}</span>
            <VtSelect :model-value="settings.digest.time" :options="hours" size="sm" :disabled="!settings.digest.enabled" data-testid="summary-time" @update:model-value="(v) => save({ digest: { ...settings!.digest, time: String(v) } })" />
          </label>
        </div>
        <p class="nt__hint">{{ t('notifsettings.summary.text') }}</p>
      </section>

      <section class="nt__block nt__more" aria-labelledby="nt-more">
        <h3 id="nt-more" class="nt__title">{{ t('notifsettings.more') }}</h3>
        <!-- M6.2 T8 (Figma 138:19620 dev note 3): automatic reminders on tasks assigned to me, 09:00 my time. -->
        <div v-for="key in (['day_before', 'on_due'] as const)" :key="key" class="nt__row">
          <div>
            <p class="nt__label">{{ t(`tasklevel.reminder.auto.${key}`) }}</p>
            <p class="nt__hint">{{ t('tasklevel.reminder.autoHint') }}</p>
          </div>
          <VtToggle
            :model-value="settings.reminders?.[key] ?? false"
            :label="t(`tasklevel.reminder.auto.${key}`)"
            :data-testid="`settings-reminder-${key}`"
            @update:model-value="(v) => save({ reminders: { day_before: settings!.reminders?.day_before ?? false, on_due: settings!.reminders?.on_due ?? false, [key]: v } })"
          />
        </div>
        <div class="nt__row">
          <div>
            <p class="nt__label">{{ t('notifsettings.ownTitle') }}</p>
            <p class="nt__hint">{{ t('notifsettings.ownText') }}</p>
          </div>
          <VtToggle :model-value="true" disabled :label="t('notifsettings.ownTitle')" />
        </div>
      </section>
    </template>
  </div>
</template>

<style scoped>
.nt {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
}
/* The modal's pane may be shorter than the content: nothing shrinks, the pane scrolls. */
.nt > * {
  flex: none;
}
.nt__state {
  margin: 0;
  color: var(--vt-text-secondary);
}
.nt__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.grid {
  width: 100%;
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  border-collapse: separate;
  border-spacing: 0;
}
.grid th,
.grid td {
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
  text-align: left;
}
.grid tbody tr:last-child th,
.grid tbody tr:last-child td {
  border-bottom: 0;
}
.grid td {
  width: calc(var(--vt-space-14) * 1.5);
  text-align: center;
}
.grid thead th {
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-medium);
  text-align: center;
}
.grid tbody th {
  font-weight: var(--vt-weight-regular);
}
.grid__note {
  margin-left: var(--vt-space-2);
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
.grid__check {
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  margin: 0;
  accent-color: var(--vt-accent);
  vertical-align: middle;
}
.nt__when {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-14) * 5)), 1fr));
  gap: var(--vt-space-5);
}
.nt__block {
  display: grid;
  gap: var(--vt-space-2);
  align-content: start;
}
.nt__head,
.nt__row {
  display: flex;
  gap: var(--vt-space-4);
  align-items: center;
  justify-content: space-between;
}
.nt__title {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-medium);
}
.nt__label {
  margin: 0;
}
.nt__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
.nt__range {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--vt-space-3);
}
.nt__field {
  display: grid;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
.nt__field--inline {
  grid-auto-flow: column;
  align-items: center;
}
.nt__days {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.nt__day {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  padding: 0;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-full);
  background: transparent;
  color: var(--vt-text-secondary);
  font: inherit;
  font-size: var(--vt-type-caption-size);
  cursor: pointer;
}
.nt__day.is-on {
  border-color: var(--vt-accent-line);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.nt__day:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.nt__summary {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3) var(--vt-space-4);
  align-items: center;
}
.nt__more {
  padding-top: var(--vt-space-4);
  border-top: 1px solid var(--vt-border-subtle);
}
</style>
