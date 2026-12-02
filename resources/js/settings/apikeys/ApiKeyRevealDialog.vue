<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { VtButton, VtIcon, VtModal } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'

/**
 * Your new API key (Figma 167:26622 · 173:27475, dev note 3): the full key, exactly once — it lives only
 * in this dialog's memory and is dropped when it closes (never stored, never in a prop or a log). A
 * warning box, Copy flips to “Copied”, the usage example with the Bearer header (the key masked), Done.
 * Closing without having copied asks first: “You won’t see this key again — close anyway?”.
 */
const props = defineProps<{ token: string | null; slug: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()

const copied = ref(false)
const copyFailed = ref(false)
const confirming = ref(false)
watch(
  () => props.token,
  () => {
    copied.value = false
    copyFailed.value = false
    confirming.value = false
  },
)

const origin = typeof window === 'undefined' ? '' : window.location.origin
const usage = computed(() => `curl -H "Authorization: Bearer vtk_…" ${origin}/api/v1/w/${props.slug}/projects`)

async function copy(): Promise<void> {
  try {
    if (!props.token) throw new Error('no key')
    await navigator.clipboard.writeText(props.token)
    copied.value = true
    copyFailed.value = false
  } catch {
    copyFailed.value = true
  }
}

function requestClose(): void {
  if (copied.value || confirming.value) {
    emit('close')
    return
  }
  confirming.value = true
}
</script>

<template>
  <VtModal
    :open="token !== null"
    :title="confirming ? t('apikeys.reveal.confirmTitle') : t('apikeys.reveal.title')"
    :close-label="t('apikeys.dialog.close')"
    @update:open="(v: boolean) => !v && requestClose()"
  >
    <div v-if="confirming" class="kr" data-testid="api-key-close-confirm">
      <p class="kr__body">{{ t('apikeys.reveal.confirmBody') }}</p>
    </div>
    <div v-else class="kr" data-testid="api-key-reveal">
      <div class="kr__warning" role="note">
        <p class="kr__warning-title"><VtIcon name="alert" :size="14" />{{ t('apikeys.reveal.warning') }}</p>
        <p class="kr__body">{{ t('apikeys.reveal.warningBody') }}</p>
      </div>
      <div class="kr__row">
        <output class="kr__secret" :aria-label="t('apikeys.reveal.secret')" data-testid="api-key-secret">{{ token }}</output>
        <VtButton variant="secondary" size="sm" :icon="copied ? 'check' : 'copy'" data-testid="api-key-copy" @click="copy">
          {{ copied ? t('apikeys.reveal.copied') : t('apikeys.reveal.copy') }}
        </VtButton>
      </div>
      <p v-if="copyFailed" class="kr__error" role="alert"><VtIcon name="alert" :size="12" />{{ t('apikeys.reveal.copyFailed') }}</p>
      <p class="kr__label">{{ t('apikeys.reveal.usage') }}</p>
      <code class="kr__usage" data-testid="api-key-usage">{{ usage }}</code>
    </div>
    <template #footer>
      <template v-if="confirming">
        <VtButton variant="ghost" data-testid="api-key-close-back" @click="confirming = false">{{ t('apikeys.reveal.confirmBack') }}</VtButton>
        <VtButton variant="danger" data-testid="api-key-close-anyway" @click="emit('close')">{{ t('apikeys.reveal.confirmClose') }}</VtButton>
      </template>
      <VtButton v-else data-testid="api-key-done" @click="requestClose">{{ t('apikeys.reveal.done') }}</VtButton>
    </template>
  </VtModal>
</template>

<style scoped>
.kr {
  display: grid;
  gap: var(--vt-space-3);
  min-width: 0;
}
.kr__warning {
  display: grid;
  gap: calc(var(--vt-space-1) * 1.5);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-status-warning-soft);
}
.kr__warning-title {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  margin: 0;
  color: var(--vt-status-warning);
  font: var(--vt-type-body-s-medium);
}
.kr__body,
.kr__label {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.kr__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.kr__secret {
  flex: 1 1 auto;
  min-width: 0;
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-mono-s);
  overflow-wrap: anywhere;
  user-select: all;
}
.kr__error {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.kr__usage {
  display: block;
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
  overflow-wrap: anywhere;
}
</style>
