<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { VtButton } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { Decision } from './kinds'

/**
 * Figma 153:25699 / 153:25744: Approve · Changes (Request changes) · Reject, 32 px. Each choice
 * opens the same one-line optional comment as the panel bar (138:18792), then posts the decision.
 */
const props = defineProps<{ title: string; busy?: boolean; short?: boolean }>()
const emit = defineEmits<{ decide: [decision: Decision, comment: string] }>()
const { t } = useI18n()
const choosing = ref<Decision | null>(null)
const comment = ref('')
const input = ref<HTMLInputElement>()

async function choose(decision: Decision) {
  choosing.value = decision
  comment.value = ''
  await nextTick()
  input.value?.focus()
}
function post() {
  if (!choosing.value) return
  emit('decide', choosing.value, comment.value.trim())
  choosing.value = null
}
</script>

<template>
  <div v-if="!choosing" class="db" role="group" :aria-label="t('approvals.decideOn', { title: props.title })">
    <VtButton size="sm" icon="check" :disabled="busy" data-testid="approval-approve" @click="choose('approved')">{{ t('approvals.approve') }}</VtButton>
    <VtButton size="sm" variant="secondary" icon="edit" :disabled="busy" data-testid="approval-changes" @click="choose('changes_requested')">{{ t(short ? 'approvals.changes' : 'approvals.requestChanges') }}</VtButton>
    <VtButton size="sm" variant="ghost" icon="x" :disabled="busy" data-testid="approval-reject" @click="choose('rejected')">{{ t('approvals.reject') }}</VtButton>
    <slot />
  </div>
  <form v-else class="db db--comment" @submit.prevent="post">
    <input
      ref="input"
      v-model="comment"
      class="db__input"
      maxlength="500"
      data-testid="approval-comment"
      :placeholder="t('approvals.commentPlaceholder')"
      :aria-label="t('approvals.commentLabel')"
      @keydown.esc.stop.prevent="choosing = null"
    />
    <VtButton size="sm" type="submit" :disabled="busy" data-testid="approval-post">{{ t(`tasklevel.approval.post.${choosing}`) }}</VtButton>
    <VtButton size="sm" variant="ghost" @click="choosing = null">{{ t('approvals.cancel') }}</VtButton>
  </form>
</template>

<style scoped>
.db {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}
.db--comment {
  flex: 1;
  min-width: 0;
}
.db__input {
  flex: 1;
  min-width: calc(var(--vt-space-14) * 3);
  height: var(--vt-space-8);
  box-sizing: border-box;
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.db__input:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
</style>
