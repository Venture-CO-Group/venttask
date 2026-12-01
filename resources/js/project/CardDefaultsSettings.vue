<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtButton, VtIcon, VtToggle, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { fieldsApi, projectExtrasOf, type CustomField } from '@/fields/api'
import { projectApi } from './api'
import { CARD_SWITCHES, type CardAppearance, type CardSwitch, type ViewPreferences } from './types'
import { cardOf, resolveCard, sameCard } from './lanes'

/**
 * M6.10 (Figma 154:25786 + dev note 1): the project's card appearance default, in Project settings →
 * General (project admins). Everyone's board starts from it; a person who chose their own layout
 * (the board's Card popover) sees that here, with "Reset to project default".
 */
const props = defineProps<{ slug: string; projectId: string; defaults: CardAppearance | null | undefined }>()
const emit = defineEmits<{ save: [card: CardAppearance] }>()
const { t } = useI18n()
const { toast } = useToast()
const MAX_FIELDS = 4

const fields = ref<CustomField[]>([])
const prefs = ref<ViewPreferences | null>(null)
const resetting = ref(false)

onMounted(async () => {
  try {
    const [extras, mine] = await Promise.all([fieldsApi(props.slug).projectExtras(props.projectId), projectApi(props.slug).preferences(props.projectId)])
    fields.value = projectExtrasOf(extras.data).fields
    prefs.value = mine.data
  } catch {
    // The switches still work from the built-in default; only the custom fields and the own-layout note need these.
  }
})

const card = computed(() => resolveCard(null, props.defaults, fields.value))
const mine = computed(() => (prefs.value?.card ? resolveCard(prefs.value.card, props.defaults, fields.value) : null))
const ownLayout = computed(() => mine.value !== null && !sameCard(mine.value, card.value))
const full = computed(() => card.value.fields.length >= MAX_FIELDS)

function flip(key: CardSwitch, on: boolean) {
  emit('save', cardOf({ ...card.value, [key]: on }))
}
function flipField(id: string, on: boolean) {
  const chosen = on ? [...card.value.fields, id].slice(0, MAX_FIELDS) : card.value.fields.filter((f) => f !== id)
  emit('save', cardOf({ ...card.value, fields: chosen }))
}
async function resetMine() {
  if (!prefs.value) return
  const before = prefs.value
  resetting.value = true
  prefs.value = { ...before, card: null }
  try {
    prefs.value = (await projectApi(props.slug).savePreferences(props.projectId, { ...before, card: null })).data
  } catch {
    prefs.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  } finally {
    resetting.value = false
  }
}
</script>

<template>
  <div class="cd" data-testid="card-defaults">
    <p class="cd__overline">{{ t('card.defaultsTitle') }}</p>
    <p class="cd__hint">{{ t('card.defaultsHint') }}</p>
    <div v-for="key in CARD_SWITCHES" :key="key" class="cd__row" :data-switch="key">
      <span aria-hidden="true">{{ t(`card.switch.${key}`) }}</span>
      <VtToggle :model-value="card[key]" :label="t(`card.switch.${key}`)" @update:model-value="(v: boolean) => flip(key, v)" />
    </div>
    <div v-for="field in fields" :key="field.id" class="cd__row" :data-field="field.id">
      <span aria-hidden="true">{{ t('card.field', { field: field.name }) }}</span>
      <VtToggle
        :model-value="card.fields.includes(field.id)"
        :disabled="full && !card.fields.includes(field.id)"
        :label="t('card.field', { field: field.name })"
        @update:model-value="(v: boolean) => flipField(field.id, v)"
      />
    </div>
    <div v-if="ownLayout" class="cd__own" data-testid="card-own-layout">
      <VtIcon name="eye" :size="14" />
      <span class="cd__own-text">{{ t('card.ownLayout') }}</span>
      <VtButton variant="ghost" size="sm" icon="refresh" :disabled="resetting" data-testid="card-defaults-reset" @click="resetMine">{{ t('card.reset') }}</VtButton>
    </div>
  </div>
</template>

<style scoped>
.cd {
  display: grid;
  gap: var(--vt-space-3);
}
.cd__overline {
  margin: 0;
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
  color: var(--vt-text-secondary);
}
.cd__hint {
  margin: 0;
  font: var(--vt-type-caption);
  color: var(--vt-text-secondary);
}
.cd__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
  font: var(--vt-type-body-s);
  color: var(--vt-text-primary);
}
.cd__own {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cd__own-text {
  flex: 1;
}
</style>
