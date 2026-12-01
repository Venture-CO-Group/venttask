<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtButton } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import ApprovalOutcome from './ApprovalOutcome.vue'
import DecisionButtons from './DecisionButtons.vue'
import { undoFor } from './approvalUndo'
import { useInlineApproval, type ApprovalTask } from './inlineApproval'
import type { Decision } from './kinds'

/**
 * The Inbox item of an approval asked of me (Figma 153:25744; dev note 1 of 153:25985): "Anna asked
 * you to approve “…”", the request note quoted, Approve · Request changes · Reject · Open — the same
 * endpoint and optional comment as the panel. After the decision: the result and Undo (60 s).
 */
const props = defineProps<{
  task: ApprovalTask & { note?: string | null }
  slug: string
  actor: string
  me: string
  locale: string
  timeZone?: string
  /** The time of the line ("2 h", "14:02"), already worded by the Inbox. */
  when: string
  createdAt: string
}>()
const emit = defineEmits<{ open: []; changed: [] }>()
const { t } = useI18n()
const ready = ref(false)
onMounted(() => loadNamespace('approvals').catch(() => undefined).then(() => (ready.value = true)))
const busy = ref(false)
const actions = useInlineApproval(() => props.me, () => emit('changed'))
const status = computed(() => props.task.approval_status ?? 'pending')

async function run(work: () => Promise<void>) {
  busy.value = true
  try {
    await work()
  } finally {
    busy.value = false
  }
}
const decide = (decision: Decision, comment: string) => run(() => actions.decide(props.slug, props.task, decision, comment))
</script>

<template>
  <div v-if="ready" class="ia" data-testid="inbox-approval">
    <button type="button" class="ia__main" @click="emit('open')">
      <span class="ia__text">{{ t('approvals.inboxAsked', { name: actor || t('realtime.someone'), title: task.title }) }}</span>
      <time class="ia__time" :datetime="createdAt">{{ when }}</time>
    </button>
    <p v-if="task.note" class="ia__note">{{ t('approvals.quote', { text: task.note }) }}</p>
    <DecisionButtons v-if="status === 'pending'" :title="task.title" :busy="busy" @decide="decide">
      <VtButton size="sm" variant="ghost" icon="link" data-testid="approval-open" @click="emit('open')">{{ t('approvals.open') }}</VtButton>
    </DecisionButtons>
    <ApprovalOutcome
      v-else
      :task="task"
      :me="me"
      :decider="null"
      :locale="locale"
      :time-zone="timeZone"
      :can-undo="task.approval_decided_by === me && !!undoFor(task.id)"
      :busy="busy"
      @undo="run(() => actions.takeBack(task))"
    />
  </div>
</template>

<style scoped>
.ia {
  display: grid;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-width: 0;
}
.ia__main {
  all: unset;
  display: flex;
  align-items: baseline;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-width: 0;
  cursor: pointer;
}
.ia__main:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.ia__text {
  flex: 1;
  min-width: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.ia__time {
  flex: none;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ia__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  overflow-wrap: anywhere;
}
</style>
