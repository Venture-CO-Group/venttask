<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtChip, VtIcon, VtInput, VtModal } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { NAME_MAX } from './savedViews'

/**
 * M7.3 (Figma 168:26710, 168:26754; dev note 2): "Save as view". A name of 1–60 characters (live
 * counter, inline error once touched), who can see it — Only me / Everyone in this project (a
 * non-editor: disabled with the lock note) — and what the view saves.
 */
const props = defineProps<{ open: boolean; initialName: string; canShare: boolean; personalOnly?: boolean; summary: string; busy?: boolean }>()
const emit = defineEmits<{ close: []; save: [name: string, shared: boolean] }>()
const { t } = useI18n()

const name = ref('')
const shared = ref(false)
const touched = ref(false)
watch(() => props.open, (now) => {
  if (!now) return
  name.value = props.initialName
  shared.value = false
  touched.value = false
}, { immediate: true })

const length = computed(() => [...name.value.trim()].length)
const valid = computed(() => length.value >= 1 && length.value <= NAME_MAX)
const sharingAllowed = computed(() => props.canShare && !props.personalOnly)

function submit() {
  touched.value = true
  if (!valid.value || props.busy) return
  emit('save', name.value.trim(), shared.value && sharingAllowed.value)
}
</script>

<template>
  <VtModal :open="open" :title="t('savedViews.save.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <form class="svd" data-testid="save-view-dialog" novalidate @submit.prevent="submit">
      <label class="svd__label" for="save-view-name">{{ t('savedViews.save.name') }}</label>
      <VtInput
        id="save-view-name"
        v-model="name"
        :invalid="touched && !valid"
        maxlength="80"
        autofocus
        aria-describedby="save-view-count"
        data-testid="save-view-name"
        @blur="touched = true"
      />
      <p v-if="touched && !valid" class="svd__error" role="alert" data-testid="save-view-error"><VtIcon name="alert" :size="12" />{{ t('savedViews.save.nameError') }}</p>
      <p v-else id="save-view-count" class="svd__count" :class="{ 'is-over': length > NAME_MAX }" aria-live="polite">{{ t('savedViews.save.counter', { count: length, max: NAME_MAX }) }}</p>

      <fieldset class="svd__who">
        <legend class="svd__label">{{ t('savedViews.save.who') }}</legend>
        <div class="svd__chips">
          <VtChip :selected="!shared" data-testid="save-view-personal" @update:selected="() => (shared = false)">{{ t('savedViews.save.onlyMe') }}</VtChip>
          <VtChip :selected="shared" :disabled="!sharingAllowed" data-testid="save-view-shared" @update:selected="() => sharingAllowed && (shared = true)">{{ t('savedViews.save.everyone') }}</VtChip>
        </div>
      </fieldset>
      <p v-if="!canShare" class="svd__lock" data-testid="save-view-lock"><VtIcon name="lock" :size="12" />{{ t('savedViews.save.lock') }}</p>

      <div class="svd__summary">
        <p class="svd__label">{{ t('savedViews.save.saves') }}</p>
        <p class="svd__saves" data-testid="save-view-summary">{{ summary }}</p>
      </div>
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
      <VtButton icon="check" :disabled="!valid || busy" data-testid="save-view-submit" @click="submit">{{ t('savedViews.save.submit') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.svd {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}
.svd__label {
  margin: 0;
  padding: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.svd__count {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.svd__count.is-over,
.svd__error {
  color: var(--vt-status-danger);
}
.svd__error,
.svd__lock {
  display: flex;
  align-items: flex-start;
  gap: calc(var(--vt-space-1) * 1.5);
  margin: 0;
  font: var(--vt-type-caption);
}
.svd__error :deep(svg),
.svd__lock :deep(svg) {
  flex: none;
  margin-top: calc(var(--vt-space-1) / 2);
}
.svd__lock {
  color: var(--vt-text-secondary);
}
.svd__who {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  border: 0;
}
.svd__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.svd__summary {
  display: flex;
  flex-direction: column;
  gap: calc(var(--vt-space-1) * 1.5);
  padding: var(--vt-space-3);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-surface-2);
}
.svd__saves {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
</style>
