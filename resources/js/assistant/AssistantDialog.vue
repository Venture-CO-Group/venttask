<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtCheckbox, VtChip, VtIcon, VtModal, VtTextarea, useToast, type VtIconName } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { isMacPlatform } from '@/composables/useHotkeys'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { shortDate } from '@/project/dates'
import type { WorkspaceItem } from '@/shell'
import PersonStep from './PersonStep.vue'
import { applicable, assistantApi, fold, selectable, withAncestors, withoutDescendants, type Plan, type PlanLine } from './api'

/**
 * M6.9 "Ask ventTask" (Figma 148:24987 creation, 148:25288 changes; the states of 162:26520 + dev
 * notes; ADR-0016). Its own chunk and its own messages (lang/*\/assistant.json), loaded only when ⌘J,
 * the ✨ button or ⌘K "Ask ventTask…" opens it. The prompt goes to the server (never to a model from
 * the browser); the plan comes back as a checklist (new things) and a before → after table (changes) —
 * NOTHING is saved until "Apply".
 *
 * States (162:26520): first open — a helper and three example prompts that fill the input; loading —
 * the prompt stays, "Claude is preparing a plan…" with four skeleton steps and Stop (cancels the
 * request; nothing changes), 30 s → the error state; errors in place, never the API's own text —
 * a failure with Try again (the prompt is kept), the daily / monthly limit with the reset time in the
 * person's time zone, "AI is turned off" for an off switch and the Null driver alike (admins get the
 * Workspace settings → AI link). An unknown person is a warning step with a searchable "Pick a member"
 * list of workspace members (with project membership, never an e-mail); Apply waits until every
 * ticked one is resolved and counts the ticked steps. Phone: a full-screen sheet, the prompt as a
 * bubble, one row per step, sticky Discard / Apply and a refine input. Apply is one transaction with
 * one Undo (60 s); a refusal rolls the whole plan back with an error toast (rule 6).
 */
const props = defineProps<{ workspace: WorkspaceItem; locale: string; timeZone?: string; initialPrompt?: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const isPhone = useMediaQuery('(max-width: 767.98px)')
const api = computed(() => assistantApi(props.workspace.slug))

/**
 * Dev note 1: a plan that takes longer than this is given up (the error state). M7.12: above the
 * server's whole-call deadline (venttask.ai.deadline_seconds, 90 s) plus a margin — the client never
 * abandons an answer the server still delivers and counts against the quota.
 */
const TIMEOUT_MS = 105_000
const EXAMPLES = ['milestones', 'overdue', 'checklist'] as const

type Failure = { kind: 'failed' | 'daily' | 'monthly' | 'off'; text?: string; resetsAt?: Date }

const ready = ref(false)
const prompt = ref(props.initialPrompt ?? '')
const asked = ref('')
const refinement = ref('')
const busy = ref(false)
const applying = ref(false)
const failure = ref<Failure | null>(null)
const plan = ref<Plan | null>(null)
const selected = ref(new Set<number>())
const picks = ref<Record<number, string>>({})
const picking = ref<number | null>(null)
let controller: AbortController | null = null
let timer: ReturnType<typeof setTimeout> | null = null

onMounted(async () => {
  await loadNamespace('assistant').catch(() => undefined)
  ready.value = true
  await nextTick()
  focusPrompt()
})
onBeforeUnmount(() => {
  stopTimer()
  controller?.abort()
})

function focusPrompt() {
  ;(document.querySelector('textarea#assistant-prompt') as HTMLTextAreaElement | null)?.focus()
}

const isAdmin = computed(() => props.workspace.role === 'owner' || props.workspace.role === 'admin')
const CHANGE_OPS = ['field', 'move']
const lines = computed(() => plan.value?.lines ?? [])
const creates = computed(() => lines.value.filter((l) => !CHANGE_OPS.includes(l.op) && l.op !== 'invalid' && l.status !== 'not_found' && l.status !== 'invalid' && !(l.status === 'forbidden' && l.op === 'task' && !l.view.title)))
const changes = computed(() => lines.value.filter((l) => CHANGE_OPS.includes(l.op) && l.status === 'ready'))
/** Changes that wait for a person: warning steps under the table (162:26644). */
const personChanges = computed(() => lines.value.filter((l) => CHANGE_OPS.includes(l.op) && l.status === 'unknown_person'))
const forbidden = computed(() => new Set(lines.value.filter((l) => l.status === 'forbidden' && CHANGE_OPS.includes(l.op)).map((l) => String(l.args.task_id ?? l.i))).size)
const unusable = computed(() => lines.value.filter((l) => l.status === 'invalid' || l.status === 'not_found' || l.op === 'invalid').length)
const kept = computed(() => [...selected.value].filter((i) => lines.value[i] && applicable(lines.value[i], picks.value)).sort((a, b) => a - b))
const total = computed(() => lines.value.filter(selectable).length)
/** Dev note 4: a ticked step without its person holds Apply back. */
const unresolved = computed(() => [...selected.value].filter((i) => lines.value[i]?.status === 'unknown_person' && !picks.value[i]).length)
const allSelected = computed(() => lines.value.filter(selectable).every((l) => selected.value.has(l.i)))
const members = computed(() => Object.entries(plan.value?.people ?? {}).map(([sub, name]) => ({ sub, name })).sort((a, b) => a.name.localeCompare(b.name, props.locale)))

function depth(line: PlanLine): number {
  let d = 0
  let at = line.parent !== undefined ? lines.value[line.parent] : undefined
  while (at && d < 4) {
    d++
    at = at.parent !== undefined ? lines.value[at.parent] : undefined
  }
  return d
}

function stopTimer(): void {
  if (timer) clearTimeout(timer)
  timer = null
}

async function send(text = prompt.value.trim()) {
  if (text.length < 2 || busy.value) return
  busy.value = true
  failure.value = null
  plan.value = null
  picking.value = null
  const mine = new AbortController()
  controller = mine
  let timedOut = false
  timer = setTimeout(() => {
    timedOut = true
    mine.abort()
  }, TIMEOUT_MS)
  try {
    const result = await api.value.plan(text, props.locale, mine.signal)
    asked.value = text
    plan.value = result
    picks.value = {}
    selected.value = new Set(result.lines.filter(selectable).map((l) => l.i))
  } catch (error) {
    if (mine.signal.aborted && !timedOut) return // Stop: nothing changed, back to the prompt
    failure.value = timedOut ? { kind: 'failed', text: t('assistant.error.timeout') } : describe(error)
  } finally {
    stopTimer()
    if (controller === mine) controller = null
    busy.value = false
  }
}

function stop() {
  controller?.abort()
  void nextTick(focusPrompt)
}

/** What went wrong, in our words (dev note 2: never the API's raw error). */
function describe(error: unknown): Failure {
  const code = error instanceof HttpError ? error.code : null
  if (code === 'ai_disabled' || code === 'ai_unavailable') return { kind: 'off' }
  if (code === 'ai_daily_quota') return { kind: 'daily', resetsAt: new Date(Date.now() + (error instanceof HttpError && error.retryAfter ? error.retryAfter : secondsToUtcMidnight()) * 1000) }
  if (code === 'ai_quota_exceeded') {
    const now = new Date()
    return { kind: 'monthly', resetsAt: new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + 1, 1)) }
  }
  const specific = ['ai_rate_limited', 'ai_busy', 'ai_plan_too_large']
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

/** Apply failures stay toasts: the plan is still on screen to try again. */
function applyFailure(error: unknown): string {
  const code = error instanceof HttpError ? error.code : null
  const known = ['ai_disabled', 'ai_unavailable', 'ai_quota_exceeded', 'ai_daily_quota', 'ai_rate_limited', 'ai_busy', 'ai_plan_too_large', 'ai_plan_invalid', 'ai_failed']
  if (error instanceof HttpError && error.status === 409) return t('assistant.error.conflict')
  return code && known.includes(code) ? t(`assistant.error.${code}`) : t('assistant.error.generic')
}

function useExample(key: (typeof EXAMPLES)[number]) {
  prompt.value = t(`assistant.empty.example.${key}`)
  void nextTick(focusPrompt)
}

function toggle(line: PlanLine, on: boolean) {
  selected.value = on ? withAncestors(lines.value, selected.value, line.i) : withoutDescendants(lines.value, selected.value, line.i)
}
function toggleAll() {
  selected.value = allSelected.value ? new Set() : new Set(lines.value.filter(selectable).map((l) => l.i))
}

// ---- Pick a member (162:26644) ------------------------------------------------------------------
function matches(line: PlanLine): number {
  const name = fold(line.view.unknown_assignee ?? '')
  return name === '' ? 0 : members.value.filter((m) => fold(m.name).includes(name)).length
}
function pick(line: PlanLine, sub: string) {
  picks.value = { ...picks.value, [line.i]: sub }
  picking.value = null
  toggle(line, true)
}

function refine() {
  plan.value = null
  void nextTick(focusPrompt)
}
/** Phone: "Refine the plan…" asks again with the first request and the refinement together. */
function sendRefinement() {
  const extra = refinement.value.trim()
  if (extra.length < 2) return
  const text = `${asked.value}\n${extra}`.slice(0, 2000)
  prompt.value = text
  refinement.value = ''
  void send(text)
}

async function apply() {
  const current = plan.value
  if (!current || kept.value.length === 0 || unresolved.value > 0 || applying.value) return
  applying.value = true
  try {
    const result = await api.value.apply(current, kept.value, Object.fromEntries(kept.value.filter((i) => picks.value[i]).map((i) => [i, picks.value[i]])), props.locale)
    emit('close')
    const project = result.data.project_id
    undo.offer({ token: result.undo_token, title: t('assistant.applied', { count: result.data.count }), onUndone: () => router.reload() })
    if (project) router.visit(`/w/${props.workspace.slug}/p/${project}`)
    else router.reload()
  } catch (error) {
    // The server rolled the whole plan back: nothing changed (rule 6).
    toast({ variant: 'error', title: applyFailure(error) })
  } finally {
    applying.value = false
  }
}

function onKeydown(event: KeyboardEvent) {
  if ((isMacPlatform() ? event.metaKey : event.ctrlKey) && event.key === 'Enter') {
    event.preventDefault()
    void send()
  }
}

const ICONS: Record<string, VtIconName> = { project: 'layout', section: 'columns', task: 'check', template: 'layers' }
function iconOf(line: PlanLine): VtIconName {
  return line.op === 'task' && line.view.type === 'milestone' ? 'flag' : (ICONS[line.op] ?? 'check')
}
const FIELD_ICONS: Record<string, VtIconName> = { due_on: 'calendar', start_on: 'calendar', assignee_sub: 'user', priority: 'flag', completed: 'check', title: 'edit', section: 'columns' }
const fieldIcon = (line: PlanLine): VtIconName => (line.op === 'move' ? 'columns' : (FIELD_ICONS[line.view.field ?? 'title'] ?? 'edit'))
const date = (iso: unknown) => (typeof iso === 'string' && iso !== '' ? shortDate(iso.slice(0, 10), props.locale) : '')
const person = (sub: unknown) => (typeof sub === 'string' ? (plan.value?.people[sub] ?? t('assistant.someone')) : '')

function label(line: PlanLine): string {
  const v = line.view
  if (line.op === 'project') return t('assistant.line.project', { name: v.name ?? '' })
  if (line.op === 'section') return t('assistant.line.section', { name: v.name ?? '' })
  if (line.op === 'template') return t('assistant.line.template', { name: v.template ?? '' })
  return v.title ?? ''
}

function meta(line: PlanLine): string {
  const v = line.view
  const parts: string[] = []
  if (line.op === 'project') {
    if (v.template) parts.push(t('assistant.meta.fromTemplate', { name: v.template }))
    if (v.start_on) parts.push(t('assistant.meta.start', { date: date(v.start_on) }))
  } else if (line.op === 'task') {
    if (v.assignee) parts.push(person(v.assignee))
    if (v.due_on) parts.push(date(v.due_on))
    else if (v.start_on) parts.push(t('assistant.meta.start', { date: date(v.start_on) }))
    if (v.priority && v.priority !== 'none') parts.push(t(`project.priority.${v.priority}`))
    if (v.parent_title) parts.push(t('assistant.meta.under', { title: v.parent_title }))
    if (v.project && line.parent === undefined) parts.push(v.project)
  } else if (line.op === 'template' || line.op === 'section') {
    if (v.project) parts.push(v.project)
  }
  return parts.join(' · ')
}

function problem(line: PlanLine): string | null {
  if (line.status === 'unknown_project') return t('assistant.problem.project', { name: line.view.unknown_project ?? '' })
  if (line.status === 'forbidden') return t('assistant.problem.forbidden')
  if (line.status === 'invalid') return t('assistant.problem.depends')
  return null
}
/** The warning step's sentence: "Assign “Press release” to “Dóra” — 2 matches". */
function personLine(line: PlanLine): string {
  return t('assistant.pick.step', { title: line.view.title ?? '', name: line.view.unknown_assignee ?? '', count: matches(line) })
}

function fieldName(line: PlanLine): string {
  return t(`assistant.field.${line.view.field ?? 'title'}`)
}
function value(line: PlanLine, which: 'before' | 'after'): string {
  const raw = line.view[which]
  const f = line.view.field
  if (raw === null || raw === undefined || raw === '') return t('assistant.value.none')
  if (f === 'due_on' || f === 'start_on') return date(raw)
  if (f === 'assignee_sub') return person(raw)
  if (f === 'priority') return t(`project.priority.${String(raw)}`)
  if (f === 'completed') return t(raw ? 'assistant.value.done' : 'assistant.value.open')
  return String(raw)
}
</script>

<template>
  <VtModal :open="true" :title="ready ? t('assistant.title') : t('search.cmd.ask')" :close-label="t('shell.dismiss')" glow @update:open="(v: boolean) => !v && emit('close')">
    <div class="ai" :class="{ 'is-phone': isPhone }" data-testid="assistant" @keydown="onKeydown">
      <header class="ai__head">
        <span class="ai__mark" aria-hidden="true"><VtIcon name="sparkle" :size="16" /></span>
        <h2 class="ai__title">{{ ready ? t('assistant.title') : t('search.cmd.ask') }}</h2>
        <VtBadge tone="accent" :dot="false">{{ t('assistant.claude') }}</VtBadge>
        <span class="ai__spacer" />
        <VtChip v-if="!isPhone" selected disabled class="ai__ws">{{ workspace.name }}</VtChip>
        <VtButton variant="ghost" size="sm" icon="x" :aria-label="t('shell.dismiss')" :title="t('shell.dismiss')" data-testid="assistant-close" @click="emit('close')" />
      </header>

      <template v-if="ready">
        <!-- Phone with a plan (162:26713): the request as a bubble; elsewhere the prompt box stays. -->
        <p v-if="isPhone && plan" class="ai__bubble" data-testid="assistant-asked">{{ asked }}</p>
        <div v-else class="ai__prompt">
          <label class="ai__sr" for="assistant-prompt">{{ t('assistant.prompt.label') }}</label>
          <VtTextarea
            id="assistant-prompt"
            v-model="prompt"
            :rows="isPhone ? 3 : 2"
            maxlength="2000"
            :placeholder="t('assistant.prompt.placeholder')"
            :disabled="busy"
            data-testid="assistant-prompt"
          />
          <button
            type="button"
            class="ai__send"
            :disabled="busy || prompt.trim().length < 2"
            :aria-label="t('assistant.prompt.send')"
            :title="t('assistant.prompt.send')"
            data-testid="assistant-send"
            @click="send()"
          >
            <VtIcon name="send" :size="16" />
          </button>
        </div>

        <!-- Loading (162:26525). -->
        <template v-if="busy">
          <p class="ai__busy" role="status" data-testid="assistant-busy"><VtIcon name="sparkle" :size="14" aria-hidden="true" />{{ t('assistant.planning') }}</p>
          <ul class="ai__skeleton" aria-hidden="true">
            <li v-for="n in 4" :key="n" class="ai__bone" data-testid="assistant-skeleton"><span class="ai__bone-box" /><span class="ai__bone-bar" :style="{ '--ai-bone': ['90%', '75%', '82%', '60%'][n - 1] }" /></li>
          </ul>
          <div class="ai__stop">
            <VtButton variant="ghost" size="sm" icon="ban" data-testid="assistant-stop" @click="stop">{{ t('assistant.stop') }}</VtButton>
          </div>
        </template>

        <!-- Errors (162:26570): in place, in our words. -->
        <section v-else-if="failure" class="ai__error" :class="`is-${failure.kind}`" :data-kind="failure.kind" role="alert" data-testid="assistant-error">
          <p class="ai__error-title">
            <VtIcon :name="failure.kind === 'failed' ? 'alert' : failure.kind === 'off' ? 'ban' : 'gauge'" :size="14" aria-hidden="true" />
            <span>{{ failure.kind === 'failed' ? t('assistant.failed.title') : failure.kind === 'off' ? t('assistant.off.title') : t(`assistant.limit.${failure.kind}.title`) }}</span>
          </p>
          <p class="ai__error-body">
            <template v-if="failure.kind === 'failed'">{{ failure.text ?? t('assistant.failed.body') }}</template>
            <template v-else-if="failure.kind === 'off'">
              <a v-if="isAdmin" :href="`/w/${workspace.slug}/settings/ai`" class="ai__settings" data-testid="assistant-settings-link">{{ t('assistant.off.admin') }}</a>
              <template v-else>{{ t('assistant.off.member') }}</template>
            </template>
            <template v-else>{{ resetText(failure) }}</template>
          </p>
          <VtButton v-if="failure.kind === 'failed'" variant="secondary" size="sm" icon="refresh" class="ai__retry" data-testid="assistant-retry" @click="send()">{{ t('assistant.failed.retry') }}</VtButton>
        </section>

        <template v-else-if="plan">
          <div class="ai__overline">
            <span data-testid="assistant-count">{{ t('assistant.overline', { count: plan.changes }) }}</span>
            <span class="ai__spacer" />
            <button type="button" class="ai__link" data-testid="assistant-select-all" @click="toggleAll">{{ allSelected ? t('assistant.selectNone') : t('assistant.selectAll') }}</button>
          </div>

          <!-- Creation: a checklist (148:24987 pin 2); a step that needs a person is a warning block (162:26644). -->
          <ul v-if="creates.length" class="ai__list" :aria-label="t('assistant.createdList')" data-testid="assistant-creates">
            <li
              v-for="line in creates"
              :key="line.i"
              class="ai__row"
              :class="{ 'is-root': line.op === 'project', 'is-off': !selectable(line), 'is-person': line.status === 'unknown_person' }"
              :style="{ '--ai-depth': depth(line) }"
              :data-status="line.status"
              data-testid="assistant-line"
            >
              <PersonStep
                v-if="line.status === 'unknown_person'"
                :line="line"
                :text="personLine(line)"
                :meta="meta(line)"
                :selected="selected.has(line.i)"
                :picked="picks[line.i] ?? null"
                :members="members"
                :open="picking === line.i"
                :pick-label="t('assistant.pickFor', { title: label(line) })"
                @toggle="(v: boolean) => toggle(line, v)"
                @open="picking = picking === line.i ? null : line.i"
                @pick="(sub: string) => pick(line, sub)"
              />
              <template v-else>
                <VtCheckbox
                  :model-value="selected.has(line.i) && applicable(line, picks)"
                  :disabled="!selectable(line)"
                  @update:model-value="(v: boolean) => toggle(line, v)"
                  ><span class="ai__sr">{{ label(line) }}</span></VtCheckbox
                >
                <VtIcon :name="iconOf(line)" :size="14" class="ai__icon" aria-hidden="true" />
                <span class="ai__text">{{ label(line) }}</span>
                <span v-if="meta(line)" class="ai__meta">{{ meta(line) }}</span>
                <span v-if="problem(line)" class="ai__problem" data-testid="assistant-problem"><VtIcon name="alert" :size="12" aria-hidden="true" />{{ problem(line) }}</span>
              </template>
            </li>
          </ul>

          <!-- Changes: before → after (148:25288 pin 1); one row per step on phones (162:26713). -->
          <ul v-if="changes.length && isPhone" class="ai__list" :aria-label="t('assistant.changesTable')">
            <li v-for="line in changes" :key="line.i" class="ai__row ai__row--step" data-testid="assistant-change" :data-status="line.status">
              <VtCheckbox :model-value="selected.has(line.i)" @update:model-value="(v: boolean) => toggle(line, v)"><span class="ai__sr">{{ t('assistant.changeOf', { title: line.view.title ?? '', field: fieldName(line) }) }}</span></VtCheckbox>
              <span class="ai__text">{{ t('assistant.step', { title: line.view.title ?? '', before: value(line, 'before'), after: value(line, 'after') }) }}</span>
              <VtIcon :name="fieldIcon(line)" :size="14" class="ai__icon" :aria-label="fieldName(line)" />
            </li>
          </ul>
          <div v-else-if="changes.length" class="ai__table" role="table" :aria-label="t('assistant.changesTable')" data-testid="assistant-changes">
            <div class="ai__tr ai__th" role="row">
              <span role="columnheader"><span class="ai__sr">{{ t('assistant.apply') }}</span></span>
              <span role="columnheader">{{ t('assistant.col.task') }}</span>
              <span role="columnheader">{{ t('assistant.col.field') }}</span>
              <span role="columnheader">{{ t('assistant.col.before') }}</span>
              <span role="columnheader">{{ t('assistant.col.after') }}</span>
            </div>
            <div v-for="line in changes" :key="line.i" class="ai__tr" role="row" data-testid="assistant-change" :data-status="line.status">
              <span role="cell">
                <VtCheckbox :model-value="selected.has(line.i)" @update:model-value="(v: boolean) => toggle(line, v)"
                  ><span class="ai__sr">{{ t('assistant.changeOf', { title: line.view.title ?? '', field: fieldName(line) }) }}</span></VtCheckbox
                >
              </span>
              <span role="cell" class="ai__task">{{ line.view.title }}</span>
              <span role="cell" class="ai__field">{{ fieldName(line) }}</span>
              <span role="cell" class="ai__before"><s>{{ value(line, 'before') }}</s></span>
              <span role="cell" class="ai__after">{{ value(line, 'after') }}</span>
            </div>
          </div>

          <!-- Changes that wait for a person (an "assign" to someone Claude could not match). -->
          <ul v-if="personChanges.length" class="ai__list" :aria-label="t('assistant.changesTable')">
            <li v-for="line in personChanges" :key="line.i" class="ai__row is-person" data-status="unknown_person" data-testid="assistant-change">
              <PersonStep
                :line="line"
                :text="personLine(line)"
                :selected="selected.has(line.i)"
                :picked="picks[line.i] ?? null"
                :members="members"
                :open="picking === line.i"
                :pick-label="t('assistant.pickFor', { title: line.view.title ?? '' })"
                @toggle="(v: boolean) => toggle(line, v)"
                @open="picking = picking === line.i ? null : line.i"
                @pick="(sub: string) => pick(line, sub)"
              />
            </li>
          </ul>

          <p v-if="!creates.length && !changes.length && !personChanges.length" class="ai__note" role="status">{{ t('assistant.nothing') }}</p>

          <p class="ai__note" :class="{ 'is-info': creates.length }" data-testid="assistant-note">
            <VtIcon name="info" :size="14" aria-hidden="true" />
            <span>
              <template v-if="forbidden">{{ t('assistant.skipped.forbidden', { count: forbidden }) }} </template>
              <template v-if="unusable">{{ t('assistant.skipped.unusable', { count: unusable }) }} </template>
              {{ t('assistant.warning') }}
            </span>
          </p>
        </template>

        <!-- First open (162:26615). -->
        <section v-else class="ai__empty" data-testid="assistant-empty">
          <p class="ai__helper">{{ t('assistant.empty.helper') }}</p>
          <button v-for="key in EXAMPLES" :key="key" type="button" class="ai__example" data-testid="assistant-example" @click="useExample(key)">
            <VtIcon name="sparkle" :size="12" aria-hidden="true" class="ai__example-mark" />
            <span>{{ t(`assistant.empty.example.${key}`) }}</span>
          </button>
        </section>
      </template>
      <p v-else class="ai__loading">{{ t('project.loading') }}</p>
    </div>
    <template #footer>
      <div class="ai__foot" :class="{ 'is-phone': isPhone }">
        <template v-if="isPhone && plan">
          <!-- Phone (162:26713): sticky Discard / Apply, the refine input under them. -->
          <span v-if="unresolved > 0" class="ai__hint ai__full" data-testid="assistant-unresolved">{{ t('assistant.unresolved') }}</span>
          <VtButton variant="secondary" class="ai__half" data-testid="assistant-cancel" @click="emit('close')">{{ t('assistant.discard') }}</VtButton>
          <VtButton icon="check" class="ai__half" :loading="applying" :disabled="kept.length === 0 || unresolved > 0" data-testid="assistant-apply" @click="apply">{{ t('assistant.applyOf', { count: kept.length, total }) }}</VtButton>
          <form class="ai__refine" @submit.prevent="sendRefinement">
            <label class="ai__sr" for="assistant-refine">{{ t('assistant.refinePlaceholder') }}</label>
            <input id="assistant-refine" v-model="refinement" class="ai__refine-input" maxlength="1000" :placeholder="t('assistant.refinePlaceholder')" data-testid="assistant-refine-input" />
            <button type="submit" class="ai__send" :disabled="refinement.trim().length < 2" :aria-label="t('assistant.prompt.send')" data-testid="assistant-refine-send"><VtIcon name="send" :size="16" /></button>
          </form>
        </template>
        <template v-else>
          <VtButton v-if="plan" variant="ghost" icon="edit" data-testid="assistant-refine" @click="refine">{{ t('assistant.refine') }}</VtButton>
          <span v-if="plan && unresolved > 0" class="ai__hint" data-testid="assistant-unresolved">{{ t('assistant.unresolved') }}</span>
          <span class="ai__spacer" />
          <VtButton variant="ghost" data-testid="assistant-cancel" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
          <VtButton v-if="plan" icon="check" :loading="applying" :disabled="kept.length === 0 || unresolved > 0" data-testid="assistant-apply" @click="apply">{{ t('assistant.applyOf', { count: kept.length, total }) }}</VtButton>
        </template>
      </div>
    </template>
  </VtModal>
</template>

<style scoped>
/* 780 px (Figma 148:25116); full screen on phones. The dialog draws its own header. */
:global(.vt-modal__panel:has(.ai)) {
  max-width: calc(var(--vt-space-14) * 13.93);
}
:global(.vt-modal__panel:has(.ai) > .vt-modal__header) {
  display: none;
}
:global(.vt-modal__panel:has(.ai.is-phone)) {
  max-width: none;
  height: 100vh;
  max-height: none;
  border-radius: 0;
}
:global(.vt-modal:has(.ai.is-phone)) {
  padding: 0;
}
.ai {
  display: grid;
  gap: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  min-width: 0;
}
.ai__head {
  padding-top: var(--vt-space-1);
}
.ai__head,
.ai__overline,
.ai__foot {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  min-width: 0;
}
.ai__foot {
  flex: 1;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}
.ai__spacer {
  flex: 1;
}
.ai__mark {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-7);
  height: var(--vt-space-7);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
}
.ai__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h2-size) / 1.33 var(--vt-font-display);
  letter-spacing: -0.01em;
}
/* The prompt (162:26525): surface-2, 12 px corners, the send icon inside. */
.ai__prompt {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.ai__prompt > :deep(*:not(.ai__send):not(label)) {
  flex: 1 1 auto;
  min-width: 0;
}
.ai__prompt :deep(textarea) {
  width: 100%;
  border: 0;
  background: transparent;
  padding: 0;
  resize: vertical;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.ai__send {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-7);
  height: var(--vt-space-7);
  padding: 0;
  border: 0;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-accent-hover);
  cursor: pointer;
}
.ai__send:disabled {
  color: var(--vt-text-tertiary);
  cursor: default;
}
.ai__send:focus-visible,
.ai__example:focus-visible,
.ai__settings:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
/* Phone with a plan: the request as a bubble (162:26713). */
.ai__bubble {
  margin: 0;
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  overflow-wrap: anywhere;
  white-space: pre-line;
}
.ai__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.ai__hint {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
/* Loading (162:26525): the app's yellow on the dark surface; text colour on the light theme (AA). */
.ai__busy {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-app-task);
  font: var(--vt-type-body-s-medium);
}
:root[data-theme='light'] .ai__busy {
  color: var(--vt-text-primary);
}
:root[data-theme='light'] .ai__busy :deep(svg) {
  color: var(--vt-accent);
}
.ai__loading {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.ai__skeleton {
  display: grid;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}
.ai__bone {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-surface-2);
}
.ai__bone-box,
.ai__bone-bar {
  flex: none;
  background: var(--vt-surface-3);
  animation: ai-pulse var(--vt-motion-pulse-duration) var(--vt-motion-pulse-easing) infinite;
}
.ai__bone-box {
  width: var(--vt-space-4);
  height: var(--vt-space-4);
  border-radius: var(--vt-space-1);
}
.ai__bone-bar {
  width: var(--ai-bone, 80%);
  height: var(--vt-space-3);
  border-radius: calc(var(--vt-space-3) / 2);
}
@keyframes ai-pulse {
  50% {
    opacity: 0.55;
  }
}
@media (prefers-reduced-motion: reduce) {
  .ai__bone-box,
  .ai__bone-bar {
    animation: none;
  }
}
.ai__stop {
  display: flex;
  justify-content: flex-end;
}
/* Errors (162:26570): danger-soft, warning-soft (limits), surface-2 (AI off). */
.ai__error {
  display: grid;
  justify-items: start;
  gap: var(--vt-space-2);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.ai__error.is-failed {
  background: var(--vt-status-danger-soft);
}
.ai__error.is-daily,
.ai__error.is-monthly {
  background: var(--vt-status-warning-soft);
}
.ai__error-title {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 1.5);
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.ai__error.is-failed .ai__error-title {
  color: var(--vt-status-danger);
}
.ai__error.is-daily .ai__error-title,
.ai__error.is-monthly .ai__error-title {
  color: var(--vt-status-warning);
}
.ai__error-body {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ai__settings {
  color: var(--vt-text-secondary);
  text-decoration: underline;
}
/* First open (162:26615). */
.ai__empty {
  display: grid;
  gap: var(--vt-space-3);
}
.ai__helper {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.ai__example {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  width: 100%;
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 4) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-subtle);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  text-align: left;
  cursor: pointer;
}
.ai__example:hover {
  background: var(--vt-surface-hover);
}
.ai__example-mark {
  flex: none;
  color: var(--vt-app-task);
}
:root[data-theme='light'] .ai__example-mark {
  color: var(--vt-accent);
}
.ai__overline {
  color: var(--vt-accent-hover);
  font: var(--vt-type-overline);
  letter-spacing: 0.06em;
  text-transform: uppercase;
}
.ai__link {
  border: 0;
  background: none;
  padding: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  text-decoration: underline;
  text-transform: none;
  letter-spacing: 0;
  cursor: pointer;
}
.ai__list {
  display: grid;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
  max-height: min(calc(var(--vt-space-14) * 6.5), 50vh);
  overflow: auto;
}
.ai__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-1) * 1.5) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  padding-left: calc(var(--vt-space-2) + var(--vt-space-1) / 2 + var(--ai-depth, 0) * var(--vt-space-5));
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.ai__row.is-root {
  background: var(--vt-surface-2);
  font: var(--vt-type-body-s-medium);
}
.ai__icon {
  color: var(--vt-text-secondary);
}
.ai__text {
  flex: 1 1 calc(var(--vt-space-14) * 3);
  min-width: 0;
  overflow-wrap: anywhere;
}
.ai__row.is-off .ai__text {
  color: var(--vt-text-secondary);
}
.ai__problem {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  color: var(--vt-status-warning);
  font: var(--vt-type-caption);
}
.ai__row.is-person {
  padding-right: 0;
}
.ai__row--step {
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) var(--vt-space-3);
  border-radius: calc(var(--vt-radius-sm) + var(--vt-space-1) / 2);
  background: var(--vt-surface-2);
}
/* Phone footer (162:26713): Discard / Apply side by side, the refine input under them. */
.ai__half {
  flex: 1 1 0;
}
.ai__full {
  flex: 1 1 100%;
}
.ai__refine {
  display: flex;
  flex: 1 1 100%;
  align-items: center;
  gap: var(--vt-space-2);
  padding: 0 var(--vt-space-2) 0 var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.ai__refine-input {
  flex: 1 1 auto;
  min-width: 0;
  height: var(--vt-space-10);
  border: 0;
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.ai__refine-input:focus-visible {
  outline: none;
}
.ai__refine:focus-within {
  outline: 2px solid var(--vt-accent);
  outline-offset: 1px;
}
.ai__table {
  display: grid;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  overflow: auto;
  max-height: min(calc(var(--vt-space-14) * 6.5), 50vh);
}
.ai__tr {
  display: grid;
  grid-template-columns: var(--vt-space-7) minmax(0, 2.2fr) minmax(0, 0.8fr) minmax(0, 1fr) minmax(0, 1fr);
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-top: 1px solid var(--vt-border-subtle);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
}
.ai__th {
  border-top: 0;
  background: var(--vt-bg-raised);
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  letter-spacing: 0.06em;
  text-transform: uppercase;
}
.ai__task {
  overflow-wrap: anywhere;
}
.ai__field {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ai__before {
  color: var(--vt-text-secondary);
}
.ai__after {
  color: var(--vt-status-success);
  font: var(--vt-type-body-s-medium);
}
.ai__note {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-2);
  margin: 0;
  padding: var(--vt-space-2) calc(var(--vt-space-2) + var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.ai__note.is-info {
  background: var(--vt-status-info-soft);
  color: var(--vt-text-primary);
}
.ai__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.ai.is-phone .ai__tr {
  grid-template-columns: var(--vt-space-7) minmax(0, 1fr) minmax(0, 1fr);
}
.ai.is-phone .ai__th {
  display: none;
}
.ai.is-phone .ai__task {
  grid-column: 2 / -1;
}
.ai.is-phone .ai__field {
  grid-column: 2 / -1;
}
.ai.is-phone .ai__before {
  grid-column: 2;
}
</style>
