<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { VtCheckbox, VtIcon, VtInput, VtSelect, VtTextarea, VtToggle, useToast } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import { requestJson } from '@/http'
import { addDaysIso, todayIn } from '@/project/dates'
import type { ShellProps, WorkspaceItem } from '@/shell'
import { settingsApi, type OutOfOfficeInput, type OutOfOfficeSetting } from '../api'
import { awayDay, awayWarning } from '../away'

/**
 * Settings · Out of office (M6.1, Figma 135:16380): on / off, first and last day (calendar days in my
 * time zone, over by itself), a message, who covers (someone of this workspace), and while away: no
 * digest, notifications to the Inbox only. Every change saves at once and jumps back if refused.
 * The preview shows the warning teammates get when they assign or @mention me.
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale } = useI18n()
const page = usePage()
const { toast } = useToast()
const lang = computed(() => (locale.value === PSEUDO_LOCALE ? 'en' : locale.value))
const me = computed(() => (page.props.shell as ShellProps | null)?.user ?? null)
const timezone = computed(() => (page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone)

const loaded = ref(false)
const saved = ref<OutOfOfficeSetting | null>(null)
const on = ref(false)
const form = reactive<OutOfOfficeInput>({ starts_on: '', ends_on: '', message: null, delegate_sub: null, pause_digest: true, inbox_only: true })
const people = ref<{ sub: string; name: string }[]>([])

function fill(s: OutOfOfficeSetting | null) {
  saved.value = s
  on.value = s !== null
  const today = todayIn(timezone.value)
  Object.assign(form, s
    ? { starts_on: s.starts_on, ends_on: s.ends_on, message: s.message, delegate_sub: s.delegate?.sub ?? null, pause_digest: s.pause_digest, inbox_only: s.inbox_only }
    : { starts_on: today, ends_on: addDaysIso(today, 6), message: null, delegate_sub: null, pause_digest: true, inbox_only: true })
}

onMounted(async () => {
  try {
    fill((await settingsApi.outOfOffice()).data)
    loaded.value = true
  } catch {
    toast({ variant: 'error', title: t('settings.ooo.loadFailed') })
  }
  try {
    const members = (await requestJson<{ data: { sub: string; name: string; role: string }[] }>('GET', `/api/v1/w/${props.workspace.slug}/members`)).data
    people.value = members.filter((m) => m.sub !== me.value?.sub && m.role !== 'guest')
  } catch {
    people.value = [] // no one to choose: the field stays empty, the rest works
  }
})

const invalid = computed(() => form.starts_on === '' || form.ends_on === '' || form.ends_on < form.starts_on)
let timer: ReturnType<typeof setTimeout> | undefined
onBeforeUnmount(() => clearTimeout(timer))

async function persist(): Promise<void> {
  if (!on.value || invalid.value) return
  const before = saved.value
  try {
    saved.value = (await settingsApi.saveOutOfOffice({ ...form, message: form.message?.trim() ? form.message.trim() : null })).data
  } catch {
    fill(before)
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
function changed() {
  clearTimeout(timer)
  timer = setTimeout(() => void persist(), 400)
}

async function toggle(value: boolean) {
  on.value = value
  if (value) return persist()
  const before = saved.value
  try {
    await settingsApi.clearOutOfOffice()
    fill(null)
  } catch {
    fill(before)
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

const summary = computed(() => (invalid.value ? '' : t('settings.ooo.summary', { from: awayDay(form.starts_on, lang.value), until: awayDay(form.ends_on, lang.value), back: awayDay(addDaysIso(form.ends_on, 1), lang.value) })))
const delegateName = computed(() => people.value.find((p) => p.sub === form.delegate_sub)?.name ?? saved.value?.delegate?.name ?? null)
const preview = computed(() =>
  invalid.value
    ? ''
    : awayWarning(t, lang.value, me.value?.name ?? '', { until: form.ends_on, message: form.message, delegate: form.delegate_sub && delegateName.value ? { sub: form.delegate_sub, name: delegateName.value } : null }),
)
const delegateOptions = computed(() => [{ value: '', label: t('settings.ooo.nobody') }, ...people.value.map((p) => ({ value: p.sub, label: p.name }))])
</script>

<template>
  <div class="oo" data-testid="settings-ooo">
    <p v-if="!loaded" class="oo__hint">{{ t('project.loading') }}</p>
    <template v-else>
      <div class="oo__switch">
        <div>
          <p class="oo__label">{{ t('settings.ooo.toggle') }}</p>
          <p v-if="on && summary" class="oo__hint">{{ summary }}</p>
        </div>
        <VtToggle data-testid="ooo-toggle" :model-value="on" :label="t('settings.ooo.toggle')" @update:model-value="toggle" />
      </div>

      <template v-if="on">
        <div class="oo__grid">
          <label class="oo__field">
            <span class="oo__label">{{ t('settings.ooo.from') }}</span>
            <VtInput v-model="form.starts_on" type="date" icon="calendar" :invalid="invalid" data-testid="ooo-from" @update:model-value="changed" />
          </label>
          <label class="oo__field">
            <span class="oo__label">{{ t('settings.ooo.until') }}</span>
            <VtInput v-model="form.ends_on" type="date" icon="calendar" :invalid="invalid" data-testid="ooo-until" @update:model-value="changed" />
            <span v-if="invalid" class="oo__error" role="alert">{{ t('settings.ooo.invalidDates') }}</span>
          </label>
        </div>
        <label class="oo__field">
          <span class="oo__label">{{ t('settings.ooo.message') }}</span>
          <VtTextarea :model-value="form.message ?? ''" :rows="2" @update:model-value="(v: string) => { form.message = v; changed() }" />
          <span class="oo__hint">{{ t('settings.ooo.messageHint') }}</span>
        </label>
        <label class="oo__field">
          <span class="oo__label">{{ t('settings.ooo.delegate') }}</span>
          <VtSelect :model-value="form.delegate_sub ?? ''" :options="delegateOptions" @update:model-value="(v) => { form.delegate_sub = v === '' ? null : String(v); changed() }" />
        </label>
        <div class="oo__checks">
          <VtCheckbox v-model="form.pause_digest" @update:model-value="changed">{{ t('settings.ooo.pauseDigest') }}</VtCheckbox>
          <VtCheckbox v-model="form.inbox_only" @update:model-value="changed">{{ t('settings.ooo.inboxOnly') }}</VtCheckbox>
        </div>
        <div v-if="preview" class="oo__preview" data-testid="ooo-preview">
          <p class="oo__preview-head">{{ t('settings.ooo.preview') }}</p>
          <p class="oo__preview-text"><VtIcon name="calendar" :size="14" />{{ preview }}</p>
        </div>
      </template>
    </template>
  </div>
</template>

<style scoped>
.oo {
  display: grid;
  align-content: start;
  gap: var(--vt-space-4);
}
.oo__switch {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-4);
  padding: var(--vt-space-3) var(--vt-space-4);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-2);
}
.oo__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-14) * 4)), 1fr));
  gap: var(--vt-space-4);
}
.oo__field {
  display: grid;
  align-content: start;
  gap: var(--vt-space-2);
  min-width: 0;
}
.oo__label {
  margin: 0;
  font: var(--vt-type-body-s-medium);
}
.oo__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.oo__error {
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.oo__checks {
  display: grid;
  gap: var(--vt-space-2);
}
.oo__preview {
  display: grid;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3) var(--vt-space-4);
  border: 1px solid var(--vt-status-warning);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-status-warning-soft);
}
.oo__preview-head {
  margin: 0;
  color: var(--vt-status-warning);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.oo__preview-text {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  font: var(--vt-type-body-s);
}
</style>
