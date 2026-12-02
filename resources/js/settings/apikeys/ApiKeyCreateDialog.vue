<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtChip, VtDatePicker, VtField, VtIcon, VtInput, VtModal, VtSelect, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { useFormat } from '@/composables/useFormat'
import { HttpError } from '@/http'
import { apiKeysApi, type ApiKeyScope, type CreatedKey } from './api'
import { DEFAULT_EXPIRY_DAYS, EXPIRY_PRESETS, expiresAt, localDay, maxCustomDay, minCustomDay } from './expiry'

/**
 * Create API key (Figma 167:26622 · 173:27374, validation 173:27426; dev note 2): a name (1–60, inline
 * error), access Read only / Read & write, an expiry of 30 / 90 (default) / 180 / 365 days or a custom
 * day within 365 (inline error otherwise). The POST carries an Idempotency-Key; a failure leaves the
 * dialog open with a danger toast and Retry (nothing was saved). The secret goes straight to the reveal.
 */
const props = defineProps<{ open: boolean; slug: string }>()
const emit = defineEmits<{ 'update:open': [value: boolean]; created: [key: CreatedKey] }>()
const { t } = useI18n()
const fmt = useFormat()
const { toast } = useToast()
const api = apiKeysApi(props.slug)

const name = ref('')
const scope = ref<ApiKeyScope>('write')
const choice = ref<number | 'custom'>(DEFAULT_EXPIRY_DAYS)
const customDay = ref<string | null>(null)
const touched = ref(false)
const busy = ref(false)
const serverErrors = ref<{ name?: boolean; expires?: boolean }>({})

watch(
  () => props.open,
  (open) => {
    if (!open) return
    name.value = ''
    scope.value = 'write'
    choice.value = DEFAULT_EXPIRY_DAYS
    customDay.value = null
    touched.value = false
    serverErrors.value = {}
  },
)

const now = () => new Date()
const nameError = computed(() => (touched.value && (name.value.trim().length < 1 || name.value.trim().length > 60)) || serverErrors.value.name === true)
const expiry = computed(() => expiresAt(choice.value, customDay.value, now()))
const expiresError = computed(() => (choice.value === 'custom' && touched.value && expiry.value === null) || serverErrors.value.expires === true)
const valid = computed(() => name.value.trim().length >= 1 && name.value.trim().length <= 60 && expiry.value !== null)

const options = computed(() => [
  ...EXPIRY_PRESETS.map((days) => ({
    value: days,
    label: t('apikeys.dialog.days', { count: days, date: fmt.value.date(new Date(Date.now() + days * 86_400_000)) }),
  })),
  { value: 'custom', label: t('apikeys.dialog.custom') },
])

function chooseExpiry(value: string | number): void {
  choice.value = value === 'custom' ? 'custom' : Number(value)
  if (choice.value === 'custom' && !customDay.value) customDay.value = localDay(new Date(Date.now() + DEFAULT_EXPIRY_DAYS * 86_400_000))
}

function close(): void {
  if (!busy.value) emit('update:open', false)
}

async function submit(): Promise<void> {
  touched.value = true
  serverErrors.value = {}
  if (!valid.value || busy.value) return
  busy.value = true
  try {
    const created = await api.create({ name: name.value.trim(), scope: scope.value, expires_at: expiry.value })
    emit('created', created)
    emit('update:open', false)
  } catch (error) {
    if (error instanceof HttpError && error.status === 422) {
      const errors = (error.body?.errors ?? {}) as Record<string, unknown>
      serverErrors.value = { name: 'name' in errors, expires: 'expires_at' in errors }
    } else if (error instanceof HttpError && error.status === 402) {
      toast({ variant: 'error', title: t('apikeys.createFailed.title'), description: t('apikeys.notEntitled') })
    } else {
      toast({
        variant: 'error',
        title: t('apikeys.createFailed.title'),
        description: t('apikeys.createFailed.body'),
        action: { label: t('actions.retry'), onAction: () => void submit() },
      })
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <VtModal :open="open" :title="t('apikeys.dialog.title')" :close-label="t('apikeys.dialog.close')" @update:open="(v: boolean) => !v && close()">
    <form class="kc" novalidate data-testid="api-key-create" @submit.prevent="submit">
      <VtField :label="t('apikeys.dialog.name')" :error="nameError ? t('apikeys.dialog.nameError') : undefined" required>
        <VtInput
          v-model="name"
          :maxlength="60"
          :placeholder="t('apikeys.dialog.namePlaceholder')"
          autocomplete="off"
          autofocus
          data-testid="api-key-name"
          @blur="touched = name.length > 0 || touched"
        />
      </VtField>

      <div class="kc__group" role="radiogroup" :aria-label="t('apikeys.dialog.access')">
        <span class="kc__label">{{ t('apikeys.dialog.access') }}</span>
        <div class="kc__chips">
          <VtChip :selected="scope === 'read'" role="radio" :aria-checked="scope === 'read'" data-testid="api-key-scope-read" @update:selected="scope = 'read'">{{ t('apikeys.dialog.readOnly') }}</VtChip>
          <VtChip :selected="scope === 'write'" role="radio" :aria-checked="scope === 'write'" data-testid="api-key-scope-write" @update:selected="scope = 'write'">{{ t('apikeys.dialog.readWrite') }}</VtChip>
        </div>
        <p class="kc__hint">{{ t('apikeys.dialog.accessHint') }}</p>
      </div>

      <VtField :label="t('apikeys.dialog.expires')" :hint="expiresError ? undefined : t('apikeys.dialog.expiresHint')" :error="expiresError ? t('apikeys.dialog.expiresError') : undefined">
        <VtSelect :model-value="choice" :options="options" icon="calendar" data-testid="api-key-expiry" @update:model-value="chooseExpiry" />
      </VtField>
      <div v-if="choice === 'custom'" class="kc__picker" :aria-label="t('apikeys.dialog.customDay')" role="group" data-testid="api-key-custom-day">
        <VtDatePicker
          :model-value="customDay"
          :today="localDay(new Date())"
          :locale="fmt.locale"
          :first-day-of-week="fmt.weekStart"
          :min="minCustomDay(new Date())"
          :max="maxCustomDay(new Date())"
          @update:model-value="(v: string | null) => (customDay = v)"
        />
      </div>
      <p v-if="nameError || expiresError" class="kc__sr" role="alert">
        <VtIcon name="alert" :size="12" />{{ nameError ? t('apikeys.dialog.nameError') : t('apikeys.dialog.expiresError') }}
      </p>
    </form>
    <template #footer>
      <VtButton variant="ghost" :disabled="busy" @click="close">{{ t('apikeys.dialog.cancel') }}</VtButton>
      <VtButton icon="key" :loading="busy" :disabled="touched && !valid" data-testid="api-key-submit" @click="submit">{{ t('apikeys.dialog.submit') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.kc {
  display: grid;
  gap: var(--vt-space-3);
}
.kc__group {
  display: grid;
  gap: var(--vt-space-2);
}
.kc__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.kc__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.kc__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.kc__picker {
  justify-self: start;
}
/* The inline error is spoken once (the fields show it visually). */
.kc__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
