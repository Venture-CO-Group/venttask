<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { VtAvatar, VtIcon, VtMenu, VtPopover, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { loadNamespace, useI18n } from '@/i18n'
import { isTyping } from '@/composables/useHotkeys'
import AssigneesField from './cells/AssigneesField.vue'
import { assigneesOf, isAssignee } from './assignees'
import DuePicker from './cells/DuePicker.vue'
import { shortDate, utcToZoned } from './dates'
import { useTaskDetail } from './useTaskDetail'
import TaskExtras from '@/fields/TaskExtras.vue'
import TaskSchedule from './TaskSchedule.vue'
import type { ProjectApi, TaskPayload } from './api'
import type { Member, Priority, Section } from './types'
import TaskTimeline from '@/collab/TaskTimeline.vue'
import TaskAttachments from '@/files/TaskAttachments.vue'
import { inboxApi } from '@/inbox/api'
import RichTextView from '@/richtext/RichTextView.vue'
import TaskLead from '@/tasklevel/TaskLead.vue'
import ApprovalBadge from '@/tasklevel/ApprovalBadge.vue'
import { undoFor } from '@/tasklevel/approvalUndo'
import ReminderMenu from '@/tasklevel/ReminderMenu.vue'
import { useTaskLevel } from '@/tasklevel/useTaskLevel'
import { rangeLabel, reminderLabel, type Decision } from '@/tasklevel/kinds'
import { hasContent, type RichDoc } from '@/richtext/types'
import { crdtWorkspace } from '@/collab/crdt/flag'
import TaskTimeRows from '@/time/TaskTimeRows.vue'
import { openSaveTemplate } from '@/templates/dialogs'
import TaskTimeSection from '@/time/TaskTimeSection.vue'
import { useTaskTime } from '@/time/useTaskTime'
import { timer, useTimer } from '@/time/timer'
import { myWorkspaces, otherWorkspaces } from '@/tasklevel/copyWorkspace'
// M5.6 (spec 19): the editor (Tiptap/ProseMirror) loads only when a task is open.
const RichTextEditor = defineAsyncComponent(() => import('@/richtext/RichTextEditor.vue'))
// M7.11 (ADR-0024): the description edited together — Yjs and its session in their own lazy chunk,
// loaded only when the server's flag (venttask.features.crdt) is on.
const CrdtDescription = defineAsyncComponent(() => import('@/collab/crdt/CrdtDescription.vue'))
// M6.10 (Figma 153:25790): the line after the decision — its own chunk and words. The approval bar and
// the task-level dialogs are their own chunks too: only some tasks / clicks need them (My Day's budget).
const ApprovalOutcome = defineAsyncComponent(() => import('@/tasklevel/ApprovalOutcome.vue'))
const ApprovalBar = defineAsyncComponent(() => import('@/tasklevel/ApprovalBar.vue'))
const DuplicateDialog = defineAsyncComponent(() => import('@/tasklevel/DuplicateDialog.vue'))
// M7.13 (Figma 167:26646): its own chunk, with its messages (projectops), loaded when opened.
const CopyToWorkspaceDialog = defineAsyncComponent(() => import('@/tasklevel/CopyToWorkspaceDialog.vue'))
const FollowUpDialog = defineAsyncComponent(() => import('@/tasklevel/FollowUpDialog.vue'))
const ParentPicker = defineAsyncComponent(() => import('@/tasklevel/ParentPicker.vue'))
// M7.12 (ADR-0025): Claude's breakdown / summary card — its own chunk and words, loaded on the first ask.
const TaskAiPanel = defineAsyncComponent(() => import('@/assistant/TaskAiPanel.vue'))
// M7.14 (Figma 167:26650): the Claude project chip under the title — its own chunk.
const ClaudeProjectLink = defineAsyncComponent(() => import('@/claude/ClaudeProjectLink.vue'))

/**
 * Task detail panel (Figma 114:3248, UI/UX 5.6, spec 8.2): 620 px from the right; the view behind
 * stays visible under a 45 % veil and keeps scrolling. Its own URL (?task=), Esc closes, focus is
 * trapped while open and returns to where it came from. Every field saves at once.
 * Description, comments, attachments and activity come with M2; presence with M1.5.
 */
const props = defineProps<{
  taskId: string
  api: ProjectApi
  me: string
  members: Member[]
  projectId: string
  sections: Section[]
  projects: { id: string; name: string }[]
  today: string
  locale: string
  weekStart: number
  timeZone?: string
  /** Others looking at this task right now (presence). */
  viewers?: { sub: string; name: string }[]
  /** The workspace (comments live under it). */
  slug: string
  /** What this task waits on changed (the list's clock mark must follow). */
  onDependenciesSaved?: () => void
  /** Labels or a custom field value were saved (a function, so it still arrives if the panel closed meanwhile). */
  onExtrasSaved?: () => void
  /** Just created with “New task” (B5): the title is focused and selected, typing replaces it. */
  focusTitle?: boolean
  /** M6.2: tasks of the view changed (a copy, a conversion, an Undo) — a function, so an Undo after this panel closed still reaches the view. */
  onTasksChanged?: () => void
  /** M6.2: open another task (the copy; the original again after an Undo) — also after this panel closed. */
  onOpenTask?: (id: string) => void
  /** M6.2: opened from the context menu — this dialog or field is ready as soon as the task is there. */
  intent?: 'duplicate' | 'followUp' | 'subtask' | 'parent' | null
}>()
const emit = defineEmits<{ close: []; open: [id: string]; changed: [task: TaskPayload]; reload: []; intentDone: [] }>()
const { t } = useI18n()
const { toast } = useToast()

const detail = useTaskDetail(props.api, (task) => emit('changed', task), () => emit('reload'))
const task = detail.task
watch(() => props.taskId, (id) => void detail.open(id), { immediate: true })
// M6.2 part A: convert, approval decision, duplicate, follow-up, reminders.
const level = useTaskLevel(props.api, detail, {
  reload: () => (props.onTasksChanged ? props.onTasksChanged() : emit('reload')),
  open: (id) => (props.onOpenTask ? props.onOpenTask(id) : emit('open', id)),
  me: () => props.me,
})

// M6.4 T5: the task's time — estimate and logged rows, the time section, the stopwatch (T).
const time = useTaskTime(() => props.slug, computed(() => (detail.task.value ? detail.task.value.id : null)))
const stopwatch = useTimer()
const timerRunsHere = computed(() => !!task.value && timer.current?.task_id === task.value.id && !timer.current.elsewhere)
watch(() => task.value?.estimate_minutes, (minutes) => {
  if (time.summary.value) time.summary.value.estimate_minutes = minutes ?? null
})

const panel = ref<HTMLElement>()
const opener = typeof document !== 'undefined' ? (document.activeElement as HTMLElement | null) : null
// Esc closes the panel from anywhere (the veil lets clicks through to the view behind), unless
// someone else took the key or the person types in a field outside the panel.
function onDocumentKey(event: KeyboardEvent) {
  if (event.key !== 'Escape' || event.defaultPrevented || panel.value?.contains(event.target as Node)) return
  if (isTyping(event.target)) return
  emit('close')
}
onMounted(() => {
  if (!props.focusTitle) void nextTick(() => panel.value?.querySelector<HTMLElement>('.panel__close')?.focus())
  document.addEventListener('keydown', onDocumentKey)
})
onBeforeUnmount(() => {
  document.removeEventListener('keydown', onDocumentKey)
  if (opener?.isConnected) opener.focus()
})

// ---- keyboard: Esc, focus trap, 0–4 priority -------------------------------------------------
const PRIORITY_KEYS: Record<string, Priority> = { '1': 'urgent', '2': 'high', '3': 'medium', '4': 'low', '0': 'none' }
function onKeydown(event: KeyboardEvent) {
  if (event.defaultPrevented) return
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
    return
  }
  if (event.key === 'Tab' && panel.value) {
    // Closed pickers are not rendered, so everything matched here can take focus.
    const focusable = Array.from(panel.value.querySelectorAll<HTMLElement>('a[href], button:not([disabled]), input:not([disabled]):not([readonly]), [tabindex]:not([tabindex="-1"])'))
    const first = focusable[0]
    const last = focusable.at(-1)
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault()
      last?.focus()
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault()
      first?.focus()
    }
    return
  }
  // M6.4 T5 (dev note 2): T starts or stops my timer on the open task.
  if (event.code === 'KeyT' && !event.metaKey && !event.ctrlKey && !event.altKey && !event.shiftKey && !isTyping(event.target) && task.value && time.summary.value?.can_log) {
    event.preventDefault()
    void stopwatch.toggle(props.slug, { id: task.value.id, title: task.value.title })
    return
  }
  const priority = PRIORITY_KEYS[event.key]
  if (priority && !isTyping(event.target) && !event.metaKey && !event.ctrlKey && !event.altKey && task.value && canEdit.value) {
    event.preventDefault()
    void detail.update({ priority })
  }
}

// ---- derived ----------------------------------------------------------------------------------
const canEdit = computed(() => task.value?.role === 'admin' || task.value?.role === 'editor')
// M7.2a: a commenter who is any of the assignees may tick it off (spec 5.2, ADR-0027).
const canComplete = computed(() => canEdit.value || (task.value?.role === 'commenter' && isAssignee(task.value, props.me)))
const canComment = computed(() => task.value?.role === 'admin' || task.value?.role === 'editor' || task.value?.role === 'commenter')

// ---- description (spec 8.1): allowlisted Tiptap JSON, saved when leaving the editor ------------------
const people = computed(() => props.members.map((m) => ({ id: m.sub, label: m.name, guest: m.role === 'guest', away: m.away ?? null })))
const describing = ref(false)
// M7.11: edited together when the flag is on; the classic editor (save on blur, If-Match-Description)
// otherwise — and when the server says the feature is off for this subject after all.
const crdtHere = crdtWorkspace(props.slug)
const crdtOff = ref(false)
const shared = computed(() => crdtHere !== null && !crdtOff.value)
const description = ref<RichDoc | null>(null)
function editDescription() {
  description.value = (task.value?.description as RichDoc | null | undefined) ?? null
  describing.value = true
}
function onDescriptionClick(event: MouseEvent) {
  if ((event.target as HTMLElement).closest('a, button')) return
  editDescription()
}
function saveDescription() {
  describing.value = false
  const next = description.value && hasContent(description.value) ? description.value : null
  if (JSON.stringify(next) === JSON.stringify(task.value?.description ?? null)) return
  void detail.update({ description: next })
}
const timeline = ref<InstanceType<typeof TaskTimeline>>()

// Following (spec 8.1): its Inbox lines reach me. Shown at once, back on a refusal.
async function toggleFollow() {
  if (!task.value) return
  const before = !!task.value.following
  task.value.following = !before
  try {
    await inboxApi.follow(props.slug, task.value.id, !before)
  } catch {
    if (task.value) task.value.following = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
const attachments = ref<InstanceType<typeof TaskAttachments>>()
const extras = ref<InstanceType<typeof TaskExtras>>()
const schedule = ref<InstanceType<typeof TaskSchedule>>()

// A saved change of the task (mine or a re-read of theirs) is a new line of its timeline.
watch(() => task.value?.version, (now, before) => {
  if (now && before && now > before) void timeline.value?.reload()
})
const inThisProject = computed(() => !task.value?.parent_id && (task.value?.projects ?? []).some((p) => p.project_id === props.projectId))
const here = computed(() => task.value?.projects?.find((p) => p.project_id === props.projectId) ?? task.value?.projects?.[0] ?? null)
const assignee = computed(() => props.members.find((m) => m.sub === task.value?.assignee_sub) ?? null)
const dueLabel = computed(() => {
  const v = task.value
  if (!v) return ''
  const z = v.due_at ? utcToZoned(v.due_at, props.timeZone) : null
  const day = v.due_on ?? z?.date
  if (!day) return ''
  const date = shortDate(day, props.locale)
  if (!v.due_at) return day === props.today ? t('project.panel.todayWith', { date }) : date
  const time = new Intl.DateTimeFormat(props.locale, { hour: 'numeric', minute: '2-digit', timeZone: props.timeZone }).format(new Date(v.due_at))
  return day === props.today ? t('project.panel.todayAt', { date, time }) : t('project.panel.dateAt', { date, time })
})
const otherProjects = computed(() => props.projects.filter((p) => !(task.value?.projects ?? []).some((x) => x.project_id === p.id)))
const subDone = computed(() => detail.subtasks.value.filter((s) => s.completed).length)

const priorityItems = computed<VtMenuItem[]>(() => (['urgent', 'high', 'medium', 'low', 'none'] as Priority[]).map((p, i) => ({ key: p, label: t(`project.priority.${p}`), description: String(i === 4 ? 0 : i + 1) })))
// M6.2: "Convert to", Duplicate (⌘D), Follow-up — part B puts the same actions in the context menu.
const convertItems = computed<VtMenuItem[]>(() => {
  const v = task.value
  if (!v || !canEdit.value) return []
  const kind = v.type ?? 'task'
  return [
    ...(['task', 'milestone', 'approval'] as const)
      .filter((to) => to !== kind || (to === 'task' && !!v.parent_id))
      .map((to) => ({ key: `convert:${to}`, label: t(to === 'task' && v.parent_id ? 'tasklevel.convert.toTopLevel' : `tasklevel.convert.to.${to}`) })),
    { key: 'convert:subtask', label: t('tasklevel.convert.to.subtask') },
  ]
})
const isGuest = computed(() => props.members.find((m) => m.sub === props.me)?.role === 'guest')
const workspaces = myWorkspaces()
const copyWorkspaceItem = computed<VtMenuItem>(() => otherWorkspaces(workspaces.value, props.slug).length > 0
  ? { key: 'copyWorkspace', label: t('tasklevel.copyWorkspace.menu') }
  : { key: 'copyWorkspace', label: t('tasklevel.copyWorkspace.menu'), description: t('tasklevel.copyWorkspace.onlyOne'), disabled: true })
// M7.12: the shell's shared `ai` — the workspace has AI on and I am not a guest (the server decides).
const page = (() => {
  try {
    return usePage<{ shell?: { ai?: boolean } | null }>()
  } catch {
    return null
  }
})()
// The shell's `ai` is the OPEN workspace's switch: a task of another workspace (opened from a
// cross-workspace list) gets no AI entries rather than a card that says "turned off" (review NIT).
const aiOn = computed(() => page?.props?.shell?.ai === true && !isGuest.value && (page?.url ?? '').startsWith(`/w/${props.slug}/`))
const aiMode = ref<'breakdown' | 'summary' | null>(null)
// The menu entries' words live in the lazy `assistant` namespace: the entries appear once it is there
// (the catalogue is not reactive, so this flag is what re-renders them).
const aiWords = ref(false)
watch([aiOn, isGuest], ([on, guest]) => {
  if (on || guest) void loadNamespace('assistant').then(() => (aiWords.value = true)).catch(() => undefined)
}, { immediate: true })
const isAdmin = computed(() => ['owner', 'admin'].includes(props.members.find((m) => m.sub === props.me)?.role ?? ''))
// Break down needs the right to add subtasks; Summarize is for anyone who sees the task.
const aiItems = computed<VtMenuItem[]>(() => (aiOn.value && aiWords.value ? [...(canEdit.value ? [{ key: 'ai:breakdown', label: t('assistant.taskai.menu.breakdown') }] : []), { key: 'ai:summary', label: t('assistant.taskai.menu.summarize') }] : []))
// The guests' menu says so once (Figma 167:26642, "Guest · no AI entries"): a muted, disabled line.
const aiGuestItems = computed<VtMenuItem[]>(() => (isGuest.value && aiWords.value ? [{ key: 'ai:guest', label: t('assistant.taskai.menu.guest'), disabled: true }] : []))
const menuItems = computed<VtMenuItem[]>(() => [
  ...aiItems.value,
  { key: 'copy', label: t('project.panel.copyLink') },
  ...(canEdit.value ? [{ key: 'duplicate', label: t('tasklevel.duplicate.menu'), description: '⌘D' }] : []),
  // M6.10 (Figma 156:26272): "Save as template…" — anyone but a guest.
  ...(isGuest.value ? [] : [{ key: 'template', label: t('templates.taskMenu.saveAsTemplate') }]),
  ...(canEdit.value ? [{ key: 'followUp', label: t('tasklevel.followUp.menu') }] : []),
  // M7.13 (Figma 167:26646 dev note 1): anyone but a guest who sees it; with one workspace only, disabled with the reason.
  ...(isGuest.value ? [] : [copyWorkspaceItem.value]),
  ...convertItems.value,
  // Moving between sections only for a task of this project (not a subtask, not one opened from a link elsewhere).
  ...(canEdit.value && inThisProject.value ? props.sections.filter((s) => s.id !== here.value?.section_id).map((s) => ({ key: `move:${s.id}`, label: t('project.panel.moveTo', { section: s.name }) })) : []),
  ...(canEdit.value ? [{ key: 'delete', label: t('project.bulk.delete'), danger: true }] : []),
  ...aiGuestItems.value,
])

// ---- editing ----------------------------------------------------------------------------------
const title = ref('')
const titleInput = ref<HTMLInputElement>()
const typingTitle = () => document.activeElement === titleInput.value && title.value !== (task.value?.title ?? '')
// Someone else's new title never overwrites what I am typing (my edit is kept, and saved on blur).
watch(() => task.value?.title, (v) => {
  if (!typingTitle()) title.value = v ?? ''
}, { immediate: true })

/** A realtime change of this task or one of its subtasks (ADR-0012). */
function remote(change: { id: string; actor: string; change?: string }) {
  if (change.id !== props.taskId && !detail.subtasks.value.some((s) => s.id === change.id)) return
  // The conversation changed: the timeline reads itself again (the task's fields did not move).
  if ((change as { change?: string }).change?.startsWith('comment_')) return void timeline.value?.reload()
  if ((change as { change?: string }).change?.startsWith('fields_')) {
    void extras.value?.reload()
    return void timeline.value?.reload()
  }
  if ((change as { change?: string }).change?.startsWith('file_')) {
    void attachments.value?.reload()
    return void timeline.value?.reload()
  }
  // No actor: my own waiting changes were just sent (offline sync) — read it again, quietly.
  if (!change.actor) return void detail.open(props.taskId)
  const name = props.members.find((m) => m.sub === change.actor)?.name ?? t('realtime.someone')
  void schedule.value?.reload()
  void detail.refresh(name, typingTitle())
}
defineExpose({ remote })
// B5 (Figma 131:13615): a new task's title is focused and selected as soon as the task is there.
if (props.focusTitle) {
  const stop = watch(task, async (loaded) => {
    if (!loaded) return
    stop()
    await nextTick()
    titleInput.value?.focus()
    titleInput.value?.select()
  }, { immediate: true })
}
function titleKey(event: KeyboardEvent) {
  // Esc keeps the title and leaves the field (saving what was typed); the panel stays open.
  event.preventDefault()
  event.stopPropagation()
  titleInput.value?.blur()
}
function saveTitle() {
  const value = title.value.trim()
  if (!task.value || value === task.value.title) return
  if (value === '') {
    title.value = task.value.title
    return
  }
  void detail.update({ title: value })
}

// M7.2a: the whole ordered list (the field warns about someone out of office itself, M6.1).
function setAssignees(list: string[]) {
  void detail.setAssignees(list)
}
const dueOpen = ref(false)
const projectOpen = ref(false)
const newSubtask = ref('')

/**
 * Closing the Claude card (Discard, ×, Esc, after Apply / Insert) removes the focused element: give the
 * focus back to an entry point — ✨, else the ··· trigger — so a keyboard user keeps their place.
 */
async function closeAi() {
  aiMode.value = null
  await nextTick()
  const opener = document.querySelector<HTMLElement>('[data-testid="task-ai-menu"]')
    ?? document.querySelector<HTMLElement>('[data-testid="task-more"]')
  opener?.focus()
}

async function onMenu(item: VtMenuItem) {
  if (item.key === 'ai:breakdown' || item.key === 'ai:summary') {
    aiMode.value = null
    await nextTick()
    aiMode.value = item.key === 'ai:breakdown' ? 'breakdown' : 'summary'
  } else if (item.key === 'copy') {
    try {
      await navigator.clipboard.writeText(window.location.href)
      toast({ variant: 'success', title: t('project.panel.linkCopied') })
    } catch {
      toast({ variant: 'error', title: t('project.panel.linkNotCopied') })
    }
  } else if (item.key.startsWith('move:') && task.value) {
    if (await detail.moveTo(props.projectId, item.key.slice(5))) toast({ variant: 'success', title: t('project.panel.movedTo', { section: props.sections.find((s) => s.id === item.key.slice(5))?.name ?? '' }) })
  } else if (item.key === 'delete') {
    if (await detail.remove()) emit('close')
  } else if (item.key === 'duplicate') {
    duplicateOpen.value = true
  } else if (item.key === 'copyWorkspace') {
    copyWorkspaceOpen.value = true
  } else if (item.key === 'template' && task.value) {
    openSaveTemplate('task', task.value.id, task.value.title, { projectId: inThisProject.value ? props.projectId : null, projectName: props.projects.find((p) => p.id === props.projectId)?.name ?? null, due: task.value.due_on ?? null })
  } else if (item.key === 'followUp') {
    followUpOpen.value = true
  } else if (item.key === 'convert:subtask') {
    parentOpen.value = true
  } else if (item.key.startsWith('convert:')) {
    void level.convert(item.key.slice(8) as 'task' | 'milestone' | 'approval')
  }
}

// ---- M6.2 part A ------------------------------------------------------------------------------
const duplicateOpen = ref(false)
const copyWorkspaceOpen = ref(false)
const followUpOpen = ref(false)
const parentOpen = ref(false)
const reminderOpen = ref(false)
const deciding = ref(false)
const isApproval = computed(() => task.value?.type === 'approval')
// Figma 138:18792: the assignee decides in the bar; "Mark complete" in the header gives way to it.
// Owner decision (M7.2a): any of the assignees decides; the first decision counts.
const decidesHere = computed(() => isApproval.value && isAssignee(task.value, props.me) && canComplete.value)
const requester = computed(() => props.members.find((m) => m.sub === task.value?.created_by)?.name ?? null)
async function decide(decision: Decision, comment: string) {
  deciding.value = true
  try {
    await level.decide(decision, comment || undefined)
  } finally {
    deciding.value = false
  }
}
async function duplicate(name: string, include: Record<string, boolean>) {
  if (await level.duplicate(name, include)) duplicateOpen.value = false
}
async function followUp(body: Record<string, unknown>, completeOriginal: boolean) {
  if (await level.followUp(body, completeOriginal)) followUpOpen.value = false
}
async function pickParent(parentId: string) {
  parentOpen.value = false
  await level.convert('subtask', parentId)
}
function remind(at: string) {
  reminderOpen.value = false
  void level.remind(at)
}
const rangeText = computed(() => {
  const v = task.value
  const due = v?.due_on ?? (v?.due_at ? utcToZoned(v.due_at, props.timeZone).date : null)
  return v?.start_on && due && v.start_on < due ? rangeLabel(v.start_on, due, props.locale) : null
})
function onPanelKey(event: KeyboardEvent) {
  // ⌘D / Ctrl+D (Figma 139:19635): duplicate the open task.
  if ((event.metaKey || event.ctrlKey) && !event.shiftKey && !event.altKey && event.key.toLowerCase() === 'd' && canEdit.value && !isTyping(event.target)) {
    event.preventDefault()
    duplicateOpen.value = true
  }
}

// M6.2: the context menu's Duplicate…, Create follow-up task, Subtask of…, Add subtask.
const subtaskInput = ref<HTMLInputElement>()
watch([task, () => props.intent], async ([loaded, intent]) => {
  if (!loaded || !intent) return
  if (intent === 'duplicate') duplicateOpen.value = true
  else if (intent === 'followUp') followUpOpen.value = true
  else if (intent === 'parent') parentOpen.value = true
  else if (intent === 'subtask') {
    await nextTick()
    subtaskInput.value?.scrollIntoView?.({ block: 'center' })
    subtaskInput.value?.focus()
  }
  emit('intentDone')
}, { immediate: true })

/** Subtasks were added by Claude (or taken back by Undo): read them the way a change of theirs is read. */
function refreshSubtasks() {
  void detail.open(props.taskId).then(() => props.onTasksChanged?.())
}

function addSubtask() {
  const value = newSubtask.value.trim()
  if (value === '') return
  newSubtask.value = ''
  void detail.addSubtask(value)
}
</script>

<template>
  <div class="veil" aria-hidden="true" />
  <aside
    ref="panel"
    class="panel"
    role="dialog"
    aria-modal="false"
    :aria-label="task?.title ?? t('project.panel.label')"
    @keydown="onKeydown($event); onPanelKey($event)"
  >
    <header class="panel__head">
      <button
        v-if="task && !decidesHere"
        type="button"
        class="panel__complete"
        :class="{ 'is-done': task.completed }"
        :disabled="!canComplete"
        :aria-pressed="task.completed"
        @click="detail.update({ completed: !task.completed })"
      >
        <VtIcon name="check" :size="14" />{{ task.completed ? t('project.panel.completed') : t('project.panel.markComplete') }}
      </button>
      <span v-if="here" class="panel__crumb">
        <span class="dot" aria-hidden="true" />{{ here.project_name }}<template v-if="here.section_name"> › {{ here.section_name }}</template>
      </span>
      <span class="panel__spacer" />
      <span v-if="viewers?.length" class="panel__viewers" role="group" :aria-label="t('realtime.alsoHere')">
        <VtAvatar v-for="v in viewers" :key="v.sub" :name="v.name" size="xs" :title="v.name" :alt="v.name" />
      </span>
      <VtMenu v-if="task && aiItems.length" :items="aiItems" :label="t('assistant.taskai.menu.label')" align="end" @select="onMenu">
        <template #trigger="slot"><button type="button" class="icon" v-bind="slot" :aria-label="t('assistant.taskai.menu.label')" :title="t('assistant.taskai.menu.label')" data-testid="task-ai-menu"><VtIcon name="sparkle" :size="16" /></button></template>
      </VtMenu>
      <VtMenu v-if="task" :items="menuItems" :label="t('project.panel.more')" align="end" @select="onMenu">
        <template #trigger="slot"><button type="button" class="icon" v-bind="slot" :aria-label="t('project.panel.more')" data-testid="task-more"><VtIcon name="more" :size="16" /></button></template>
      </VtMenu>
      <button v-if="task" type="button" class="icon" :aria-pressed="!!task.following" :aria-label="t(task.following ? 'inbox.unfollow' : 'inbox.follow')" :title="t(task.following ? 'inbox.unfollow' : 'inbox.follow')" @click="toggleFollow"><VtIcon :name="task.following ? 'eye' : 'eye-off'" :size="16" /></button>
      <button type="button" class="icon panel__close" :aria-label="t('project.panel.close')" @click="emit('close')"><VtIcon name="x" :size="16" /></button>
    </header>

    <p v-if="detail.loading.value && !task" class="panel__state">{{ t('project.loading') }}</p>
    <p v-else-if="detail.missing.value" class="panel__state">{{ t('project.panel.missing') }}</p>

    <div v-else-if="task" class="panel__body">
      <div class="panel__title">
        <TaskLead
          :task="task"
          size="lg"
          :disabled="!canComplete"
          @toggle="detail.update({ completed: !task.completed })"
          @decide="panel?.querySelector<HTMLElement>('[data-testid=approval-approve]')?.focus()"
        />
        <input
          ref="titleInput"
          v-model="title"
          class="panel__titleinput"
          maxlength="500"
          :readonly="!canEdit"
          :aria-label="t('project.panel.title')"
          @keydown.enter.prevent="($event.target as HTMLInputElement).blur()"
          @keydown.esc="titleKey"
          @blur="saveTitle"
        />
      </div>
      <div class="panel__claude"><ClaudeProjectLink :key="task.id" :slug="slug" subject-type="task" :subject-id="task.id" :backlink="`/w/${slug}?task=${task.id}`" /></div>
      <TaskAiPanel
        v-if="aiMode"
        :key="aiMode"
        :mode="aiMode"
        :task-id="task.id"
        :slug="slug"
        :locale="locale"
        :time-zone="timeZone"
        :is-admin="isAdmin"
        :on-changed="refreshSubtasks"
        :on-inserted="() => timeline?.reload()"
        @close="closeAi"
      />
      <p v-if="isApproval || task.type === 'milestone'" class="panel__kind">
        <span class="panel__kindname">{{ t(`tasklevel.type.${task.type}`) }}</span>
        <ApprovalBadge v-if="isApproval" :task="task" :me="me" data-testid="approval-badge" />
      </p>
      <ApprovalBar v-if="decidesHere && task.approval_status === 'pending'" :requester="requester" :due="dueLabel || null" :busy="deciding" @decide="decide" />
      <ApprovalOutcome
        v-else-if="isApproval && task.approval_status && task.approval_status !== 'pending' && task.approval_decided_by"
        :task="task"
        :me="me"
        :decider="members.find((m) => m.sub === task?.approval_decided_by)?.name ?? null"
        :locale="locale"
        :time-zone="timeZone"
        :can-undo="task.approval_decided_by === me && !!undoFor(task.id)"
        :can-ask-again="!isAssignee(task, me) && (task.approval_status === 'rejected' || task.approval_status === 'changes_requested') && (canEdit || (task.created_by === me && task.role !== 'viewer'))"
        :busy="deciding"
        @undo="level.takeBack(undoFor(task.id) ?? '')"
        @ask-again="level.askAgain()"
      />
      <p v-if="task.follow_up" class="panel__followup" data-testid="follow-up-of">
        <VtIcon name="repeat" :size="14" />
        <button v-if="task.follow_up.id" type="button" class="panel__followlink" @click="emit('open', task.follow_up.id!)">{{ t('tasklevel.followUp.of', { title: task.follow_up.title ?? '' }) }}</button>
        <span v-else>{{ t('tasklevel.followUp.ofRestricted') }}</span>
      </p>

      <dl class="fields">
        <dt><VtIcon name="user" :size="14" /><span class="fields__label">{{ t('project.assignees.field') }}</span></dt>
        <dd>
          <AssigneesField :assignees="assigneesOf(task)" :members="members" :me="me" :can-edit="canEdit" :task-title="task.title" :projects="task.projects" @change="setAssignees" />
        </dd>

        <dt><VtIcon name="calendar" :size="14" /><span class="fields__label">{{ t('project.column.due') }}</span></dt>
        <dd>
          <VtPopover v-if="canEdit" v-model:open="dueOpen" :label="t('project.due.pick', { title: task.title })">
            <template #trigger><span class="value" :class="{ 'is-empty': !dueLabel, 'is-range': !!rangeText }" :title="rangeText ?? dueLabel ?? undefined">{{ rangeText ?? (dueLabel || t('project.due.none')) }}</span></template>
            <DuePicker :due-on="task.due_on" :due-at="task.due_at" :start-on="task.start_on" :today="today" :locale="locale" :week-start="weekStart" :time-zone="timeZone" @change="(c) => detail.update(c)" />
          </VtPopover>
          <span v-else class="value">{{ rangeText ?? (dueLabel || t('project.due.none')) }}</span>
          <span v-if="task.start_on && !rangeText" class="meta">{{ t('project.panel.startsOn', { date: shortDate(task.start_on, locale) }) }}</span>
          <VtPopover v-model:open="reminderOpen" :label="t('tasklevel.reminder.add', { title: task.title })" placement="bottom-end">
            <template #trigger><span class="bell" data-testid="reminder-button" :title="t('tasklevel.reminder.add', { title: task.title })"><VtIcon name="bell" :size="14" /><span class="sr">{{ t('tasklevel.reminder.add', { title: task.title }) }}</span></span></template>
            <ReminderMenu :today="today" :locale="locale" :time-zone="timeZone" @remind="remind" />
          </VtPopover>
          <span v-for="r in task.reminders ?? []" :key="r.id" class="reminder" data-testid="reminder-chip">
            <VtIcon name="bell" :size="12" />{{ reminderLabel(r.remind_at, today, locale, t, timeZone) }}
            <button type="button" class="chip__x" :aria-label="t('tasklevel.reminder.remove', { when: reminderLabel(r.remind_at, today, locale, t, timeZone) })" @click="level.forget(r)"><VtIcon name="x" :size="12" /></button>
          </span>
        </dd>

        <dt><VtIcon name="flag" :size="14" /><span class="fields__label">{{ t('project.column.priority') }}</span></dt>
        <dd>
          <VtMenu v-if="canEdit" :items="priorityItems" :label="t('project.priority.pick', { title: task.title })" @select="(item) => detail.update({ priority: item.key })">
            <template #trigger="slot"><button type="button" class="value" :data-priority="task.priority" v-bind="slot">{{ t(`project.priority.${task.priority}`) }}</button></template>
          </VtMenu>
          <span v-else class="value" :data-priority="task.priority">{{ t(`project.priority.${task.priority}`) }}</span>
        </dd>

        <TaskTimeRows
          :estimate="task.estimate_minutes ?? null"
          :summary="time.summary.value"
          :can-edit="canEdit"
          :running="timerRunsHere"
          :title="task.title"
          @estimate="(minutes) => detail.update({ estimate_minutes: minutes })"
        />

        <TaskSchedule
          ref="schedule"
          :slug="slug"
          :task-id="task.id"
          :project-id="projectId"
          :recurrence="task.recurrence ?? null"
          :base-date="task.due_on ?? (task.due_at ? task.due_at.slice(0, 10) : today)"
          :is-subtask="!!task.parent_id"
          :can-edit="canEdit"
          :locale="locale"
          :on-dependencies-saved="onDependenciesSaved"
          @repeat="(rule) => detail.update({ recurrence: rule })"
        />
        <TaskExtras ref="extras" :slug="slug" :task-id="task.id" :can-edit="canEdit" :members="members" :locale="locale" :versioned="detail.versioned" @changed="timeline?.reload()" :on-saved="onExtrasSaved" />

        <dt><VtIcon name="folder" :size="14" /><span class="fields__label">{{ t('project.panel.projects') }}</span></dt>
        <dd class="projects">
          <span v-for="p in task.projects ?? []" :key="p.project_id" class="chip">
            {{ p.project_name }}<template v-if="p.section_name"> · {{ p.section_name }}</template>
            <button v-if="canEdit" type="button" class="chip__x" :aria-label="t('project.panel.removeFrom', { project: p.project_name ?? '' })" @click="detail.removeFromProject(p.project_id)"><VtIcon name="x" :size="12" /></button>
          </span>
          <VtPopover v-if="canEdit && !task.parent_id && otherProjects.length > 0" v-model:open="projectOpen" :label="t('project.panel.addToProject')">
            <template #trigger><span class="chip chip--add"><VtIcon name="plus" :size="12" /><span class="sr">{{ t('project.panel.addToProject') }}</span></span></template>
            <ul class="list">
              <li v-for="p in otherProjects" :key="p.id"><button type="button" class="list__item" @click="projectOpen = false; detail.addToProject(p.id, null)">{{ p.name }}</button></li>
            </ul>
          </VtPopover>
        </dd>

        <!-- M6.10 (Figma 159:26464, dev note 4): sent with a public form — the form (a link for who
             manages it; "(deleted)" as plain text once gone) and the submitter, to members only. -->
        <template v-if="task.submission">
          <dt><VtIcon name="clipboard" :size="14" /><span class="fields__label">{{ t('forms.source') }}</span></dt>
          <dd class="panel__source" data-testid="task-submission">
            <a v-if="task.submission.form_id" class="panel__source-link" :href="`/w/${slug}/p/${task.submission.project_id}/forms?form=${task.submission.form_id}`" :title="t('forms.openForm', { form: task.submission.form })">
              <span>{{ t('forms.via', { form: task.submission.form }) }}</span><VtIcon name="external" :size="12" />
            </a>
            <span v-else>{{ t(task.submission.deleted ? 'forms.viaDeleted' : 'forms.via', { form: task.submission.form }) }}</span>
          </dd>
          <template v-if="task.submission.email || task.submission.erased">
            <dt><VtIcon name="mail" :size="14" /><span class="fields__label">{{ t('forms.submitter') }}</span></dt>
            <dd class="panel__source" data-testid="task-submitter">
              <span v-if="task.submission.email">{{ task.submission.name ? t('forms.submitterNamed', { name: task.submission.name, email: task.submission.email }) : task.submission.email }}</span>
              <span v-else class="panel__source-muted">{{ t('forms.erased') }}</span>
            </dd>
          </template>
        </template>
      </dl>

      <section class="desc" :aria-label="t('collab.description.label')">
        <CrdtDescription v-if="shared && crdtHere" :key="task.id" :workspace="crdtHere" :task-id="task.id" :me="me" :people="people" @close="emit('close')" @unavailable="crdtOff = true" />
        <template v-else>
        <h3 class="desc__head">{{ t('collab.description.label') }}</h3>
        <RichTextEditor v-if="describing" v-model="description" :people="people" :workspace="slug" :placeholder="t('collab.description.placeholder')" :label="t('collab.description.label')" autofocus @blur="saveDescription" @submit="(doc) => { description = doc; saveDescription() }" />
        <!-- M6.2 T9: task links inside are real links, so the text is not itself a button: a click
             outside a link starts editing (mouse), the pencil does the same (keyboard). -->
        <div v-else-if="canEdit" class="desc__view" @click="onDescriptionClick">
          <RichTextView v-if="task.description" :doc="(task.description as RichDoc)" />
          <span v-else class="desc__empty">{{ t('collab.description.placeholder') }}</span>
          <button type="button" class="desc__edit" :aria-label="t('collab.description.edit')" :title="t('collab.description.edit')" @click.stop="editDescription"><VtIcon name="edit" :size="14" /></button>
        </div>
        <RichTextView v-else-if="task.description" :doc="(task.description as RichDoc)" />
        <p v-else class="desc__empty">{{ t('collab.description.empty') }}</p>
        </template>
      </section>

      <section class="subtasks" :aria-label="t('project.panel.subtasks')">
        <h3 class="subtasks__head">
          {{ t('project.panel.subtasks') }}
          <span class="subtasks__count">{{ t('project.panel.subtaskCount', { done: subDone, total: detail.subtasks.value.length }) }}</span>
          <span class="bar" aria-hidden="true"><span class="bar__fill" :style="{ transform: `scaleX(${detail.subtasks.value.length ? subDone / detail.subtasks.value.length : 0})` }" /></span>
        </h3>
        <ul class="subtasks__list">
          <li v-for="s in detail.subtasks.value" :key="s.id" class="subtask" :class="{ 'is-done': s.completed }">
            <button type="button" class="check" role="checkbox" :aria-checked="s.completed" :aria-label="t('project.complete', { title: s.title })" :disabled="!canEdit" @click="detail.updateSubtask(s.id, { completed: !s.completed })">
              <VtIcon v-if="s.completed" name="check" :size="12" />
            </button>
            <button type="button" class="subtask__title" @click="emit('open', s.id)">{{ s.title }}</button>
          </li>
        </ul>
        <label v-if="canEdit" class="subtasks__add">
          <VtIcon name="plus" :size="14" />
          <input ref="subtaskInput" v-model="newSubtask" maxlength="500" :placeholder="t('project.panel.addSubtask')" :aria-label="t('project.panel.addSubtask')" @keydown.enter.prevent="addSubtask" />
        </label>
      </section>

      <TaskTimeSection
        :slug="slug"
        :task="{ id: task.id, title: task.title }"
        :project-id="here?.project_id ?? null"
        :summary="time.summary.value"
        :today="today"
        :locale="locale"
        :time-zone="timeZone"
        :log="time.log"
        :update="time.update"
        :remove="time.remove"
      />

      <TaskAttachments ref="attachments" :slug="slug" :task-id="task.id" :can-attach="canComment" :locale="locale" :cover-file-id="task.cover_file_id ?? null" :can-set-cover="canEdit" :time-zone="timeZone" @cover="(id) => detail.update({ cover_file_id: id })" @proofed="timeline?.reload()" />

      <TaskTimeline ref="timeline" :slug="slug" :task-id="task.id" :me="me" :people="people" :can-comment="canComment" :locale="locale" :time-zone="timeZone" />
    </div>
    <template v-if="task">
      <DuplicateDialog
        v-model:open="duplicateOpen"
        :title="task.title"
        :where="here ? [here.project_name, here.section_name].filter(Boolean).join(' · ') : null"
        :subtasks="detail.subtasks.value.length"
        :assignee="assignee?.name ?? null"
        :projects="(task.projects ?? []).length"
        @duplicate="duplicate"
      />
      <FollowUpDialog
        v-model:open="followUpOpen"
        :title="task.title"
        :members="members"
        :projects="projects"
        :project-id="here?.project_id ?? null"
        :section-id="here?.section_id ?? null"
        :sections="sections"
        :current-project-id="projectId"
        :today="today"
        :can-complete="canComplete && !task.completed"
        @create="followUp"
      />
      <CopyToWorkspaceDialog
        v-if="copyWorkspaceOpen"
        :slug="slug"
        :task="{ id: task.id, title: task.title }"
        :subtasks="detail.subtasks.value.length"
        :workspaces="workspaces"
        @close="copyWorkspaceOpen = false"
      />
      <ParentPicker v-model:open="parentOpen" :api="api" :project-id="here?.project_id ?? projectId" :task-id="task.id" @pick="pickParent" />
    </template>
  </aside>
</template>

<style scoped>
.desc {
  display: grid;
  gap: var(--vt-space-2);
}
.desc__head {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-overline-size);
  text-transform: uppercase;
}
.desc__view {
  position: relative;
  display: block;
  padding: var(--vt-space-2) calc(var(--vt-space-6) + var(--vt-space-2)) var(--vt-space-2) var(--vt-space-2);
  border-radius: var(--vt-radius-md);
  cursor: text;
}
.desc__view:hover,
.desc__view:focus-within {
  background: var(--vt-surface-hover);
}
.desc__edit {
  all: unset;
  position: absolute;
  inset-block-start: var(--vt-space-1);
  inset-inline-end: var(--vt-space-1);
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.desc__edit:hover {
  color: var(--vt-text-primary);
}
.desc__edit:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.desc__empty {
  margin: 0;
  color: var(--vt-text-secondary);
}
.panel__viewers {
  display: inline-flex;
  gap: var(--vt-space-1);
}
.veil {
  position: fixed;
  z-index: var(--vt-z-overlay);
  inset: 0;
  background: var(--vt-bg-base);
  opacity: 0.45;
  pointer-events: none;
}
.panel {
  position: fixed;
  z-index: var(--vt-z-modal);
  top: 0;
  right: 0;
  bottom: 0;
  display: flex;
  flex-direction: column;
  width: min(100vw, calc(var(--vt-space-14) * 11 + var(--vt-space-1)));
  border-left: 1px solid var(--vt-border-subtle);
  background: var(--vt-bg-raised);
  box-shadow: var(--vt-elevation-popover);
  animation: panel-in var(--vt-motion-slow-duration) var(--vt-motion-slow-easing);
}
@keyframes panel-in {
  from { transform: translateX(var(--vt-space-6)); opacity: 0; }
  to { transform: none; opacity: 1; }
}
.panel__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.panel__spacer {
  flex: 1;
}
.panel__complete {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-1) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.panel__complete.is-done {
  border-color: var(--vt-status-success);
  background: var(--vt-status-success-soft);
  color: var(--vt-status-success);
}
.panel__crumb {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  overflow: hidden;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.dot {
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-app-task);
}
.icon {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.icon:hover {
  background: var(--vt-surface-hover);
}
.icon:focus-visible,
.panel__complete:focus-visible,
.value:focus-visible,
.chip__x:focus-visible,
.check:focus-visible,
.subtask__title:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.panel__state {
  padding: var(--vt-space-6);
  color: var(--vt-text-secondary);
}
.panel__body {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--vt-space-5);
  padding: var(--vt-space-5) var(--vt-space-6);
  overflow-y: auto;
}
.panel__title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
}
.panel__titleinput {
  flex: 1;
  min-width: 0;
  padding: var(--vt-space-1);
  border: 1px solid transparent;
  border-radius: var(--vt-radius-sm);
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h1);
  font-family: var(--vt-font-display);
}
.panel__titleinput:focus {
  border-color: var(--vt-accent-line);
  outline: none;
}
.check {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  height: calc(var(--vt-space-4) + var(--vt-space-1) / 2);
  box-sizing: border-box;
  border: 1.5px solid var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-on-accent);
  cursor: pointer;
}
.check[aria-checked='true'] {
  border-color: var(--vt-status-success);
  background: var(--vt-status-success);
}
.fields {
  /*
   * B6 (Figma 132:14260): ONE grid for every field row — here and in TaskSchedule / TaskExtras.
   * 132 px label column, 8 px gap, value column always at x = 140; a long DE / RU label wraps (two
   * lines at most) and never pushes the value.
   */
  display: grid;
  grid-template-columns: calc(var(--vt-space-14) * 2 + var(--vt-space-5)) minmax(0, 1fr);
  grid-auto-rows: minmax(var(--vt-space-8), auto);
  align-items: center;
  gap: calc(var(--vt-space-1) / 2) var(--vt-space-2);
  margin: 0;
}
.fields :deep(dt) {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.fields :deep(dt > svg) {
  flex: none;
}
.fields :deep(.fields__label) {
  display: -webkit-box;
  min-width: 0;
  overflow: hidden;
  overflow-wrap: anywhere;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
}
.fields :deep(dd) {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  margin: 0;
}
.value {
  all: unset;
  /* B6: no inline padding — every value starts at the value column's edge (x = 140). */
  display: block;
  max-width: 100%;
  overflow: hidden;
  padding: var(--vt-space-1) 0;
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
.value:hover {
  color: var(--vt-accent);
}
.value.is-empty {
  color: var(--vt-text-secondary);
}
.value[data-priority='high'],
.value[data-priority='medium'] {
  color: var(--vt-status-warning);
}
.value[data-priority='urgent'] {
  color: var(--vt-status-danger);
}
.meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
/* M6.2 (Figma 138:19620): a range chip, the bell, and my reminders under the due date. */
.value.is-range {
  padding: calc(var(--vt-space-1) / 2) var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
  font: var(--vt-type-caption);
}
.bell {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.bell:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.reminder {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  padding-left: var(--vt-space-2);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
  font-weight: var(--vt-weight-medium);
}
.panel__claude {
  display: flex;
  min-width: 0;
}
.panel__claude:empty {
  display: none;
}
.panel__kind {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.panel__followup {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.panel__followlink {
  all: unset;
  color: var(--vt-accent);
  cursor: pointer;
}
.panel__followlink:hover,
.panel__followlink:focus-visible {
  text-decoration: underline;
}
.chip {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-1);
  padding: var(--vt-space-1) var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
}
.chip--add {
  box-sizing: border-box;
  min-width: var(--vt-space-6); /* WCAG 2.5.8: a 24 px target (M5.6) */
  min-height: var(--vt-space-6);
  justify-content: center;
  cursor: pointer;
}
.chip__x {
  all: unset;
  display: inline-grid;
  place-items: center;
  /* WCAG 2.5.8: a 24 px target, drawn into the chip's own padding so the chip keeps its size. */
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  margin: calc(var(--vt-space-1) * -1) calc(var(--vt-space-2) * -1) calc(var(--vt-space-1) * -1) 0;
  border-radius: var(--vt-radius-full);
  cursor: pointer;
}
.list {
  margin: 0;
  padding: 0;
  list-style: none;
}
.list__item {
  all: unset;
  box-sizing: border-box;
  display: block;
  width: 100%;
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.list__item:hover,
.list__item:focus-visible {
  background: var(--vt-surface-hover);
}
.subtasks__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.subtasks__count {
  /* H43: Figma draws app/task here; a text token keeps AA in both themes (app/* is for AppIcon / GlowLine). */
  color: var(--vt-text-secondary);
}
.bar {
  position: relative;
  flex: 1;
  height: calc(var(--vt-space-1) / 2);
  overflow: hidden;
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
}
.bar__fill {
  position: absolute;
  inset: 0;
  transform-origin: left center;
  background: var(--vt-app-task);
  transition: transform var(--vt-motion-base-duration) var(--vt-motion-base-easing);
}
.subtasks__list {
  margin: var(--vt-space-2) 0 0;
  padding: 0;
  list-style: none;
}
.subtask {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2) 0;
  border-bottom: 1px solid var(--vt-border-subtle);
}
.subtask__title {
  all: unset;
  flex: 1;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  cursor: pointer;
}
.subtask.is-done .subtask__title {
  color: var(--vt-text-secondary);
  text-decoration: line-through;
}
.subtasks__add {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) 0;
  color: var(--vt-text-secondary);
}
.subtasks__add input {
  flex: 1;
  border: 0;
  background: transparent;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s);
  outline: none;
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
@media (max-width: 767.98px) {
  .panel {
    width: 100vw;
  }
}
.panel__source {
  display: flex;
  align-items: center;
  min-width: 0;
  overflow-wrap: anywhere;
}
.panel__source-link {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-primary);
  text-decoration: none;
}
.panel__source-link:hover span {
  text-decoration: underline;
}
.panel__source-link .vt-icon {
  flex: none;
  color: var(--vt-text-secondary);
}
.panel__source-muted {
  color: var(--vt-text-secondary);
}
</style>
