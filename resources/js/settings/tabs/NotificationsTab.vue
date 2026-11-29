<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { VtSelect, VtToggle, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { EVENT_GROUPS, inboxApi, type NotificationSettings } from '@/inbox/api'
import type { WorkspaceItem } from '@/shell'

/**
 * Settings · Notifications (spec 10, Figma 117:8741; M6.1 moves it into the settings modal, 136:16693):
 * per event in-app, e-mail and daily digest; the digest's time and days; quiet hours. Every change is
 * saved at once and jumps back on a refusal. Browser push, work days and a weekly summary come with
 * M6.7 (no backend yet — the push row says so, nothing pretends to work).
 */
defineProps<{ workspace: WorkspaceItem }>()
const { t } = useI18n()
const { toast } = useToast()
const settings = ref<NotificationSettings | null>(null)

onMounted(async () => {
  try {
    settings.value = (await inboxApi.settings()).data
  } catch {
    toast({ variant: 'error', title: t('settings.notifications.loadFailed') })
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
function toggle(group: string, channel: 'app' | 'email' | 'digest', on: boolean) {
  const current = settings.value!.events[group]!
  void save({ events: { [group]: { ...current, [channel]: on } } })
}

const hours = Array.from({ length: 24 }, (_, h) => `${String(h).padStart(2, '0')}:00`).map((v) => ({ value: v, label: v }))
const dayPresets = [
  { value: '1,2,3,4,5', label: 'weekdays' },
  { value: '1,2,3,4,5,6,7', label: 'everyday' },
]
</script>

<template>
  <div data-testid="settings-notifications">
    <p v-if="!settings" class="st__state">{{ t('project.loading') }}</p>
    <template v-else>
      <table class="grid">
        <thead>
          <tr>
            <th scope="col">{{ t('settings.notifications.event') }}</th>
            <th scope="col">{{ t('settings.notifications.app') }}</th>
            <th scope="col">{{ t('settings.notifications.email') }}</th>
            <th scope="col">{{ t('settings.notifications.digest') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="group in EVENT_GROUPS" :key="group">
            <th scope="row">
              {{ t(`settings.notifications.events.${group}`) }}
              <span v-if="group === 'commented'" class="grid__note">{{ t('settings.notifications.batched') }}</span>
            </th>
            <td v-for="channel in (['app', 'email', 'digest'] as const)" :key="channel">
              <input
                type="checkbox"
                class="grid__check"
                :checked="settings.events[group]?.[channel]"
                :aria-label="t('settings.notifications.toggle', { event: t(`settings.notifications.events.${group}`), channel: t(`settings.notifications.${channel}`) })"
                @change="toggle(group, channel, ($event.target as HTMLInputElement).checked)"
              />
            </td>
          </tr>
        </tbody>
      </table>

      <div class="cards">
        <section class="card" :aria-label="t('settings.notifications.digestTitle')">
          <div class="card__row">
            <div>
              <h3 class="card__title">{{ t('settings.notifications.digestTitle') }}</h3>
              <p class="card__text">{{ t('settings.notifications.digestText') }}</p>
            </div>
            <VtToggle :model-value="settings.digest.enabled" :label="t('settings.notifications.digestTitle')" @update:model-value="(v) => save({ digest: { ...settings!.digest, enabled: v } })" />
          </div>
          <div class="card__fields">
            <label class="field"><span>{{ t('settings.notifications.sendAt') }}</span>
              <VtSelect :model-value="settings.digest.time" :options="hours" size="sm" @update:model-value="(v) => save({ digest: { ...settings!.digest, time: String(v) } })" />
            </label>
            <label class="field"><span>{{ t('settings.notifications.days') }}</span>
              <VtSelect
                :model-value="settings.digest.days.join(',')"
                :options="dayPresets.map((d) => ({ value: d.value, label: t(`settings.notifications.daysPreset.${d.label}`) }))"
                size="sm"
                @update:model-value="(v) => save({ digest: { ...settings!.digest, days: String(v).split(',').map(Number) } })"
              />
            </label>
          </div>
        </section>
        <section class="card" :aria-label="t('settings.notifications.quietTitle')">
          <div class="card__row">
            <div>
              <h3 class="card__title">{{ t('settings.notifications.quietTitle') }}</h3>
              <p class="card__text">{{ t('settings.notifications.quietText', { from: settings.quiet.from, to: settings.quiet.to }) }}</p>
            </div>
            <VtToggle :model-value="settings.quiet.enabled" :label="t('settings.notifications.quietTitle')" @update:model-value="(v) => save({ quiet: { ...settings!.quiet, enabled: v } })" />
          </div>
          <div class="card__row">
            <div>
              <h3 class="card__title">{{ t('settings.notifications.ownTitle') }}</h3>
              <p class="card__text">{{ t('settings.notifications.ownText') }}</p>
            </div>
            <VtToggle :model-value="true" disabled :label="t('settings.notifications.ownTitle')" />
          </div>
          <!-- M6.2 T8 (Figma 138:19620 dev note 3): automatic reminders on tasks assigned to me, 09:00 my time. -->
          <div v-for="key in (['day_before', 'on_due'] as const)" :key="key" class="card__row">
            <div>
              <h3 class="card__title">{{ t(`tasklevel.reminder.auto.${key}`) }}</h3>
              <p class="card__text">{{ t('tasklevel.reminder.autoHint') }}</p>
            </div>
            <VtToggle
              :model-value="settings.reminders?.[key] ?? false"
              :label="t(`tasklevel.reminder.auto.${key}`)"
              :data-testid="`settings-reminder-${key}`"
              @update:model-value="(v) => save({ reminders: { day_before: settings!.reminders?.day_before ?? false, on_due: settings!.reminders?.on_due ?? false, [key]: v } })"
            />
          </div>
          <div class="card__row">
            <div>
              <h3 class="card__title">{{ t('settings.notifications.pushTitle') }}</h3>
              <p class="card__text">{{ t('settings.notifications.pushText') }}</p>
            </div>
            <VtToggle :model-value="false" disabled :label="t('settings.notifications.pushTitle')" />
          </div>
        </section>
      </div>
    </template>
  </div>
</template>

<style scoped>
.st__state {
  margin: 0;
  color: var(--vt-text-secondary);
}
.grid {
  width: 100%;
  margin-bottom: var(--vt-space-5);
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  border-collapse: separate;
  border-spacing: 0;
  background: var(--vt-surface-1);
}
.grid th,
.grid td {
  padding: var(--vt-space-3) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
  text-align: left;
}
.grid thead th {
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-overline-size);
  text-transform: uppercase;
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
  width: var(--vt-space-4);
  height: var(--vt-space-4);
  accent-color: var(--vt-accent);
}
.cards {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-14) * 6)), 1fr));
  gap: var(--vt-space-4);
}
.card {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.card__row {
  display: flex;
  gap: var(--vt-space-4);
  align-items: center;
  justify-content: space-between;
}
.card__title {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
}
.card__text {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
.card__fields {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--vt-space-3);
}
.field {
  display: grid;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
</style>
