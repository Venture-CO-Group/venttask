<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { VtAvatar, VtBadge, VtButton, VtCheckbox, VtIcon, useToast } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { shortDate } from '@/project/dates'
import { assistantApi, daysUntil, type Breakdown, type PlanLine, type SummaryResult } from './api'

/**
 * M7.12 (ADR-0025; Figma 167:26642): Claude in the task panel — "Break down into subtasks" and
 * "Summarize". Its own chunk and messages (lang/*\/assistant.json, `taskai`), opened from the panel's
 * ✨ / ··· menu. The request goes to the server (never to a model from the browser); the answer is a
 * preview and NOTHING is written until Apply / Insert as comment:
 *  - breakdown: up to 20 ticked-by-default rows → Apply N → one transaction, one Undo (60 s);
 *  - summary: the model's text is data, rendered as PLAIN TEXT only (text interpolation — never
 *    v-html, never a link): a URL stays visible text; Copy writes a plain-text rendering;
 *  - Stop aborts the request (nothing changed); errors are in place and in our words, never the
 *    API's own text; a failed Apply / Insert is an error toast and the preview stays (rule 6).
 */
const props = defineProps<{
  mode: 'breakdown' | 'summary'
  taskId: string
  slug: string
  locale: string
  timeZone?: string
  /** Workspace owner / admin: the AI-off card links to Workspace settings → AI. */
  isAdmin?: boolean
  /** Subtasks were added (or the Undo took them away): the panel reads them again. */
  onChanged?: () => void
  /** The summary became a comment: the timeline reads itself again. */
  onInserted?: () => void
}>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => assistantApi(props.slug))

// Longer than the server's whole-call deadline (venttask.ai.deadline_seconds, 90 s) plus a margin, so
// the client never gives up on an answer the server still delivers — and counts (review SHOULD).
const TIMEOUT_MS = 105_000
const UNDO_MS = 60_000

type Failure = { kind: 'failed' | 'daily' | 'monthly' | 'off' | 'unavailable'; text?: string; resetsAt?: Date }

const ready = ref(false)
const busy = ref(false)
const working = ref(false)
const failure = ref<Failure | null>(null)
const plan = ref<Breakdown | null>(null)
const result = ref<SummaryResult | null>(null)
const selected = ref(new Set<number>())
const card = ref<HTMLElement>()
let controller: AbortController | null = null
let timer: ReturnType<typeof setTimeout> | null = null

onMounted(async () => {
  try {
    await loadNamespace('assistant')
  } catch {
    // Without its words the card would show raw keys: say so and close (rule 6).
    toast({ variant: 'error', title: t('toast.genericError') })
    emit('close')
    return
  }
  ready.value = true
  await run()
})
onBeforeUnmount(() => {
  stopTimer()
  controller?.abort()
})

function stopTimer(): void {
  if (timer) clearTimeout(timer)
  timer = null
}

async function run() {
  if (busy.value) return
  busy.value = true
  failure.value = null
  plan.value = null
  result.value = null
  const mine = new AbortController()
  controller = mine
  let timedOut = false
  timer = setTimeout(() => {
    timedOut = true
    mine.abort()
  }, TIMEOUT_MS)
  try {
    if (props.mode === 'breakdown') {
      const answer = await api.value.breakdown(props.taskId, props.locale, mine.signal)
      plan.value = answer
      selected.value = new Set(rowsOf(answer).map((l) => l.i))
    } else {
      result.value = await api.value.summary(props.taskId, props.locale, mine.signal)
    }
  } catch (error) {
    if (mine.signal.aborted && !timedOut) return // Stop: the panel is gone, nothing changed
    failure.value = timedOut ? { kind: 'failed' } : describe(error)
  } finally {
    stopTimer()
    if (controller === mine) controller = null
    busy.value = false
    void nextTick(() => card.value?.focus())
  }
}

function stop() {
  controller?.abort()
  emit('close')
}

/** What went wrong, in our words (never the API's raw error). */
function describe(error: unknown): Failure {
  const code = error instanceof HttpError ? error.code : null
  if (code === 'ai_disabled') return { kind: 'off' }
  if (code === 'ai_unavailable') return { kind: 'unavailable' }
  if (code === 'ai_daily_quota') return { kind: 'daily', resetsAt: new Date(Date.now() + (error instanceof HttpError && error.retryAfter ? error.retryAfter : secondsToUtcMidnight()) * 1000) }
  if (code === 'ai_quota_exceeded') {
    const now = new Date()
    return { kind: 'monthly', resetsAt: new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + 1, 1)) }
  }
  const specific = ['ai_rate_limited', 'ai_busy']
  return { kind: 'failed', text: code && specific.includes(code) ? t(`assistant.error.${code}`) : undefined }
}
function secondsToUtcMidnight(): number {
  const now = new Date()
  return Math.max(1, Math.round((Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate() + 1) - now.getTime()) / 1000))
}
const zone = computed(() => props.timeZone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC')
function resetText(f: Failure): string {
  if (!f.resetsAt) return ''
  try {
    if (f.kind === 'daily') return t('assistant.limit.daily.body', { time: new Intl.DateTimeFormat(props.locale, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: zone.value }).format(f.resetsAt), zone: zone.value })
    return t('assistant.limit.monthly.body', { date: new Intl.DateTimeFormat(props.locale, { month: 'short', day: 'numeric', timeZone: zone.value }).format(f.resetsAt) })
  } catch {
    return ''
  }
}
/** A refused Apply / Insert stays a toast: the preview is still on screen to try again. */
function refusal(error: unknown): string {
  const code = error instanceof HttpError ? error.code : null
  const known = ['ai_disabled', 'ai_unavailable', 'ai_quota_exceeded', 'ai_daily_quota', 'ai_rate_limited', 'ai_busy', 'ai_plan_too_large', 'ai_failed']
  return code && known.includes(code) ? t(`assistant.error.${code}`) : t('assistant.error.generic')
}
/** An expired or changed preview (422 ai_plan_invalid, 409): there is no prompt here — offer to ask Claude again. */
function refuse(error: unknown): void {
  const stale = error instanceof HttpError && (error.status === 409 || error.code === 'ai_plan_invalid')
  if (stale) toast({ variant: 'error', title: t('assistant.taskai.error.expired'), action: { label: t('assistant.taskai.error.askAgain'), onAction: () => void run() } })
  else toast({ variant: 'error', title: refusal(error) })
}

// ---- breakdown --------------------------------------------------------------------------------
const rowsOf = (answer: Breakdown): PlanLine[] => answer.lines.filter((l) => l.op === 'task' && l.status === 'ready')
const rows = computed(() => (plan.value ? rowsOf(plan.value) : []))
const kept = computed(() => rows.value.filter((l) => selected.value.has(l.i)).map((l) => l.i))

function toggle(line: PlanLine, on: boolean) {
  const next = new Set(selected.value)
  if (on) next.add(line.i)
  else next.delete(line.i)
  selected.value = next
}
function assigneeName(line: PlanLine): string | null {
  const sub = line.view.assignee ?? line.args.assignee_sub
  return typeof sub === 'string' ? (plan.value?.people[sub] ?? null) : null
}
function dueText(line: PlanLine): string {
  const dueOn = line.view.due_on ?? line.args.due_on
  const days = daysUntil(dueOn, plan.value?.today ?? '')
  if (days === null) return ''
  // A date already past is shown as the date itself, not as a negative count.
  return days < 0 ? shortDate(String(dueOn).slice(0, 10), props.locale) : t('assistant.taskai.breakdown.due', { count: days })
}

async function apply() {
  const current = plan.value
  if (!current || kept.value.length === 0 || working.value) return
  working.value = true
  try {
    const done = await api.value.apply(current, kept.value, {}, props.locale)
    emit('close')
    undo.offer({
      token: done.undo_token,
      title: t('assistant.taskai.breakdown.applied', { count: done.data.count }),
      description: t('assistant.taskai.breakdown.undoHint'),
      duration: UNDO_MS,
      onUndone: () => props.onChanged?.(),
    })
    props.onChanged?.()
  } catch (error) {
    // The server rolled the whole thing back: nothing was created (rule 6).
    refuse(error)
  } finally {
    working.value = false
  }
}

// ---- summary ----------------------------------------------------------------------------------
const sections = computed(() => {
  const s = result.value?.summary
  if (!s) return []
  return [
    { key: 'bullets', heading: null as string | null, items: s.bullets },
    { key: 'next_steps', heading: t('assistant.taskai.comment.nextSteps'), items: s.next_steps },
    { key: 'open_questions', heading: t('assistant.taskai.comment.openQuestions'), items: s.open_questions },
  ].filter((section) => section.items.length > 0)
})
/** The plain-text rendering Copy writes: bullets as "• …", headings as lines. */
function plainText(): string {
  return sections.value.map((s) => [...(s.heading ? [s.heading] : []), ...s.items.map((item) => `• ${item}`)].join('\n')).join('\n\n')
}
async function copy() {
  try {
    await navigator.clipboard.writeText(plainText())
    toast({ variant: 'success', title: t('assistant.taskai.summary.copied') })
  } catch {
    toast({ variant: 'error', title: t('assistant.taskai.summary.copyFailed') })
  }
}
async function insert() {
  const current = result.value
  if (!current || working.value) return
  working.value = true
  try {
    await api.value.insertSummary(current, props.locale)
    emit('close')
    toast({ variant: 'success', title: t('assistant.taskai.summary.inserted') })
    props.onInserted?.()
  } catch (error) {
    refuse(error)
  } finally {
    working.value = false
  }
}

function onKeydown(event: KeyboardEvent) {
  if (event.key !== 'Escape') return
  // Esc closes this card (Stop while it works), not the whole task panel.
  event.preventDefault()
  event.stopPropagation()
  if (busy.value) stop()
  else emit('close')
}

const title = computed(() => (props.mode === 'breakdown' ? t('assistant.taskai.breakdown.title') : t('assistant.taskai.summary.title')))
const failTitle = (f: Failure) => (f.kind === 'failed' ? t(`assistant.taskai.failed.${props.mode}`) : f.kind === 'off' ? t('assistant.off.title') : f.kind === 'unavailable' ? t('assistant.settings.waiting') : t(`assistant.limit.${f.kind}.title`))
</script>

<template>
  <section v-if="ready" ref="card" class="tai" tabindex="-1" :aria-label="title" :data-mode="mode" data-testid="task-ai" @keydown="onKeydown">
    <header class="tai__head">
      <VtIcon name="sparkle" :size="16" class="tai__mark" aria-hidden="true" />
      <h3 class="tai__title">{{ title }}</h3>
      <VtBadge v-if="result && !busy" tone="accent" :dot="false" data-testid="task-ai-badge">{{ t('assistant.taskai.summary.badge') }}</VtBadge>
      <span class="tai__spacer" />
      <VtButton variant="ghost" size="sm" icon="x" :aria-label="t('shell.dismiss')" :title="t('shell.dismiss')" data-testid="task-ai-close" @click="busy ? stop() : emit('close')" />
    </header>

    <!-- Loading: the task app's colour, three skeleton rows, Stop (nothing changes). -->
    <template v-if="busy">
      <p class="tai__busy" role="status" data-testid="task-ai-busy"><VtIcon name="sparkle" :size="14" aria-hidden="true" />{{ t(`assistant.taskai.loading.${mode}`) }}</p>
      <ul class="tai__skeleton" aria-hidden="true">
        <li v-for="n in 3" :key="n" class="tai__bone" data-testid="task-ai-skeleton"><span class="tai__bone-box" /><span class="tai__bone-bar" :style="{ '--tai-bone': ['90%', '75%', '60%'][n - 1] }" /></li>
      </ul>
      <div class="tai__actions">
        <VtButton variant="ghost" size="sm" icon="ban" data-testid="task-ai-stop" @click="stop">{{ t('assistant.stop') }}</VtButton>
      </div>
    </template>

    <!-- Errors: in place, in our words, never the API's text. -->
    <section v-else-if="failure" class="tai__error" :class="`is-${failure.kind}`" :data-kind="failure.kind" role="alert" data-testid="task-ai-error">
      <p class="tai__error-title">
        <VtIcon :name="failure.kind === 'failed' ? 'alert' : failure.kind === 'off' || failure.kind === 'unavailable' ? 'ban' : 'gauge'" :size="14" aria-hidden="true" />
        <span>{{ failTitle(failure) }}</span>
      </p>
      <p class="tai__error-body">
        <template v-if="failure.kind === 'failed'">{{ failure.text ?? t('assistant.taskai.failed.body') }}</template>
        <template v-else-if="failure.kind === 'unavailable'">{{ t('assistant.error.ai_unavailable') }}</template>
        <template v-else-if="failure.kind === 'off'">
          <a v-if="isAdmin" :href="`/w/${slug}/settings/ai`" class="tai__settings" data-testid="task-ai-settings-link">{{ t('assistant.off.admin') }}</a>
          <template v-else>{{ t('assistant.off.member') }}</template>
        </template>
        <template v-else>{{ resetText(failure) }}</template>
      </p>
      <VtButton v-if="failure.kind === 'failed'" variant="secondary" size="sm" icon="refresh" data-testid="task-ai-retry" @click="run">{{ t('assistant.failed.retry') }}</VtButton>
    </section>

    <!-- Break down (Figma 167:26642): the preview, every row ticked. -->
    <template v-else-if="plan">
      <p class="tai__chip" data-testid="task-ai-parent"><VtIcon name="branch" :size="14" aria-hidden="true" /><span>{{ t('assistant.taskai.breakdown.parent', { title: plan.parent.title }) }}</span></p>
      <p class="tai__caption" data-testid="task-ai-count">{{ t('assistant.taskai.breakdown.count', { count: rows.length }) }}</p>
      <ul class="tai__rows" :aria-label="t('assistant.taskai.breakdown.list')">
        <li v-for="line in rows" :key="line.i" class="tai__row" :class="{ 'is-off': !selected.has(line.i) }" data-testid="task-ai-row">
          <VtCheckbox :model-value="selected.has(line.i)" class="tai__check" @update:model-value="(v: boolean) => toggle(line, v)">
            <span class="tai__text">
              <span class="tai__name">{{ line.view.title ?? line.args.title }}</span>
              <span v-if="dueText(line)" class="tai__meta" data-testid="task-ai-due">{{ dueText(line) }}</span>
            </span>
          </VtCheckbox>
          <VtAvatar v-if="assigneeName(line)" :name="assigneeName(line) ?? ''" size="sm" :alt="assigneeName(line) ?? ''" :title="assigneeName(line) ?? ''" />
        </li>
      </ul>
      <p class="tai__note" data-testid="task-ai-note"><VtIcon name="info" :size="14" aria-hidden="true" /><span>{{ t('assistant.taskai.breakdown.note') }}</span></p>
      <div class="tai__actions">
        <VtButton variant="ghost" data-testid="task-ai-discard" @click="emit('close')">{{ t('assistant.discard') }}</VtButton>
        <VtButton icon="check" :loading="working" :disabled="kept.length === 0" data-testid="task-ai-apply" @click="apply">{{ t('assistant.taskai.breakdown.apply', { count: kept.length }) }}</VtButton>
      </div>
    </template>

    <!-- Summary: PLAIN TEXT only — text interpolation, no v-html, no links. -->
    <template v-else-if="result">
      <p class="tai__caption" data-testid="task-ai-source">{{ t('assistant.taskai.summary.source') }}</p>
      <div class="tai__summary" data-testid="task-ai-summary">
        <section v-for="s in sections" :key="s.key" :data-section="s.key">
          <h4 v-if="s.heading" class="tai__sub">{{ s.heading }}</h4>
          <ul class="tai__bullets">
            <li v-for="(item, n) in s.items" :key="n">{{ item }}</li>
          </ul>
        </section>
      </div>
      <div class="tai__actions">
        <VtButton variant="ghost" data-testid="task-ai-discard" @click="emit('close')">{{ t('assistant.discard') }}</VtButton>
        <VtButton variant="secondary" icon="copy" data-testid="task-ai-copy" @click="copy">{{ t('assistant.taskai.summary.copy') }}</VtButton>
        <VtButton icon="message" :loading="working" data-testid="task-ai-insert" @click="insert">{{ t('assistant.taskai.summary.insert') }}</VtButton>
      </div>
    </template>
  </section>
</template>

<style scoped>
.tai {
  display: grid;
  gap: var(--vt-space-3);
  min-width: 0;
  padding: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.tai:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.tai__head,
.tai__actions,
.tai__chip,
.tai__note,
.tai__busy,
.tai__error-title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.tai__spacer {
  flex: 1;
}
.tai__mark {
  color: var(--vt-accent-hover);
}
.tai__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h3-size) / 1.4 var(--vt-font-display);
}
.tai__actions {
  flex-wrap: wrap;
  justify-content: flex-end;
}
/* The parent chip: accent soft. */
.tai__chip {
  margin: 0;
  padding: var(--vt-space-1) var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  overflow-wrap: anywhere;
}
.tai__caption {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: 0.06em;
  text-transform: uppercase;
}
.tai__rows {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
  max-height: min(calc(var(--vt-space-14) * 6), 50vh);
  overflow: auto;
}
.tai__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-1) var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.tai__check {
  flex: 1 1 auto;
  min-width: 0;
}
.tai__text {
  display: grid;
  min-width: 0;
}
.tai__name {
  overflow-wrap: anywhere;
}
.tai__row.is-off .tai__name {
  color: var(--vt-text-secondary);
}
.tai__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tai__note {
  align-items: flex-start;
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tai__summary {
  display: grid;
  gap: var(--vt-space-3);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.tai__sub {
  margin: 0 0 var(--vt-space-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.tai__bullets {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  padding-inline-start: var(--vt-space-5);
  overflow-wrap: anywhere;
  white-space: pre-line;
}
/* Loading: the app's yellow on the dark surface; text colour on the light theme (AA). */
.tai__busy {
  margin: 0;
  color: var(--vt-app-task);
  font: var(--vt-type-body-s-medium);
}
:root[data-theme='light'] .tai__busy {
  color: var(--vt-text-primary);
}
:root[data-theme='light'] .tai__busy :deep(svg) {
  color: var(--vt-accent);
}
.tai__skeleton {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}
.tai__bone {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-3);
}
.tai__bone-box,
.tai__bone-bar {
  flex: none;
  background: var(--vt-surface-hover);
  animation: tai-pulse var(--vt-motion-pulse-duration) var(--vt-motion-pulse-easing) infinite;
}
.tai__bone-box {
  width: var(--vt-space-4);
  height: var(--vt-space-4);
  border-radius: var(--vt-space-1);
}
.tai__bone-bar {
  width: var(--tai-bone, 80%);
  height: var(--vt-space-3);
  border-radius: var(--vt-space-2);
}
@keyframes tai-pulse {
  50% {
    opacity: 0.55;
  }
}
@media (prefers-reduced-motion: reduce) {
  .tai__bone-box,
  .tai__bone-bar {
    animation: none;
  }
}
/* Errors: danger-soft, warning-soft (limits), surface-3 (AI off / not set up). */
.tai__error {
  display: grid;
  justify-items: start;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-3);
}
.tai__error.is-failed {
  background: var(--vt-status-danger-soft);
}
.tai__error.is-daily,
.tai__error.is-monthly {
  background: var(--vt-status-warning-soft);
}
.tai__error-title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.tai__error.is-failed .tai__error-title {
  color: var(--vt-status-danger);
}
.tai__error.is-daily .tai__error-title,
.tai__error.is-monthly .tai__error-title {
  color: var(--vt-status-warning);
}
.tai__error-body {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.tai__settings {
  color: var(--vt-text-secondary);
  text-decoration: underline;
}
.tai__settings:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
</style>
