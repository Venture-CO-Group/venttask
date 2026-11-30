<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtIcon, VtPopover, VtToggle } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { CustomField } from '@/fields/api'
import { CARD_SWITCHES, type CardSwitch } from './types'
import { sameCard, type ResolvedCard } from './lanes'

/**
 * M6.3 N2 (Figma 139:20278 + dev note 2): the board's "Card" popover — which fields show on cards,
 * at most four custom fields. The project admin's choice is everyone's default; each person may
 * override it for themselves (a view preference) and go back to the default.
 */
const props = defineProps<{
  card: ResolvedCard
  projectDefault: ResolvedCard
  fields: CustomField[]
  canSetDefault: boolean
}>()
const emit = defineEmits<{ change: [card: ResolvedCard]; reset: []; setDefault: [card: ResolvedCard] }>()
const { t } = useI18n()
const open = ref(false)
const MAX_FIELDS = 4

const overridden = computed(() => !sameCard(props.card, props.projectDefault))
function flip(key: CardSwitch, on: boolean) {
  emit('change', { ...props.card, [key]: on })
}
function flipField(id: string, on: boolean) {
  const fields = on ? [...props.card.fields, id].slice(0, MAX_FIELDS) : props.card.fields.filter((f) => f !== id)
  emit('change', { ...props.card, fields })
}
const full = computed(() => props.card.fields.length >= MAX_FIELDS)
</script>

<template>
  <VtPopover v-model:open="open" :label="t('card.title')" placement="bottom-end">
    <template #trigger>
      <span class="tool" data-testid="card-appearance"><VtIcon name="layout" :size="16" />{{ t('card.button') }}</span>
    </template>
    <div class="ca">
      <p class="ca__overline">{{ t('card.title') }}</p>
      <div v-for="key in CARD_SWITCHES" :key="key" class="ca__row" :data-switch="key">
        <span class="ca__label" aria-hidden="true">{{ t(`card.switch.${key}`) }}</span>
        <VtToggle :model-value="card[key]" :label="t(`card.switch.${key}`)" @update:model-value="(v: boolean) => flip(key, v)" />
      </div>
      <div v-for="field in fields" :key="field.id" class="ca__row" :data-field="field.id">
        <span class="ca__label" aria-hidden="true">{{ t('card.field', { field: field.name }) }}</span>
        <VtToggle
          :model-value="card.fields.includes(field.id)"
          :disabled="full && !card.fields.includes(field.id)"
          :label="t('card.field', { field: field.name })"
          @update:model-value="(v: boolean) => flipField(field.id, v)"
        />
      </div>
      <p v-if="fields.length > MAX_FIELDS" class="ca__hint">{{ t('card.maxFields', { count: MAX_FIELDS }) }}</p>
      <p class="ca__foot"><VtIcon name="eye" :size="14" />{{ overridden ? t('card.overridden') : t('card.fromDefault') }}</p>
      <div v-if="overridden || canSetDefault" class="ca__actions">
        <button v-if="overridden" type="button" class="ca__link" data-testid="card-reset" @click="emit('reset')">{{ t('card.reset') }}</button>
        <button v-if="canSetDefault && overridden" type="button" class="ca__link" data-testid="card-set-default" @click="emit('setDefault', card)">{{ t('card.setDefault') }}</button>
      </div>
    </div>
  </VtPopover>
</template>

<style scoped>
.tool {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  height: var(--vt-space-8);
  padding: 0 var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.tool:hover {
  background: var(--vt-surface-hover);
}
.ca {
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  width: calc(var(--vt-space-14) * 4.4);
  max-width: calc(100vw - var(--vt-space-8));
  max-height: 70vh;
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  overflow: auto;
}
.ca__overline {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}
.ca__row {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
}
.ca__label {
  flex: 1;
  min-width: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.ca__hint,
.ca__foot {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) + var(--vt-space-1) / 2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ca__foot {
  padding-top: var(--vt-space-2);
}
.ca__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
}
.ca__link {
  all: unset;
  color: var(--vt-accent-hover);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.ca__link:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
</style>
