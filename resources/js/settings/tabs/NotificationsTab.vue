<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { VtButton, VtCheckbox, VtIcon, VtInput, VtSelect, VtToggle, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n, PSEUDO_LOCALE } from '@/i18n'
import { EVENT_SECTIONS, inboxApi, type Channel, type NotificationSettings } from '@/inbox/api'
import PushCard from '@/push/PushCard.vue'
import { testPush } from '@/push/device'
import type { ShellProps, WorkspaceItem } from '@/shell'

/**
 * Settings · Notifications (spec 10; M6.10 — Figma 160:26327 + dev notes 1–4, in place of the
 * Figma-less M6.7 build): this device's browser notifications with quiet hours and working days (they
 * hold the browser push only, the Inbox collects everything; a blocked browser gets a warning); the
 * event matrix — the code's twelve events in two groups × Inbox (always on, the source of truth) /
 * E-mail (immediate; kept by the owner's decision, H67) / Browser / Digest; the summary e-mail (off / daily / weekly, the time in 30-minute steps in the profile
 * time zone, the weekday only for weekly); and "More": follow the projects I create, notify me about my
 * own actions, mute a project (Inbox only), send a test (this device + a preview of the summary). Every
 * change is saved at once and jumps back with an error toast on a refusal (rule 6).
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const { toast } = useToast()
const page = usePage()
const settings = ref<NotificationSettings | null>(null)
const ready = ref(false)
const lang = computed(() => (locale.value === PSEUDO_LOCALE ? 'en' : locale.value))
const zone = computed(() => (page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone)
const push = ref<InstanceType<typeof PushCard> | null>(null)

onMounted(async () => {
  await loadNamespace('notifsettings').catch(() => undefined)
  ready.value = true
  try {
    settings.value = (await inboxApi.settings()).data
  } catch {
    toast({ variant: 'error', title: t('notifsettings.loadFailed') })
  }
})

type Change = Parameters<typeof inboxApi.saveSettings>[0]
async function save(change: Change): Promise<void> {
  if (!settings.value) return
  const before = JSON.parse(JSON.stringify(settings.value)) as NotificationSettings
  const s = settings.value
  settings.value = {
    ...s,
    ...(change as Partial<NotificationSettings>),
    events: Object.fromEntries(Object.entries(s.events).map(([g, c]) => [g, { ...c, ...(change.events?.[g] ?? {}) }])),
    more: { follow_own_projects: s.more?.follow_own_projects ?? true, own_actions: s.more?.own_actions ?? false, ...(change.more ?? {}) },
  }
  try {
    settings.value = (await inboxApi.saveSettings(change)).data
  } catch {
    settings.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
const toggle = (group: string, channel: Channel, on: boolean) => void save({ events: { [group]: { [channel]: on } } })

// ---- the matrix (160:26332, dev note 1) -----------------------------------------------------------
const SECTIONS = [
  { key: 'tasks', rows: EVENT_SECTIONS.tasks },
  { key: 'projects', rows: EVENT_SECTIONS.projects },
] as const
const COLUMNS = [
  { key: 'app', label: 'notifsettings.inbox', icon: 'inbox' },
  // Closing review I4 (owner decision 2026-12-01, HUMAN-QUEUE H67): the immediate e-mail per event stays —
  // a deviation from Figma 160:26327, which shows only Inbox / Browser / Digest.
  { key: 'email', label: 'notifsettings.email', icon: 'send' },
  { key: 'push', label: 'notifsettings.browser', icon: 'globe' },
  { key: 'digest', label: 'notifsettings.digest', icon: 'mail' },
] as const

// ---- quiet hours and working days (160:26506, dev note 2) -----------------------------------------
const times = Array.from({ length: 48 }, (_, i) => `${String(Math.floor(i / 2)).padStart(2, '0')}:${i % 2 ? '30' : '00'}`).map((v) => ({ value: v, label: v }))
// ISO days, Monday first; the names from Intl in the reader's language (2026-11-30 is a Monday).
const DAYS = [1, 2, 3, 4, 5, 6, 7]
const dayName = (iso: number, style: 'long' | 'short') => new Intl.DateTimeFormat(lang.value, { weekday: style, timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 10, 29 + iso)))
function toggleDay(day: number) {
  const days = settings.value!.workdays
  const next = days.includes(day) ? days.filter((d) => d !== day) : [...days, day].sort((a, b) => a - b)
  if (next.length === 0) return // at least one working day
  void save({ workdays: next })
}

// ---- the summary e-mail (160:26564, dev note 3) ---------------------------------------------------
const frequency = computed(() => (settings.value?.digest.enabled ? settings.value.digest.frequency : 'off'))
const FREQUENCIES = ['off', 'daily', 'weekly'] as const
function chooseFrequency(value: (typeof FREQUENCIES)[number]) {
  const digest = settings.value!.digest
  void save({ digest: value === 'off' ? { ...digest, enabled: false } : { ...digest, enabled: true, frequency: value } })
}
const weekday = computed(() => settings.value?.digest.weekday ?? Math.min(...(settings.value?.workdays.length ? settings.value.workdays : [1])))
const weekdays = computed(() => DAYS.map((d) => ({ value: d, label: dayName(d, 'long') })))

// ---- More (160:26609, dev note 4) -----------------------------------------------------------------
const projects = computed(() => ((page.props.shell as ShellProps | null)?.projects ?? []).map((p) => ({ id: p.id, name: p.name })))
const muting = ref(false)
const muted = ref<string[] | null>(null)
const query = ref('')
const shown = computed(() => {
  const q = query.value.trim().toLocaleLowerCase(lang.value)
  return projects.value.filter((p) => q === '' || p.name.toLocaleLowerCase(lang.value).includes(q))
})
async function openMutes() {
  muting.value = !muting.value
  if (!muting.value || muted.value !== null) return
  try {
    muted.value = (await inboxApi.mutes(props.workspace.slug)).data
  } catch {
    muting.value = false
    toast({ variant: 'error', title: t('notifsettings.loadFailed') })
  }
}
async function mute(projectId: string, on: boolean) {
  const before = muted.value ?? []
  muted.value = on ? [...before, projectId] : before.filter((id) => id !== projectId)
  try {
    await inboxApi.mute(props.workspace.slug, projectId, on)
  } catch {
    muted.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const testing = ref(false)
async function sendTest() {
  if (testing.value) return
  testing.value = true
  try {
    const device = push.value?.state === 'on' ? await testPush().catch(() => false) : null
    const mail = (await inboxApi.testDigest()).data.sent
    if (device === false || !mail) toast({ variant: 'error', title: t('notifsettings.more.test.failed') })
    else toast({ variant: 'success', title: device ? t('notifsettings.more.test.sent') : t('notifsettings.more.test.sentMail') })
  } catch {
    toast({ variant: 'error', title: t('notifsettings.more.test.failed') })
  } finally {
    testing.value = false
  }
}
</script>

<template>
  <div class="nt" data-testid="settings-notifications">
    <p v-if="!ready || !settings" class="nt__state">{{ t('project.loading') }}</p>
    <template v-else>
      <!-- Browser notifications · quiet hours (160:26506), blocked (160:26652) -->
      <section class="nt__card" aria-labelledby="nt-browser">
        <h3 id="nt-browser" class="nt__overline">{{ t('notifsettings.browserTitle') }}</h3>
        <PushCard ref="push" />
        <div class="nt__row">
          <div class="nt__text">
            <p class="nt__label">{{ t('notifsettings.quiet.title') }}</p>
            <p class="nt__hint">{{ t('notifsettings.quiet.text') }}</p>
          </div>
          <VtToggle :model-value="settings.quiet.enabled" :label="t('notifsettings.quiet.toggle')" data-testid="quiet-toggle" @update:model-value="(v: boolean) => save({ quiet: { ...settings!.quiet, enabled: v } })" />
        </div>
        <template v-if="settings.quiet.enabled">
          <div class="nt__range">
            <label class="nt__inline" for="nt-quiet-from">{{ t('notifsettings.quiet.from') }}</label>
            <VtSelect id="nt-quiet-from" class="nt__time" :model-value="settings.quiet.from" :options="times" size="sm" icon="clock" data-testid="quiet-from" @update:model-value="(v) => save({ quiet: { ...settings!.quiet, from: String(v) } })" />
            <label class="nt__inline" for="nt-quiet-to">{{ t('notifsettings.quiet.to') }}</label>
            <VtSelect id="nt-quiet-to" class="nt__time" :model-value="settings.quiet.to" :options="times" size="sm" icon="clock" data-testid="quiet-to" @update:model-value="(v) => save({ quiet: { ...settings!.quiet, to: String(v) } })" />
          </div>
          <p id="nt-days" class="nt__inline">{{ t('notifsettings.workdays.title') }}</p>
          <div class="nt__days" role="group" aria-labelledby="nt-days">
            <button
              v-for="day in DAYS"
              :key="day"
              type="button"
              class="nt__chip"
              :class="{ 'is-on': settings.workdays.includes(day) }"
              :aria-pressed="settings.workdays.includes(day)"
              :aria-label="dayName(day, 'long')"
              :data-testid="`workday-${day}`"
              @click="toggleDay(day)"
            >
              {{ dayName(day, 'short') }}
            </button>
          </div>
        </template>
      </section>

      <!-- The event matrix (160:26332) -->
      <section class="nt__card" aria-labelledby="nt-matrix">
        <h3 id="nt-matrix" class="nt__overline">{{ t('notifsettings.matrixTitle') }}</h3>
        <!-- Four channels (E-mail kept, H67) do not fit a phone: the matrix scrolls inside its card. -->
        <div class="mx-scroll">
        <table class="mx" data-testid="notification-matrix">
          <thead>
            <tr>
              <th scope="col" class="mx__event">{{ t('notifsettings.event') }}</th>
              <th v-for="c in COLUMNS" :key="c.key" scope="col" class="mx__col">
                <span class="mx__head"><VtIcon :name="c.icon" :size="14" aria-hidden="true" />{{ t(c.label) }}</span>
              </th>
            </tr>
          </thead>
          <tbody v-for="section in SECTIONS" :key="section.key">
            <tr>
              <th scope="colgroup" :colspan="COLUMNS.length + 1" class="mx__group">{{ t(`notifsettings.sections.${section.key}`) }}</th>
            </tr>
            <tr v-for="group in section.rows" :key="group" class="mx__row">
              <th scope="row" class="mx__name">{{ t(`notifsettings.events.${group}`) }}</th>
              <td v-for="c in COLUMNS" :key="c.key" class="mx__cell" :class="{ 'is-locked': c.key === 'app' }">
                <VtCheckbox
                  :model-value="c.key === 'app' ? true : (settings.events[group]?.[c.key] ?? false)"
                  :disabled="c.key === 'app'"
                  :title="c.key === 'app' ? t('notifsettings.inboxLocked') : undefined"
                  :data-testid="`notify-${group}-${c.key}`"
                  @update:model-value="(v: boolean) => toggle(group, c.key, v)"
                  ><span class="nt__sr">{{ t('notifsettings.toggle', { event: t(`notifsettings.events.${group}`), channel: t(c.label) }) }}</span></VtCheckbox
                >
              </td>
            </tr>
          </tbody>
        </table>
        </div>
        <p class="nt__hint">{{ t('notifsettings.matrixNote') }}</p>
      </section>

      <!-- The summary e-mail (160:26564) -->
      <section class="nt__card" aria-labelledby="nt-summary">
        <h3 id="nt-summary" class="nt__overline">{{ t('notifsettings.summary.title') }}</h3>
        <div class="nt__days" role="radiogroup" aria-labelledby="nt-summary" data-testid="summary-choice">
          <button
            v-for="f in FREQUENCIES"
            :key="f"
            type="button"
            role="radio"
            class="nt__chip"
            :class="{ 'is-on': frequency === f }"
            :aria-checked="frequency === f"
            :data-testid="`summary-${f}`"
            @click="chooseFrequency(f)"
          >
            {{ t(`notifsettings.summary.${f}`) }}
          </button>
        </div>
        <template v-if="settings.digest.enabled">
          <div class="nt__row">
            <label class="nt__label nt__grow" for="nt-send-at">{{ t('notifsettings.summary.sendAt') }}</label>
            <VtSelect id="nt-send-at" class="nt__time" :model-value="settings.digest.time" :options="times" size="sm" icon="clock" data-testid="summary-time" @update:model-value="(v) => save({ digest: { ...settings!.digest, time: String(v) } })" />
          </div>
          <div v-if="settings.digest.frequency === 'weekly'" class="nt__row">
            <label class="nt__label nt__grow" for="nt-weekday">{{ t('notifsettings.summary.weeklyOn') }}</label>
            <VtSelect id="nt-weekday" class="nt__day" :model-value="weekday" :options="weekdays" size="sm" icon="calendar" data-testid="summary-weekday" @update:model-value="(v) => save({ digest: { ...settings!.digest, weekday: Number(v) } })" />
          </div>
        </template>
        <p class="nt__hint">{{ t('notifsettings.summary.text', { zone }) }}</p>
      </section>

      <!-- More (160:26609) -->
      <section class="nt__card" aria-labelledby="nt-more">
        <h3 id="nt-more" class="nt__overline">{{ t('notifsettings.more.title') }}</h3>
        <div class="nt__item">
          <div class="nt__text">
            <p class="nt__label">{{ t('notifsettings.more.follow.title') }}</p>
            <p class="nt__hint">{{ t('notifsettings.more.follow.text') }}</p>
          </div>
          <VtToggle :model-value="settings.more?.follow_own_projects ?? true" :label="t('notifsettings.more.follow.title')" data-testid="more-follow" @update:model-value="(v: boolean) => save({ more: { follow_own_projects: v } })" />
        </div>
        <div class="nt__item">
          <div class="nt__text">
            <p class="nt__label">{{ t('notifsettings.more.own.title') }}</p>
            <p class="nt__hint">{{ t('notifsettings.more.own.text') }}</p>
          </div>
          <VtToggle :model-value="settings.more?.own_actions ?? false" :label="t('notifsettings.more.own.title')" data-testid="more-own" @update:model-value="(v: boolean) => save({ more: { own_actions: v } })" />
        </div>
        <div class="nt__item nt__item--wrap">
          <div class="nt__text">
            <p class="nt__label">{{ t('notifsettings.more.mute.title') }}</p>
            <p class="nt__hint">{{ t('notifsettings.more.mute.text') }}</p>
          </div>
          <VtButton variant="secondary" size="sm" :aria-expanded="muting" aria-controls="nt-mutes" data-testid="more-mute" @click="openMutes">{{ muting ? t('notifsettings.more.mute.done') : t('notifsettings.more.mute.choose') }}</VtButton>
          <div v-if="muting" id="nt-mutes" class="nt__mutes" data-testid="mute-picker">
            <VtInput v-model="query" size="sm" icon="search" :placeholder="t('notifsettings.more.mute.search')" :aria-label="t('notifsettings.more.mute.search')" />
            <p v-if="muted === null" class="nt__hint">{{ t('project.loading') }}</p>
            <p v-else-if="!shown.length" class="nt__hint">{{ t('notifsettings.more.mute.none') }}</p>
            <ul v-else class="nt__list">
              <li v-for="p in shown" :key="p.id">
                <VtCheckbox :model-value="muted.includes(p.id)" data-testid="mute-project" @update:model-value="(v: boolean) => mute(p.id, v)">{{ p.name }}</VtCheckbox>
              </li>
            </ul>
          </div>
        </div>
        <div class="nt__item">
          <div class="nt__text">
            <p class="nt__label">{{ t('notifsettings.more.test.title') }}</p>
            <p class="nt__hint">{{ t('notifsettings.more.test.text') }}</p>
          </div>
          <VtButton variant="secondary" size="sm" icon="bell" :loading="testing" data-testid="more-test" @click="sendTest">{{ t('notifsettings.more.test.button') }}</VtButton>
        </div>
        <!-- M6.2 T8 (Figma 138:19620 dev note 3): automatic reminders on tasks assigned to me, 09:00 my time. -->
        <div v-for="key in (['day_before', 'on_due'] as const)" :key="key" class="nt__item">
          <div class="nt__text">
            <p class="nt__label">{{ t(`tasklevel.reminder.auto.${key}`) }}</p>
            <p class="nt__hint">{{ t('tasklevel.reminder.autoHint') }}</p>
          </div>
          <VtToggle
            :model-value="settings.reminders?.[key] ?? false"
            :label="t(`tasklevel.reminder.auto.${key}`)"
            :data-testid="`settings-reminder-${key}`"
            @update:model-value="(v: boolean) => save({ reminders: { [key]: v } })"
          />
        </div>
      </section>
    </template>
  </div>
</template>

<style scoped>
.nt {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-6);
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
.nt__card {
  display: grid;
  gap: var(--vt-space-3);
  min-width: 0;
}
.nt__overline {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: 0.06em;
  text-transform: uppercase;
}
.nt__row,
.nt__item {
  display: flex;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  align-items: center;
}
.nt__item {
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.nt__item--wrap {
  flex-wrap: wrap;
}
.nt__text,
.nt__grow {
  flex: 1 1 auto;
  min-width: 0;
}
.nt__label {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.nt__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.nt__inline {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.nt__range {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  align-items: center;
}
.nt__time {
  width: calc(var(--vt-space-14) * 1.9);
}
.nt__day {
  width: calc(var(--vt-space-14) * 2.6);
}
.nt__days {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
}
.nt__chip {
  display: inline-flex;
  align-items: center;
  height: var(--vt-space-8);
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.nt__chip.is-on {
  border-color: var(--vt-accent-line);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.nt__chip:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.nt__mutes {
  display: grid;
  flex: 1 1 100%;
  gap: var(--vt-space-2);
}
.nt__list {
  display: grid;
  gap: var(--vt-space-2);
  max-height: calc(var(--vt-space-14) * 3.5);
  margin: 0;
  padding: var(--vt-space-1) 0;
  overflow: auto;
  list-style: none;
}
.mx-scroll {
  min-width: 0;
  overflow-x: auto;
}
.mx {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0 var(--vt-space-1);
}
.mx th,
.mx td {
  padding: var(--vt-space-2) var(--vt-space-3);
  text-align: left;
}
.mx thead th {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.mx__col,
.mx__cell {
  width: calc(var(--vt-space-14) * 1.6);
  text-align: center !important;
}
.mx__head {
  display: inline-flex;
  gap: calc(var(--vt-space-1) * 1.5);
  align-items: center;
}
.mx__group {
  padding-top: var(--vt-space-3) !important;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: 0.06em;
  text-transform: uppercase;
}
.mx__name {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
/* Every other row on surface-1 (160:26332). */
.mx__row:nth-child(even) > * {
  background: var(--vt-surface-1);
}
.mx__row > :first-child {
  border-radius: var(--vt-radius-sm) 0 0 var(--vt-radius-sm);
}
.mx__row > :last-child {
  border-radius: 0 var(--vt-radius-sm) var(--vt-radius-sm) 0;
}
/* The Inbox is locked on: a quiet grey check, not a disabled-looking accent one. */
.mx__cell.is-locked :deep(.vt-check.is-disabled) {
  opacity: 1;
  cursor: default;
}
.mx__cell.is-locked :deep(.vt-check__input:checked + .vt-check__box) {
  border-color: transparent;
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
}
.mx__cell :deep(.vt-check) {
  justify-content: center;
}
/* The (invisible) input lies over its box, so a pointer on the box hits the input itself — for an
   assistive or test tool too; the shared component leaves it 1 px wide under the box. */
.mx__cell :deep(.vt-check__input) {
  z-index: 1;
  inset: 0;
  width: 100%;
  height: 100%;
  margin: 0;
  pointer-events: auto;
  cursor: pointer;
}
.mx__cell :deep(.vt-check.is-disabled .vt-check__input) {
  cursor: default;
}
@media (max-width: 767.98px) {
  .mx th,
  .mx td {
    padding: var(--vt-space-2);
  }
  .mx__col,
  .mx__cell {
    width: var(--vt-space-12);
  }
  .mx__head :deep(svg) {
    display: none;
  }
}
</style>
