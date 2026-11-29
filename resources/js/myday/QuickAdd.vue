<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { VtIcon, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { shortDate } from '@/project/dates'
import { myDayApi, type QuickToken } from './api'
import { pieces, tokenBefore } from './quickAdd'
import { rangeLabel } from '@/tasklevel/kinds'
import type { TaskPayload } from '@/project/api'

/**
 * Quick add (Figma 112:736 / 112:1916, UI/UX 5.2): type a title; recognised words (date, #project,
 * @person, !) turn into highlighted chips while typing — the server's QuickAddParser decides, so
 * the rules live in one place. Backspace right after a chip turns it back into text. Enter adds and
 * stays; ⌘/Ctrl+Enter adds and opens the task; Esc closes and keeps the draft for the session.
 */
const props = defineProps<{ slug: string; locale: string; today: string; people: Record<string, string>; projects: Record<string, string>; autofocus?: boolean }>()
const emit = defineEmits<{ added: [task: TaskPayload, open: boolean]; close: [] }>()
const { t } = useI18n()
const { toast } = useToast()

const DRAFT = `vt-quickadd-draft:${props.slug}`
const readDraft = () => {
  try {
    return sessionStorage.getItem(DRAFT) ?? ''
  } catch {
    return ''
  }
}
const text = ref(readDraft())
const literal = ref<string[]>([])
const tokens = ref<QuickToken[]>([])
const parsedFor = ref('')
// What a parse answered for: the text and the words kept as text (a revert re-parses).
const keyOf = () => JSON.stringify([text.value, literal.value])
const busy = ref(false)
const input = ref<HTMLInputElement>()
const mirror = ref<HTMLElement>()

// Only tokens parsed from exactly this text and literal list are shown: a stale answer never paints
// the wrong word. The server trims the line (TrimStrings), so its offsets start after leading spaces.
const shown = computed<QuickToken[]>(() => {
  if (parsedFor.value !== keyOf()) return []
  const lead = Array.from(/^\s*/u.exec(text.value)?.[0] ?? '').length
  return tokens.value.map((token) => ({ ...token, start: token.start + lead, end: token.end + lead }))
})
const announced = computed(() => (shown.value.length > 0 ? t('myDay.quickAdd.recognisedCount', { count: shown.value.length }) : ''))
const parts = computed(() => pieces(text.value, shown.value))

let timer: ReturnType<typeof setTimeout> | undefined
let request = 0
watch([text, literal], () => {
  try {
    sessionStorage.setItem(DRAFT, text.value)
  } catch {
    // private mode: the draft is a convenience only
  }
  clearTimeout(timer)
  if (text.value.trim() === '') {
    tokens.value = []
    parsedFor.value = keyOf()
    return
  }
  timer = setTimeout(async () => {
    const mine = ++request
    const sent = keyOf()
    try {
      const { data } = await myDayApi.parse(props.slug, text.value, [...literal.value])
      if (mine === request) {
        tokens.value = data.tokens
        parsedFor.value = sent
      }
    } catch {
      // A preview only: without it the line is added as typed and parsed on the server anyway.
    }
  }, 120)
}, { deep: true, immediate: true })
onBeforeUnmount(() => clearTimeout(timer))

function onScroll() {
  if (mirror.value && input.value) mirror.value.scrollLeft = input.value.scrollLeft
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Backspace' && input.value && input.value.selectionStart === input.value.selectionEnd) {
    const token = tokenBefore(text.value, input.value.selectionStart ?? 0, shown.value)
    if (token) {
      event.preventDefault()
      literal.value = [...literal.value, token.text]
      return
    }
  }
  if (event.key === 'Enter') {
    event.preventDefault()
    void add(event.metaKey || event.ctrlKey)
  } else if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
  }
}

async function add(open: boolean) {
  const value = text.value.trim()
  if (value === '' || busy.value) return
  busy.value = true
  try {
    const { data } = await myDayApi.quickAdd(props.slug, value, literal.value)
    text.value = ''
    literal.value = []
    tokens.value = []
    emit('added', data, open)
    toast({ variant: 'success', title: t('myDay.quickAdd.added', { title: data.title }) })
    await nextTick()
    input.value?.focus()
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.status === 422 ? t('myDay.quickAdd.needsTitle') : t('toast.saveFailed') })
  } finally {
    busy.value = false
  }
}

function revert(token: QuickToken) {
  literal.value = [...literal.value, token.text]
  input.value?.focus()
}

function chipLabel(token: QuickToken): string {
  // M6.2 T4: a range ("Mar 3–7") shows as "Mar 3 → Mar 7".
  if (token.type === 'due' && token.range_start) return rangeLabel(token.range_start, token.value, props.locale)
  if (token.type === 'due') return token.value === props.today ? t('project.due.today') : shortDate(token.value, props.locale)
  if (token.type === 'project') return props.projects[token.value] ?? token.text
  if (token.type === 'assignee') return props.people[token.value] ?? token.text
  return t(`project.priority.${token.value}`)
}
const icon = { due: 'calendar', project: 'hash', assignee: 'user', priority: 'flag' } as const

function focus() {
  input.value?.focus()
}
defineExpose({ focus })
</script>

<template>
  <div class="quick" :class="{ 'is-busy': busy }">
    <VtIcon name="plus" :size="16" class="quick__plus" />
    <div class="quick__field">
      <div ref="mirror" class="quick__mirror" aria-hidden="true">
        <template v-for="(part, i) in parts" :key="i"><mark v-if="part.token" class="mark" :data-type="part.token.type">{{ part.text }}</mark><span v-else>{{ part.text }}</span></template>
      </div>
      <input
        ref="input"
        v-model="text"
        class="quick__input"
        maxlength="1000"
        :autofocus="autofocus"
        :placeholder="t('myDay.quickAdd.placeholder')"
        :aria-label="t('myDay.quickAdd.label')"
        aria-describedby="quick-add-hint"
        @keydown="onKeydown"
        @scroll="onScroll"
      />
    </div>
    <ul v-if="shown.length > 0" class="quick__chips" :aria-label="t('myDay.quickAdd.recognised')">
      <li v-for="token in shown" :key="`${token.type}-${token.start}`">
        <button type="button" class="chip" :data-type="token.type" :title="t('myDay.quickAdd.revert', { text: token.text })" :aria-label="t('myDay.quickAdd.revert', { text: token.text })" @click="revert(token)">
          <VtIcon :name="icon[token.type]" :size="12" />{{ chipLabel(token) }}<VtIcon name="x" :size="10" />
        </button>
      </li>
    </ul>
    <span class="sr" aria-live="polite">{{ announced }}</span>
    <span id="quick-add-hint" class="quick__hint">{{ t('myDay.quickAdd.hint') }}</span>
  </div>
</template>

<style scoped>
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.quick {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3) var(--vt-space-4);
  border: 1px solid var(--vt-accent-line);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
  box-shadow: var(--vt-glow-accent);
}
.quick__plus {
  color: var(--vt-text-secondary);
}
.quick__field {
  position: relative;
  flex: 1;
  min-width: calc(var(--vt-space-14) * 4);
}
.quick__mirror,
.quick__input {
  box-sizing: border-box;
  width: 100%;
  padding: var(--vt-space-1) 0;
  font: var(--vt-type-body-m);
  white-space: pre;
}
.quick__mirror {
  position: absolute;
  inset: 0;
  overflow: hidden;
  color: var(--vt-text-primary);
  pointer-events: none;
}
.quick__input {
  position: relative;
  border: 0;
  background: transparent;
  color: transparent;
  caret-color: var(--vt-text-primary);
  outline: none;
}
.quick__input::placeholder {
  color: var(--vt-text-tertiary);
}
.mark {
  border-radius: var(--vt-radius-sm);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
}
.mark[data-type='project'] {
  background: var(--vt-status-success-soft);
  color: var(--vt-status-success);
}
.mark[data-type='priority'] {
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
}
.quick__chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.chip {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  padding: calc(var(--vt-space-1) / 2) var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
  font: var(--vt-type-caption);
  cursor: pointer;
}
.chip[data-type='project'] {
  background: var(--vt-status-success-soft);
  color: var(--vt-status-success);
}
.chip[data-type='priority'] {
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
}
.chip:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.quick__hint {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
