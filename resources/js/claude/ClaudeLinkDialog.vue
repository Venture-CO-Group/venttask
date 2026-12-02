<script setup lang="ts">
import { computed, ref } from 'vue'
import { VtButton, VtField, VtIcon, VtInput, VtModal } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { CLAUDE_LABEL_MAX, isClaudeProjectUrl, isPlainLabel } from './api'

/**
 * M7.14 "Link a Claude project" (Figma 167:26650, states Link dialog / Invalid URL + dev note 2): the
 * project's address (only https://claude.ai/project/<uuid>; anything else shows the inline message and
 * keeps "Link project" disabled — the server says 422 the same way), an optional label (≤ 120), the
 * back-link copy and the "only a link" note. A label with invisible or direction-changing characters
 * shows its own message (the server refuses it the same way). Saving is the caller's (optimistic, with
 * a rollback); a server 422 reopens the dialog on the field it named (serverError).
 */
const props = defineProps<{ initialUrl?: string; initialLabel?: string | null; serverError?: 'url' | 'label' | null }>()
const emit = defineEmits<{ submit: [value: { url: string; label: string | null }]; copy: []; close: [] }>()
const { t } = useI18n()

const url = ref(props.initialUrl ?? '')
const label = ref(props.initialLabel ?? '')
const refused = ref(props.serverError === 'url')
const labelRefused = ref(props.serverError === 'label')
const trimmed = computed(() => url.value.trim())
const labelOk = computed(() => isPlainLabel(label.value.trim()))
const valid = computed(() => isClaudeProjectUrl(trimmed.value) && labelOk.value)
const showInvalid = computed(() => refused.value || (trimmed.value !== '' && !isClaudeProjectUrl(trimmed.value)))
const showLabelInvalid = computed(() => labelRefused.value || !labelOk.value)

function submit(): void {
  if (!valid.value) return
  const text = label.value.trim()
  emit('submit', { url: trimmed.value, label: text === '' ? null : text.slice(0, CLAUDE_LABEL_MAX) })
}
</script>

<template>
  <VtModal :open="true" :title="t('claudelink.dialog.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && emit('close')">
    <form class="cld" data-testid="claude-link-dialog" @submit.prevent="submit">
      <VtField :label="t('claudelink.dialog.url')" :error="showInvalid ? t('claudelink.dialog.invalid') : undefined" required>
        <VtInput v-model="url" icon="link" type="url" inputmode="url" autocomplete="off" spellcheck="false" autofocus data-testid="claude-link-url" @update:model-value="refused = false" />
      </VtField>
      <VtField :label="t('claudelink.dialog.label')" :hint="t('claudelink.dialog.labelHint')" :error="showLabelInvalid ? t('claudelink.dialog.labelInvalid') : undefined">
        <VtInput v-model="label" :maxlength="CLAUDE_LABEL_MAX" data-testid="claude-link-label" @update:model-value="labelRefused = false" />
      </VtField>
      <section class="cld__back" :aria-label="t('claudelink.dialog.backlink')">
        <p class="cld__backtitle">{{ t('claudelink.dialog.backlink') }}</p>
        <p class="cld__note">{{ t('claudelink.dialog.backlinkText') }}</p>
        <span><VtButton variant="secondary" size="sm" icon="copy" data-testid="claude-link-copy" @click="emit('copy')">{{ t('claudelink.menu.copy') }}</VtButton></span>
      </section>
      <p class="cld__never"><VtIcon name="lock" :size="12" />{{ t('claudelink.dialog.never') }}</p>
    </form>
    <template #footer>
      <VtButton variant="ghost" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
      <VtButton icon="link" :disabled="!valid" data-testid="claude-link-save" @click="submit">{{ t('claudelink.dialog.submit') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.cld {
  display: grid;
  gap: var(--vt-space-3);
}
.cld__back {
  display: grid;
  justify-items: start;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.cld__backtitle {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cld__note,
.cld__never {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.cld__never {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
}
</style>
