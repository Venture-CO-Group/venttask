<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtCheckbox, VtChip, VtIcon, VtModal, VtSelect, VtTextarea, useToast, type VtIconName } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { isMacPlatform } from '@/composables/useHotkeys'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { shortDate } from '@/project/dates'
import type { WorkspaceItem } from '@/shell'
import { applicable, assistantApi, withAncestors, withoutDescendants, type Plan, type PlanLine } from './api'

/**
 * M6.9 "Ask ventTask" (Figma 148:24987 creation, 148:25288 changes + dev notes; ADR-0016). Its own
 * chunk and its own messages (lang/*\/assistant.json), loaded only when ⌘J, the ✨ button or ⌘K
 * "Ask ventTask…" opens it. The prompt goes to the server (never to a model from the browser); the
 * plan comes back as a checklist (new things) and a before → after table (changes) — NOTHING is saved
 * until "Apply". Every row can be unticked (a parent takes its children with it); an unknown person
 * is flagged in the row with a member picker, never guessed; what cannot be applied is counted, and
 * a task the person cannot see is never named. Apply is one transaction with one Undo (60 s); a
 * refusal rolls the whole plan back with an error toast (rule 6).
 */
const props = defineProps<{ workspace: WorkspaceItem; locale: string; timeZone?: string; initialPrompt?: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const isPhone = useMediaQuery('(max-width: 767.98px)')
const api = computed(() => assistantApi(props.workspace.slug))

const ready = ref(false)
const prompt = ref(props.initialPrompt ?? '')
const busy = ref(false)
const applying = ref(false)
const plan = ref<Plan | null>(null)
const selected = ref(new Set<number>())
const picks = ref<Record<number, string>>({})
const field = ref<InstanceType<typeof VtTextarea> | null>(null)
const mod = isMacPlatform() ? '⌘' : 'Ctrl+'

onMounted(async () => {
  await loadNamespace('assistant').catch(() => undefined)
  ready.value = true
  await nextTick()
  focusPrompt()
})

function focusPrompt() {
  ;(document.querySelector('[data-testid="assistant-prompt"] textarea, textarea[data-testid="assistant-prompt"]') as HTMLTextAreaElement | null)?.focus()
}

const CHANGE_OPS = ['field', 'move']
const lines = computed(() => plan.value?.lines ?? [])
const creates = computed(() => lines.value.filter((l) => !CHANGE_OPS.includes(l.op) && l.op !== 'invalid' && l.status !== 'not_found' && l.status !== 'invalid' && !(l.status === 'forbidden' && l.op === 'task' && !l.view.title)))
const changes = computed(() => lines.value.filter((l) => CHANGE_OPS.includes(l.op) && (l.status === 'ready' || l.status === 'unknown_person')))
const forbidden = computed(() => new Set(lines.value.filter((l) => l.status === 'forbidden' && CHANGE_OPS.includes(l.op)).map((l) => String(l.args.task_id ?? l.i))).size)
const unusable = computed(() => lines.value.filter((l) => l.status === 'invalid' || l.status === 'not_found' || l.op === 'invalid').length)
const kept = computed(() => [...selected.value].filter((i) => lines.value[i] && applicable(lines.value[i], picks.value)))
const allSelected = computed(() => lines.value.filter((l) => applicable(l, picks.value)).every((l) => selected.value.has(l.i)))
const people = computed(() => Object.entries(plan.value?.people ?? {}).map(([value, label]) => ({ value, label })).sort((a, b) => a.label.localeCompare(b.label, props.locale)))

function depth(line: PlanLine): number {
  let d = 0
  let at = line.parent !== undefined ? lines.value[line.parent] : undefined
  while (at && d < 4) {
    d++
    at = at.parent !== undefined ? lines.value[at.parent] : undefined
  }
  return d
}

async function send() {
  const text = prompt.value.trim()
  if (text.length < 2 || busy.value) return
  busy.value = true
  plan.value = null
  try {
    const result = await api.value.plan(text, props.locale)
    plan.value = result
    picks.value = {}
    selected.value = new Set(result.lines.filter((l) => l.status === 'ready').map((l) => l.i))
  } catch (error) {
    toast({ variant: 'error', title: failure(error) })
  } finally {
    busy.value = false
  }
}

function failure(error: unknown): string {
  const code = error instanceof HttpError ? error.code : null
  const known = ['ai_disabled', 'ai_unavailable', 'ai_quota_exceeded', 'ai_rate_limited', 'ai_busy', 'ai_plan_too_large', 'ai_plan_invalid', 'ai_failed']
  if (error instanceof HttpError && error.status === 409) return t('assistant.error.conflict')
  return code && known.includes(code) ? t(`assistant.error.${code}`) : t('assistant.error.generic')
}

function toggle(line: PlanLine, on: boolean) {
  selected.value = on ? withAncestors(lines.value, selected.value, line.i) : withoutDescendants(lines.value, selected.value, line.i)
}
function toggleAll() {
  selected.value = allSelected.value ? new Set() : new Set(lines.value.filter((l) => applicable(l, picks.value)).map((l) => l.i))
}
function pick(line: PlanLine, sub: string) {
  picks.value = { ...picks.value, [line.i]: sub }
  if (sub) toggle(line, true)
}

function refine() {
  plan.value = null
  void nextTick(focusPrompt)
}

async function apply() {
  const current = plan.value
  if (!current || kept.value.length === 0 || applying.value) return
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
    toast({ variant: 'error', title: failure(error) })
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
  if (line.status === 'unknown_person') return t('assistant.problem.person', { name: line.view.unknown_assignee ?? '' })
  if (line.status === 'unknown_project') return t('assistant.problem.project', { name: line.view.unknown_project ?? '' })
  if (line.status === 'forbidden') return t('assistant.problem.forbidden')
  if (line.status === 'invalid') return t('assistant.problem.depends')
  return null
}

function fieldName(line: PlanLine): string {
  return t(`assistant.field.${line.view.field ?? 'title'}`)
}
function value(line: PlanLine, which: 'before' | 'after'): string {
  const raw = line.view[which]
  const f = line.view.field
  if (raw === null || raw === undefined || raw === '') return t('assistant.value.none')
  if (f === 'due_on' || f === 'start_on') return date(raw)
  if (f === 'assignee_sub') return which === 'after' && line.status === 'unknown_person' ? (picks.value[line.i] ? person(picks.value[line.i]) : t('assistant.value.pick')) : person(raw)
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
        <div class="ai__prompt">
          <label class="ai__sr" for="assistant-prompt">{{ t('assistant.prompt.label') }}</label>
          <VtTextarea
            id="assistant-prompt"
            v-model="prompt"
            :rows="isPhone ? 4 : 2"
            maxlength="2000"
            :placeholder="t('assistant.prompt.placeholder')"
            data-testid="assistant-prompt"
          />
          <div class="ai__prompt-foot">
            <span class="ai__hint">{{ t('assistant.prompt.hint', { mod }) }}</span>
            <span class="ai__spacer" />
            <VtButton variant="secondary" size="sm" icon="send" :loading="busy" :disabled="prompt.trim().length < 2" data-testid="assistant-send" @click="send">{{ t('assistant.prompt.send') }}</VtButton>
          </div>
        </div>

        <p v-if="busy" class="ai__busy" role="status" data-testid="assistant-busy">{{ t('assistant.planning') }}</p>

        <template v-if="plan">
          <div class="ai__overline">
            <span data-testid="assistant-count">{{ t('assistant.overline', { count: plan.changes }) }}</span>
            <span class="ai__spacer" />
            <button type="button" class="ai__link" data-testid="assistant-select-all" @click="toggleAll">{{ allSelected ? t('assistant.selectNone') : t('assistant.selectAll') }}</button>
          </div>

          <!-- Creation: a checklist (148:24987 pin 2). -->
          <ul v-if="creates.length" class="ai__list" :aria-label="t('assistant.createdList')" data-testid="assistant-creates">
            <li
              v-for="line in creates"
              :key="line.i"
              class="ai__row"
              :class="{ 'is-root': line.op === 'project', 'is-off': !applicable(line, picks) }"
              :style="{ '--ai-depth': depth(line) }"
              :data-status="line.status"
              data-testid="assistant-line"
            >
              <VtCheckbox
                :model-value="selected.has(line.i) && applicable(line, picks)"
                :disabled="!applicable(line, picks)"
                @update:model-value="(v: boolean) => toggle(line, v)"
                ><span class="ai__sr">{{ label(line) }}</span></VtCheckbox
              >
              <VtIcon :name="iconOf(line)" :size="14" class="ai__icon" aria-hidden="true" />
              <span class="ai__text">{{ label(line) }}</span>
              <span v-if="meta(line)" class="ai__meta">{{ meta(line) }}</span>
              <span v-if="problem(line)" class="ai__problem" data-testid="assistant-problem"><VtIcon name="alert" :size="12" aria-hidden="true" />{{ problem(line) }}</span>
              <VtSelect
                v-if="line.status === 'unknown_person'"
                size="sm"
                class="ai__pick"
                :model-value="picks[line.i] ?? ''"
                :options="[{ value: '', label: t('assistant.value.pick') }, ...people]"
                :aria-label="t('assistant.pickFor', { title: label(line) })"
                data-testid="assistant-pick"
                @update:model-value="(v) => pick(line, String(v))"
              />
            </li>
          </ul>

          <!-- Changes: before → after (148:25288 pin 1). -->
          <div v-if="changes.length" class="ai__table" role="table" :aria-label="t('assistant.changesTable')" data-testid="assistant-changes">
            <div class="ai__tr ai__th" role="row">
              <span role="columnheader"><span class="ai__sr">{{ t('assistant.apply') }}</span></span>
              <span role="columnheader">{{ t('assistant.col.task') }}</span>
              <span role="columnheader">{{ t('assistant.col.field') }}</span>
              <span role="columnheader">{{ t('assistant.col.before') }}</span>
              <span role="columnheader">{{ t('assistant.col.after') }}</span>
            </div>
            <div v-for="line in changes" :key="line.i" class="ai__tr" role="row" data-testid="assistant-change" :data-status="line.status">
              <span role="cell">
                <VtCheckbox :model-value="selected.has(line.i) && applicable(line, picks)" :disabled="!applicable(line, picks)" @update:model-value="(v: boolean) => toggle(line, v)"
                  ><span class="ai__sr">{{ t('assistant.changeOf', { title: line.view.title ?? '', field: fieldName(line) }) }}</span></VtCheckbox
                >
              </span>
              <span role="cell" class="ai__task">{{ line.view.title }}</span>
              <span role="cell" class="ai__field">{{ fieldName(line) }}</span>
              <span role="cell" class="ai__before"><s>{{ value(line, 'before') }}</s></span>
              <span role="cell" class="ai__after">
                <VtSelect
                  v-if="line.status === 'unknown_person'"
                  size="sm"
                  :model-value="picks[line.i] ?? ''"
                  :options="[{ value: '', label: t('assistant.problem.person', { name: line.view.unknown_assignee ?? '' }) }, ...people]"
                  :aria-label="t('assistant.pickFor', { title: line.view.title ?? '' })"
                  data-testid="assistant-pick"
                  @update:model-value="(v) => pick(line, String(v))"
                />
                <template v-else>{{ value(line, 'after') }}</template>
              </span>
            </div>
          </div>

          <p v-if="!creates.length && !changes.length" class="ai__note" role="status">{{ t('assistant.nothing') }}</p>

          <p class="ai__note" :class="{ 'is-info': creates.length }" data-testid="assistant-note">
            <VtIcon name="info" :size="14" aria-hidden="true" />
            <span>
              <template v-if="forbidden">{{ t('assistant.skipped.forbidden', { count: forbidden }) }} </template>
              <template v-if="unusable">{{ t('assistant.skipped.unusable', { count: unusable }) }} </template>
              {{ t('assistant.warning') }}
            </span>
          </p>
        </template>
      </template>
      <p v-else class="ai__busy">{{ t('project.loading') }}</p>
    </div>
    <template #footer>
      <div class="ai__foot" :class="{ 'is-phone': isPhone }">
        <VtButton v-if="plan" variant="ghost" icon="edit" data-testid="assistant-refine" @click="refine">{{ ready ? t('assistant.refine') : '' }}</VtButton>
        <span class="ai__spacer" />
        <VtButton variant="ghost" data-testid="assistant-cancel" @click="emit('close')">{{ t('actions.cancel') }}</VtButton>
        <VtButton v-if="plan" icon="check" :loading="applying" :disabled="kept.length === 0" data-testid="assistant-apply" @click="apply">{{ t('assistant.applyCount', { count: kept.length }) }}</VtButton>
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
.ai__prompt-foot,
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
/* Phones: Apply takes the whole last row (DE / RU labels are long). */
.ai__foot.is-phone > :last-child {
  flex: 1 1 100%;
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
.ai__prompt {
  display: grid;
  gap: var(--vt-space-2);
  padding: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
  border: 1px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
}
.ai__prompt :deep(textarea) {
  border: 0;
  background: transparent;
  padding: 0;
  resize: vertical;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m);
}
.ai__hint,
.ai__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.ai__busy {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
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
.ai__pick {
  min-width: calc(var(--vt-space-14) * 2.5);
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
.ai.is-phone .ai__hint {
  display: none;
}
</style>
