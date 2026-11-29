<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { VtButton, VtInput } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { placeNear, type Box } from './floating'
import { safeHref } from './types'

/**
 * The inline link popover of the editor (M6.0 B4, Figma 134:15151) — never window.prompt. Anchored
 * above the selection (flips below), teleported to body so no panel clips it. Prefilled with the link
 * being edited; only http(s) and mailto are allowed (the server keeps the same allowlist). Enter or
 * Apply sets it, Remove link unwraps the text, Esc / a click outside closes without a change.
 */
const props = defineProps<{ href: string; anchor: Box }>()
const emit = defineEmits<{ apply: [href: string]; remove: []; close: [] }>()
const { t } = useI18n()

const value = ref(props.href)
const editing = props.href !== ''
const valid = computed(() => safeHref(value.value.trim()) !== null)
const invalid = computed(() => value.value.trim() !== '' && !valid.value)

const panel = ref<HTMLElement>()
const input = ref<InstanceType<typeof VtInput>>()
const position = ref({ top: props.anchor.top, left: props.anchor.left })

function apply() {
  if (valid.value) emit('apply', value.value.trim())
}
function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    emit('close')
  } else if (event.key === 'Enter') {
    event.preventDefault()
    apply()
  }
}
const onOutside = (event: Event) => {
  if (!panel.value?.contains(event.target as Node)) emit('close')
}

onMounted(async () => {
  await nextTick()
  const box = panel.value?.getBoundingClientRect()
  position.value = placeNear(props.anchor, { width: box?.width ?? 0, height: box?.height ?? 0 }, { width: window.innerWidth, height: window.innerHeight })
  input.value?.focus()
  document.addEventListener('pointerdown', onOutside, true)
})
onBeforeUnmount(() => document.removeEventListener('pointerdown', onOutside, true))
</script>

<template>
  <Teleport to="body">
    <div
      ref="panel"
      class="link-pop"
      role="dialog"
      :aria-label="t('collab.editor.link')"
      data-testid="link-popover"
      :style="{ top: `${position.top}px`, left: `${position.left}px` }"
      @keydown="onKeydown"
    >
      <VtInput ref="input" v-model="value" type="url" size="sm" icon="link" :placeholder="t('collab.editor.linkPlaceholder')" :invalid="invalid" :aria-label="t('collab.editor.linkUrl')" />
      <p v-if="invalid" class="link-pop__error" role="alert">{{ t('collab.editor.linkInvalid') }}</p>
      <div class="link-pop__bar">
        <span class="link-pop__hint" aria-hidden="true">{{ t('collab.editor.linkHint') }}</span>
        <VtButton v-if="editing" variant="ghost" size="sm" icon="trash" data-testid="link-remove" @click="emit('remove')">{{ t('collab.editor.linkRemove') }}</VtButton>
        <VtButton size="sm" data-testid="link-apply" :disabled="!valid" @click="apply">{{ t('collab.editor.linkApply') }}</VtButton>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.link-pop {
  position: fixed;
  z-index: calc(var(--vt-z-modal) + 1);
  display: grid;
  gap: var(--vt-space-2);
  box-sizing: border-box;
  width: min(calc(var(--vt-space-14) * 6.5), calc(100vw - 2 * var(--vt-space-2)));
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
  box-shadow: var(--vt-elevation-popover);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m);
}
.link-pop__error {
  margin: 0;
  color: var(--vt-status-danger);
  font: var(--vt-type-caption);
}
.link-pop__bar {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}
.link-pop__hint {
  flex: 1;
  min-width: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
