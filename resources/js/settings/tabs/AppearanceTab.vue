<script setup lang="ts">
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { VtIcon, VtSegmented, VtSelect, VtToggle, useToast } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE, SUPPORTED_LOCALES, isLocale } from '@/i18n'
import type { WorkspaceItem } from '@/shell'
import { settingsApi, type Theme, type UiPreferences } from '../api'
import { appearance, applyAppearance, type Appearance } from '../appearance'
import { saveRegional, switchLanguage } from '../account'
import { LANGUAGE_NAMES } from '../languages'

/**
 * Settings · Appearance (M6.1, Figma 135:16061). Theme, density, date format, toast time and reduced
 * motion are ventTask's own (ui_prefs); language and time zone are the account's (and ventSSO's when
 * it can take them). Every change shows at once and jumps back with an error toast if refused.
 */
defineProps<{ workspace: WorkspaceItem }>()
const i18n = useI18n()
const { t } = i18n
const page = usePage()
const { toast } = useToast()

const themes = computed<Theme[]>(() => (appearance.lightTheme ? ['dark', 'light', 'system'] : ['dark', 'system']))

const UI_KEY: Record<Exclude<keyof UiPreferences, 'pomodoro'>, keyof Appearance> = { theme: 'theme', density: 'density', date_format: 'dateFormat', toast_seconds: 'toastSeconds', reduce_motion: 'reduceMotion' }

async function save<K extends Exclude<keyof UiPreferences, 'pomodoro'>>(key: K, value: UiPreferences[K]) {
  const field = UI_KEY[key]
  const before = appearance[field]
  applyAppearance({ [field]: value } as Partial<Appearance>)
  try {
    await settingsApi.savePreferences({ [key]: value } as Partial<UiPreferences>)
  } catch {
    applyAppearance({ [field]: before } as Partial<Appearance>)
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const language = computed(() => (i18n.locale.value === PSEUDO_LOCALE ? 'en' : i18n.locale.value))
async function setLanguage(value: string | number) {
  if (!isLocale(value) || value === language.value) return
  try {
    await switchLanguage(i18n, page, value)
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const preferences = computed(() => (page.props as { preferences?: { timezone?: string; weekStart?: 0 | 1 | null } | null }).preferences ?? null)
const zones = computed(() => {
  const list = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : []
  const current = preferences.value?.timezone ?? 'UTC'
  return (list.includes(current) ? list : [current, ...list]).map((z) => ({ value: z, label: z }))
})
async function regional(change: { timezone?: string; week_start?: 0 | 1 | null }) {
  try {
    await saveRegional(page, change)
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const weekStart = computed(() => (preferences.value?.weekStart === null || preferences.value?.weekStart === undefined ? 'auto' : String(preferences.value.weekStart)))
const sample = new Date(Date.UTC(2026, 10, 29))
const dateFormats = computed(() => {
  const tag = language.value === 'en' ? 'en-US' : language.value
  return [
    { value: 'auto', label: t('settings.appearance.dateFormat.auto', { example: new Intl.DateTimeFormat(tag, { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: 'UTC' }).format(sample) }) },
    { value: 'medium', label: new Intl.DateTimeFormat(tag, { dateStyle: 'medium', timeZone: 'UTC' }).format(sample) },
    { value: 'iso', label: '2026-11-29' },
  ]
})
// M6.4 U7 (dev note 2): the Pomodoro — focus, short and long break, rounds before the long one.
type Pomodoro = UiPreferences['pomodoro']
const POMODORO_CHOICES: Record<keyof Pomodoro, number[]> = { focus: [15, 20, 25, 30, 45, 50, 60, 90], short: [3, 5, 10, 15], long: [10, 15, 20, 30], rounds: [2, 3, 4, 5, 6] }
const pomodoro = computed<Pomodoro>(() => ({ focus: 25, short: 5, long: 15, rounds: 4, ...((page.props as { preferences?: { pomodoro?: Partial<Pomodoro> } | null }).preferences?.pomodoro ?? {}) }))
const pomodoroOptions = (key: keyof Pomodoro) => {
  const values = POMODORO_CHOICES[key].includes(pomodoro.value[key]) ? POMODORO_CHOICES[key] : [...POMODORO_CHOICES[key], pomodoro.value[key]].sort((a, b) => a - b)
  return values.map((v) => ({ value: v, label: t(key === 'rounds' ? 'settings.appearance.pomodoro.roundsValue' : 'settings.appearance.pomodoro.minutes', { count: v }) }))
}
async function savePomodoro(key: keyof Pomodoro, value: number) {
  const prefs = (page.props as { preferences?: { pomodoro?: Pomodoro } | null }).preferences
  const before = { ...pomodoro.value }
  const next = { ...before, [key]: value }
  if (prefs) prefs.pomodoro = next
  try {
    await settingsApi.savePreferences({ pomodoro: next })
  } catch {
    if (prefs) prefs.pomodoro = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
const toastOptions = computed(() => [4, 6, 8, 12, 20].map((s) => ({ value: s, label: t(s === 8 ? 'settings.appearance.toast.default' : 'settings.appearance.toast.seconds', { count: s }) })))
</script>

<template>
  <div class="ap" data-testid="settings-appearance">
    <section class="ap__block">
      <h3 class="ap__label">{{ t('settings.appearance.theme.label') }}</h3>
      <div class="ap__themes" role="radiogroup" :aria-label="t('settings.appearance.theme.label')">
        <button
          v-for="theme in themes"
          :key="theme"
          type="button"
          role="radio"
          class="ap__theme"
          :class="`is-${theme}`"
          :data-theme-choice="theme"
          :aria-checked="appearance.theme === theme ? 'true' : 'false'"
          @click="save('theme', theme)"
        >
          <span class="ap__swatch" aria-hidden="true"><span class="ap__swatch-bar" /></span>
          <span class="ap__theme-name">
            <VtIcon v-if="appearance.theme === theme" name="check" :size="14" />
            {{ t(`settings.appearance.theme.${theme}`) }}
          </span>
        </button>
      </div>
    </section>

    <section class="ap__block">
      <h3 class="ap__label">{{ t('settings.appearance.density.label') }}</h3>
      <VtSegmented
        :model-value="appearance.density"
        :label="t('settings.appearance.density.label')"
        :options="[{ value: 'comfortable', label: t('settings.appearance.density.comfortable') }, { value: 'compact', label: t('settings.appearance.density.compact') }]"
        @update:model-value="(v: string) => save('density', v === 'compact' ? 'compact' : 'comfortable')"
      />
      <p class="ap__hint">{{ t('settings.appearance.density.hint') }}</p>
    </section>

    <div class="ap__grid">
      <label class="ap__field">
        <span class="ap__label">{{ t('settings.appearance.language') }}</span>
        <VtSelect data-testid="appearance-language" :model-value="language" :options="SUPPORTED_LOCALES.map((l) => ({ value: l, label: LANGUAGE_NAMES[l] }))" @update:model-value="setLanguage" />
      </label>
      <label class="ap__field">
        <span class="ap__label">{{ t('settings.appearance.timezone') }}</span>
        <VtSelect :model-value="preferences?.timezone ?? 'UTC'" :options="zones" @update:model-value="(v) => regional({ timezone: String(v) })" />
      </label>
      <label class="ap__field">
        <span class="ap__label">{{ t('settings.appearance.dateFormat.label') }}</span>
        <VtSelect :model-value="appearance.dateFormat" :options="dateFormats" @update:model-value="(v) => save('date_format', v === 'iso' || v === 'medium' ? v : 'auto')" />
      </label>
      <label class="ap__field">
        <span class="ap__label">{{ t('settings.appearance.weekStart.label') }}</span>
        <VtSelect
          :model-value="weekStart"
          :options="[{ value: 'auto', label: t('settings.appearance.weekStart.auto') }, { value: '1', label: t('settings.appearance.weekStart.monday') }, { value: '0', label: t('settings.appearance.weekStart.sunday') }]"
          @update:model-value="(v) => regional({ week_start: v === 'auto' ? null : v === '0' ? 0 : 1 })"
        />
      </label>
      <label class="ap__field">
        <span class="ap__label">{{ t('settings.appearance.toast.label') }}</span>
        <VtSelect :model-value="appearance.toastSeconds" :options="toastOptions" @update:model-value="(v) => save('toast_seconds', Number(v))" />
        <span class="ap__hint">{{ t('settings.appearance.toast.hint') }}</span>
      </label>
      <div class="ap__field ap__row">
        <div>
          <span class="ap__label">{{ t('settings.appearance.motion.label') }}</span>
          <p class="ap__hint">{{ t('settings.appearance.motion.hint') }}</p>
        </div>
        <VtToggle :model-value="appearance.reduceMotion === true" :label="t('settings.appearance.motion.label')" @update:model-value="(v: boolean) => save('reduce_motion', v ? true : null)" />
      </div>
    </div>

    <section class="ap__block" data-testid="appearance-pomodoro">
      <h3 class="ap__label">{{ t('settings.appearance.pomodoro.label') }}</h3>
      <p class="ap__hint">{{ t('settings.appearance.pomodoro.hint') }}</p>
      <div class="ap__grid ap__grid--wide">
        <label v-for="key in (['focus', 'short', 'long', 'rounds'] as const)" :key="key" class="ap__field">
          <span class="ap__label">{{ t(`settings.appearance.pomodoro.${key}`) }}</span>
          <VtSelect :data-testid="`pomodoro-${key}`" :model-value="pomodoro[key]" :options="pomodoroOptions(key)" @update:model-value="(v) => savePomodoro(key, Number(v))" />
        </label>
      </div>
    </section>
  </div>
</template>

<style scoped>
.ap {
  display: grid;
  align-content: start;
  gap: var(--vt-space-5);
}
.ap__block {
  display: grid;
  justify-items: start;
  gap: var(--vt-space-2);
}
.ap__label {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.ap__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ap__themes {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
}
.ap__theme {
  all: unset;
  box-sizing: border-box;
  display: grid;
  gap: var(--vt-space-2);
  width: calc(var(--vt-space-14) * 3);
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  cursor: pointer;
}
.ap__theme[aria-checked='true'] {
  border-color: var(--vt-accent);
}
.ap__theme:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.ap__swatch {
  display: block;
  height: calc(var(--vt-space-14) * 1.4);
  padding: var(--vt-space-2) var(--vt-space-2) 0 var(--vt-space-8);
  border-radius: var(--vt-radius-md);
  background: var(--vt-bg-base);
}
/* The swatches are pictures of each theme; the light one waits for venture-design's light tokens (H43). */
.is-light .ap__swatch,
.is-system .ap__swatch {
  background: linear-gradient(90deg, var(--vt-surface-2) 30%, var(--vt-text-primary) 30%);
}
.is-system .ap__swatch {
  background: linear-gradient(90deg, var(--vt-bg-base) 50%, var(--vt-surface-3) 50%);
}
.ap__swatch-bar {
  display: block;
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-accent);
}
.ap__theme-name {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  font: var(--vt-type-body-s-medium);
}
.ap__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-14) * 5)), 1fr));
  gap: var(--vt-space-4);
}
.ap__grid--wide {
  width: 100%;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-14) * 3)), 1fr));
}
.ap__field {
  display: grid;
  align-content: start;
  gap: var(--vt-space-2);
  min-width: 0;
}
.ap__row {
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
}
</style>
