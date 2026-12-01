<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtButton, VtIcon } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import ApprovalBadge from './ApprovalBadge.vue'
import { approvalTone, type ApprovalStatus } from './kinds'

/**
 * Figma 153:25790: an approval after the decision — the result badge, who decided and the reason
 * (or when), Undo while the server's 60 s window lasts (the one who decided), and "Ask again" for the
 * requester after changes or a rejection. With a title it is a whole row (My Day, Inbox); without, a
 * line in the panel. Its words load with it (lang/{locale}/approvals.json).
 */
const props = defineProps<{
  task: { title: string; assignee_sub?: string | null; approval_status?: ApprovalStatus | null; approval_decided_by?: string | null; approval_decided_at?: string | null; approval_comment?: string | null }
  me: string
  /** The decider's name (a sub this view cannot name shows as "Someone"). */
  decider: string | null
  locale: string
  timeZone?: string
  /** Show the head row (lead, title, badge): My Day and the Inbox. */
  titled?: boolean
  canUndo?: boolean
  canAskAgain?: boolean
  busy?: boolean
}>()
const emit = defineEmits<{ undo: []; askAgain: [] }>()
const { t } = useI18n()
const ready = ref(false)
onMounted(() => loadNamespace('approvals').catch(() => undefined).then(() => (ready.value = true)))

const status = computed(() => (props.task.approval_status ?? 'pending') as Exclude<ApprovalStatus, 'pending'>)
const tone = computed(() => approvalTone(status.value))
const line = computed(() => {
  const mine = props.task.approval_decided_by === props.me
  const reason = props.task.approval_comment
  const at = props.task.approval_decided_at
  const date = at ? new Intl.DateTimeFormat(props.locale, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: props.timeZone }).format(new Date(at)) : ''
  return t(`approvals.${mine ? 'mine' : 'other'}.${status.value}.${reason ? 'reason' : 'date'}`, { name: props.decider || t('realtime.someone'), reason: reason ?? '', date })
})
</script>

<template>
  <div v-if="ready" class="ao" :class="{ 'ao--titled': titled }" :data-tone="tone" data-testid="approval-outcome">
    <div v-if="titled" class="ao__head">
      <span class="ao__lead" aria-hidden="true"><VtIcon name="user-check" :size="12" /></span>
      <span class="ao__title"><slot name="title">{{ task.title }}</slot></span>
      <ApprovalBadge :task="task" :me="me" />
    </div>
    <p class="ao__line">{{ line }}</p>
    <div v-if="canUndo || canAskAgain" class="ao__actions">
      <VtButton v-if="canUndo" size="sm" variant="ghost" icon="refresh" :disabled="busy" data-testid="approval-undo" @click="emit('undo')">{{ t('approvals.undo') }}</VtButton>
      <VtButton v-if="canAskAgain" size="sm" variant="ghost" icon="user" :disabled="busy" data-testid="approval-ask-again" @click="emit('askAgain')">{{ t('approvals.askAgain') }}</VtButton>
    </div>
  </div>
</template>

<style scoped>
.ao {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  min-width: 0;
}
.ao--titled {
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--tone);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.ao[data-tone='success'] { --tone: var(--vt-status-success); }
.ao[data-tone='warning'] { --tone: var(--vt-status-warning); }
.ao[data-tone='danger'] { --tone: var(--vt-status-danger); }
.ao[data-tone='info'] { --tone: var(--vt-status-info); }
.ao__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.ao__lead {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1.5px solid var(--tone);
  border-radius: calc(var(--vt-radius-sm) - var(--vt-space-1) * 0.75);
  color: var(--tone);
}
.ao__title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.ao__line {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  overflow-wrap: anywhere;
}
.ao__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
</style>
