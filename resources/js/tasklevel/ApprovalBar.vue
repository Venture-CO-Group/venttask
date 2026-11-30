<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { VtAvatar, VtButton, VtIcon } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { Decision } from './kinds'

/**
 * Figma 138:18792 (dev note 1): the assignee of an approval decides — Approve · Request changes ·
 * Reject. Each opens a one-line optional comment, then posts the decision (an activity line and an
 * Inbox line for the requester). Approve also completes the task.
 */
const props = defineProps<{ requester: string | null; due: string | null; busy?: boolean }>()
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
  <section class="ab" :aria-label="t('tasklevel.approval.barLabel')" data-testid="approval-bar">
    <p class="ab__ask">
      <VtAvatar v-if="props.requester" :name="props.requester" size="sm" :alt="props.requester" />
      <span>{{ props.due ? t('tasklevel.approval.askedYouDue', { name: props.requester ?? t('realtime.someone'), date: props.due }) : t('tasklevel.approval.askedYou', { name: props.requester ?? t('realtime.someone') }) }}</span>
    </p>
    <div v-if="!choosing" class="ab__buttons">
      <VtButton :disabled="busy" data-testid="approval-approve" @click="choose('approved')"><VtIcon name="check" :size="20" />{{ t('tasklevel.approval.approve') }}</VtButton>
      <VtButton variant="secondary" :disabled="busy" data-testid="approval-changes" @click="choose('changes_requested')"><VtIcon name="edit" :size="20" />{{ t('tasklevel.approval.requestChanges') }}</VtButton>
      <VtButton variant="ghost" :disabled="busy" data-testid="approval-reject" @click="choose('rejected')"><VtIcon name="x" :size="20" />{{ t('tasklevel.approval.reject') }}</VtButton>
    </div>
    <form v-else class="ab__comment" @submit.prevent="post">
      <input
        ref="input"
        v-model="comment"
        class="ab__input"
        maxlength="500"
        data-testid="approval-comment"
        :placeholder="t('tasklevel.approval.commentPlaceholder')"
        :aria-label="t('tasklevel.approval.commentLabel')"
        @keydown.esc.stop.prevent="choosing = null"
      />
      <VtButton type="submit" :disabled="busy" data-testid="approval-post">{{ t(`tasklevel.approval.post.${choosing}`) }}</VtButton>
      <VtButton variant="ghost" @click="choosing = null">{{ t('actions.cancel') }}</VtButton>
    </form>
    <p class="ab__note">{{ t('tasklevel.approval.note', { name: props.requester ?? t('realtime.someone') }) }}</p>
  </section>
</template>

<style scoped>
.ab {
  display: grid;
  gap: var(--vt-space-3);
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-status-info);
  border-radius: calc(var(--vt-radius-md) + var(--vt-space-1) / 2);
  background: var(--vt-status-info-soft);
}
.ab__ask {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.ab__buttons,
.ab__comment {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.ab__input {
  flex: 1;
  min-width: calc(var(--vt-space-14) * 3);
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.ab__input:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.ab__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
