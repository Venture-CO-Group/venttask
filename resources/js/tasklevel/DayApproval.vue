<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { VtButton, VtIcon } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { useMediaQuery } from '@/composables/useMediaQuery'
import ApprovalBadge from './ApprovalBadge.vue'
import ApprovalOutcome from './ApprovalOutcome.vue'
import DecisionButtons from './DecisionButtons.vue'
import { undoFor } from './approvalUndo'
import { isAssignee } from '@/project/assignees'
import { useInlineApproval, type ApprovalTask } from './inlineApproval'
import type { Decision } from './kinds'

/**
 * My Day row of an approval (Figma 153:25699, 153:25790; dev notes 1–2 of 153:25985): waiting for me
 * → Approve · Changes · Reject inline from 1024 px, below that one "Decide" button that opens the
 * bar; after the decision the result, who and why, and Undo for 60 s. The requester's rejected one
 * shows the reason and "Ask again". Its own chunk with its own words: only approval rows need it.
 */
const props = defineProps<{
  item: ApprovalTask & { created_by?: string; workspace: { slug: string } }
  href: string
  me: string
  people: Record<string, string>
  meta: string[]
  /** The due date as My Day shows it ("Today", "Dec 2"); empty without one. */
  due: string
  locale: string
  timeZone?: string
}>()
const emit = defineEmits<{ open: [event: MouseEvent]; changed: []; decided: [] }>()
const { t } = useI18n()
const ready = ref(false)
onMounted(() => loadNamespace('approvals').catch(() => undefined).then(() => (ready.value = true)))

const wide = useMediaQuery('(min-width: 1024px)')
const opened = ref(false)
const busy = ref(false)
const actions = useInlineApproval(() => props.me, () => emit('changed'))

const status = computed(() => props.item.approval_status ?? 'pending')
// M7.2a owner decision: any of the assignees decides.
const asksMe = computed(() => isAssignee(props.item, props.me))
const requester = computed(() => (props.item.created_by ? props.people[props.item.created_by] : undefined) ?? null)
// Figma: "Marketing Q4 · asked by Anna · due Dec 2" — independent facts, each its own message.
const line = computed(() => [...props.meta, requester.value ? t('approvals.askedBy', { name: requester.value }) : '', props.due ? t('approvals.due', { date: props.due }) : ''].filter(Boolean).join(' · '))
const canAskAgain = computed(() => !asksMe.value && props.item.created_by === props.me && (status.value === 'rejected' || status.value === 'changes_requested'))

async function run(work: () => Promise<void>) {
  busy.value = true
  try {
    await work()
  } finally {
    busy.value = false
  }
}
const decide = (decision: Decision, comment: string) => run(async () => {
  opened.value = false
  emit('decided')
  await actions.decide(props.item.workspace.slug, props.item, decision, comment)
})
</script>

<template>
  <div v-if="ready" class="da">
    <ApprovalOutcome
      v-if="status !== 'pending'"
      class="da__outcome"
      titled
      :task="item"
      :me="me"
      :decider="item.approval_decided_by ? (people[item.approval_decided_by] ?? null) : null"
      :locale="locale"
      :time-zone="timeZone"
      :can-undo="item.approval_decided_by === me && !!undoFor(item.id)"
      :can-ask-again="canAskAgain"
      :busy="busy"
      @undo="run(() => actions.takeBack(item))"
      @ask-again="run(() => actions.askAgain(item.workspace.slug, item))"
    >
      <template #title><a class="da__link" :href="href" data-testid="task-link" @click="emit('open', $event)">{{ item.title }}</a></template>
    </ApprovalOutcome>
    <div v-else class="da__card" data-testid="approval-row">
      <span class="da__lead" aria-hidden="true"><VtIcon name="user-check" :size="12" /></span>
      <span class="da__text">
        <a class="da__link" :href="href" data-testid="task-link" @click="emit('open', $event)">{{ item.title }}</a>
        <span v-if="line" class="da__meta">{{ line }}</span>
      </span>
      <template v-if="asksMe">
        <DecisionButtons v-if="wide" :title="item.title" :busy="busy" short @decide="decide" />
        <VtButton v-else size="sm" variant="secondary" icon="user-check" :aria-expanded="opened" data-testid="approval-decide" @click="opened = !opened">{{ t('approvals.decide') }}</VtButton>
      </template>
      <ApprovalBadge v-else :task="item" :me="me" />
      <DecisionButtons v-if="asksMe && !wide && opened" class="da__bar" :title="item.title" :busy="busy" short @decide="decide" />
    </div>
  </div>
</template>

<style scoped>
.da {
  flex: 1;
  min-width: 0;
  padding: var(--vt-space-1) 0;
}
.da__card {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-status-info);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
}
.da__lead {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1.5px solid var(--vt-status-info);
  border-radius: calc(var(--vt-radius-sm) - var(--vt-space-1) * 0.75);
  color: var(--vt-status-info);
}
.da__text {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: calc(var(--vt-space-1) / 2);
  min-width: 0;
}
.da__link {
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.da__link:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
/* H43 pattern: text/tertiary fails AA on surface/1 — the meta line takes text/secondary. */
.da__meta {
  overflow: hidden;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.da__bar {
  flex-basis: 100%;
}
</style>
