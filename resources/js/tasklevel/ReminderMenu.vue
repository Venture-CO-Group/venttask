<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtButton, VtIcon, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { inboxApi } from '@/inbox/api'
import { zonedToUtc } from '@/project/dates'
import { reminderPresets } from './kinds'

/**
 * Figma 138:19620 "Remind me": In 1 hour · Tomorrow 09:00 · Next Monday 09:00 · Pick date & time…,
 * then the automatic reminders ("1 day before due", "On the due date") — personal defaults for the
 * tasks assigned to me, the same switches as Settings → Notifications.
 */
const props = defineProps<{ today: string; locale: string; timeZone?: string }>()
const emit = defineEmits<{ remind: [at: string] }>()
const { t } = useI18n()
const { toast } = useToast()
const presets = computed(() => reminderPresets(new Date(), props.today, props.timeZone))
const timeOf = (at: string) => new Intl.DateTimeFormat(props.locale, { hour: '2-digit', minute: '2-digit', timeZone: props.timeZone }).format(new Date(at))

const custom = ref(false)
const date = ref('')
const time = ref('09:00')
function setCustom() {
  if (!date.value || !time.value) return
  emit('remind', zonedToUtc(date.value, time.value, props.timeZone))
}

const auto = ref<{ day_before: boolean; on_due: boolean } | null>(null)
onMounted(async () => {
  try {
    auto.value = (await inboxApi.settings()).data.reminders ?? { day_before: false, on_due: false }
  } catch {
    auto.value = null // the switches stay hidden; Settings → Notifications has them too
  }
})
async function toggleAuto(key: 'day_before' | 'on_due') {
  if (!auto.value) return
  const before = auto.value
  auto.value = { ...before, [key]: !before[key] }
  try {
    await inboxApi.saveSettings({ reminders: { [key]: auto.value[key] } })
  } catch {
    auto.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
</script>

<template>
  <div class="rm" data-testid="reminder-menu">
    <p class="rm__overline">{{ t('tasklevel.reminder.title') }}</p>
    <button v-for="p in presets" :key="p.key" type="button" class="rm__item" :data-testid="`reminder-${p.key}`" @click="emit('remind', p.at)">
      <VtIcon name="clock" :size="16" /><span class="rm__label">{{ t(`tasklevel.reminder.preset.${p.key}`) }}</span><span class="rm__value">{{ timeOf(p.at) }}</span>
    </button>
    <button v-if="!custom" type="button" class="rm__item" data-testid="reminder-custom" @click="custom = true">
      <VtIcon name="calendar" :size="16" /><span class="rm__label">{{ t('tasklevel.reminder.custom') }}</span>
    </button>
    <form v-else class="rm__custom" @submit.prevent="setCustom">
      <input v-model="date" type="date" :min="today" :aria-label="t('tasklevel.reminder.date')" data-testid="reminder-date" />
      <input v-model="time" type="time" :aria-label="t('tasklevel.reminder.time')" data-testid="reminder-time" />
      <VtButton type="submit" size="sm" :disabled="!date" data-testid="reminder-set">{{ t('tasklevel.reminder.setButton') }}</VtButton>
    </form>
    <template v-if="auto">
      <hr class="rm__rule" />
      <button v-for="key in (['day_before', 'on_due'] as const)" :key="key" type="button" class="rm__item" role="menuitemcheckbox" :aria-checked="auto[key]" :data-testid="`reminder-auto-${key}`" @click="toggleAuto(key)">
        <VtIcon name="bell" :size="16" /><span class="rm__label">{{ t(`tasklevel.reminder.auto.${key}`) }}</span>
        <VtIcon v-if="auto[key]" name="check" :size="16" class="rm__check" />
        <span v-else-if="key === 'on_due'" class="rm__value">09:00</span>
      </button>
      <p class="rm__hint">{{ t('tasklevel.reminder.autoHint') }}</p>
    </template>
  </div>
</template>

<style scoped>
.rm {
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
  width: calc(var(--vt-space-14) * 4 + var(--vt-space-6) + var(--vt-space-1) / 2);
  max-width: 100%;
}
.rm__overline {
  margin: 0;
  padding: var(--vt-space-1) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.rm__item {
  all: unset;
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-height: var(--vt-space-8);
  padding: 0 calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.rm__item:hover,
.rm__item:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.rm__item:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.rm__label {
  flex: 1;
  font: var(--vt-type-body-s-medium);
}
.rm__value {
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
.rm__check {
  color: var(--vt-accent);
}
.rm__custom {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  padding: var(--vt-space-1) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.rm__custom input {
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  color-scheme: dark;
}
.rm__rule {
  width: 100%;
  margin: var(--vt-space-1) 0;
  border: 0;
  border-top: 1px solid var(--vt-border-subtle);
}
.rm__hint {
  margin: 0;
  padding: var(--vt-space-1) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
</style>
