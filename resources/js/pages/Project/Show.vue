<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtAvatar, VtButton, VtChip, VtIcon, VtInput, VtMenu, VtModal, VtPopover, VtSelect, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import { defaultWeekStart } from '@/i18n/format'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { onOwnHistory } from '@/historyGate'
import { onOpenTask } from '@/richtext/taskRefs'
import { isTyping } from '@/composables/useHotkeys'
import { onChanges, usePresence } from '@/realtime/channels'
import { inboxApi } from '@/inbox/api'
import ListSkeleton from '@/components/ListSkeleton.vue'
import AppShell from '@/layouts/AppShell.vue'
import TaskList from '@/project/TaskList.vue'
import TaskBoard from '@/project/TaskBoard.vue'
import TaskPanel from '@/project/TaskPanel.vue'
import BulkBar from '@/project/BulkBar.vue'
import { projectSettingsApi } from '@/project/settingsApi'
import { displayValue, fieldsApi, hueVar, listOf, projectExtrasOf, type CustomField, type Label, type ProjectExtras } from '@/fields/api'
import { filterByExtras, sortByField } from '@/fields/view'
import { projectApi } from '@/project/api'
import { isEmojiIcon, markOpened, sidebarApi, sidebarChanged } from '@/sidebar/api'
import { todayIn } from '@/project/dates'
import { useProjectBoard } from '@/project/useProjectBoard'
import { useTaskMenu, type PanelIntent } from '@/project/useTaskMenu'
import { filterTasks, groupTasks, newTaskTarget, sortTasks, type TaskGroup } from '@/project/view'
import { canEdit as roleCanEdit, type BoardTask, type Member, type ProjectSummary, type ViewPreferences } from '@/project/types'
import type { ShellProps, WorkspaceItem } from '@/shell'

// The calendar only on its view: its own chunk (spec 19 first-visit budget).
const TaskCalendar = defineAsyncComponent(() => import('@/project/TaskCalendar.vue'))

/**
 * A project's List and Board (M1.2; Figma 113:1488, 113:2009, 113:2662, 113:3350). The data comes
 * from /api/v1; every change is optimistic (useProjectBoard). Filter / sort / group / collapsed
 * sections / board scroll are saved per person and per project.
 */
const props = defineProps<{ workspace: WorkspaceItem; project: ProjectSummary; view: 'list' | 'board' | 'calendar'; projectAdmin?: boolean; calendarEnabled?: boolean }>()
const { t, locale: displayLocale } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const page = usePage<{ shell: ShellProps | null; preferences: { weekStart: 0 | 1 | null; timezone: string } | null }>()

const locale = computed(() => (displayLocale.value === PSEUDO_LOCALE ? 'en' : displayLocale.value))
const me = computed(() => page.props.shell?.user.sub ?? '')
const timeZone = computed(() => page.props.preferences?.timezone)
const today = computed(() => todayIn(timeZone.value))
const weekStart = computed(() => page.props.preferences?.weekStart ?? defaultWeekStart(locale.value))

const api = projectApi(props.workspace.slug)
const board = useProjectBoard(props.project.id, api)
const members = ref<Member[]>([])

// Mute this project (spec 10): nothing from it reaches my Inbox. Shown at once, back on a refusal.
const muted = ref(false)
onMounted(() => inboxApi.muted(props.workspace.slug, props.project.id).then(({ data }) => (muted.value = data.muted)).catch(() => {}))
// M6.1 U2: "recently opened" (⌘K, My Day) — a background trace.
onMounted(() => markOpened(props.workspace.slug, 'projects', props.project.id))
// M6.1 N3 (dev note 1): the star in the header — my favourite, shown in the sidebar's block.
const starred = ref((page.props.shell?.sidebar?.favorites ?? []).includes(props.project.id))
watch(() => page.props.shell?.sidebar?.favorites, (favorites) => (starred.value = (favorites ?? []).includes(props.project.id)))
async function toggleStar() {
  const before = starred.value
  starred.value = !before
  try {
    const sidebar = sidebarApi(props.workspace.slug)
    await (before ? sidebar.unfavorite(props.project.id) : sidebar.favorite(props.project.id))
    sidebarChanged()
  } catch {
    starred.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
// An archived project is read-only (spec 4); its admin restores it from the banner.
async function unarchive() {
  try {
    await projectSettingsApi(props.workspace.slug, props.project.id).update(props.project.version, { archived: false })
    router.reload()
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function toggleMute() {
  const before = muted.value
  muted.value = !before
  try {
    await inboxApi.mute(props.workspace.slug, props.project.id, !before)
  } catch {
    muted.value = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

// ---- realtime (ADR-0012): others' changes within a second; who else is here --------------------
const channel = `project.${props.workspace.id}.${props.project.id}`
const panelRef = ref<{ remote: (change: { id: string; actor: string; change?: string }) => void }>()
onChanges(channel, (change) => {
  void board.remote(change)
  if (change.type === 'task') panelRef.value?.remote(change)
  // Labels, field values or field definitions changed: the chips and filters read them again.
  if ((change.type === 'task' && change.change?.startsWith('fields_')) || (change.type === 'project' && change.change === 'fields')) void loadExtras()
}, () => {
  void loadExtras()
  // (Re)connected: catch up on whatever changed while not listening.
  if (!board.loading.value) void board.load(true)
})
// Back online and the waiting changes sent: read the board (and the open task) again.
const onSynced = () => {
  void board.load(true)
  if (openTask.value) panelRef.value?.remote({ id: openTask.value, actor: '' })
}
onMounted(() => window.addEventListener('vt:synced', onSynced))
onBeforeUnmount(() => window.removeEventListener('vt:synced', onSynced))
const presence = usePresence(channel, page.props.shell?.user.sub ?? '')
const viewers = computed(() => presence.others.value.filter((m) => presence.viewing.value[m.sub] === openTask.value))
const editable = computed(() => roleCanEdit(board.role.value))
const manageable = computed(() => board.role.value === 'admin')

// ---- preferences ---------------------------------------------------------------------------
const prefs = ref<ViewPreferences>({})
let saveTimer: ReturnType<typeof setTimeout> | undefined
// Only a person's own change is saved: never before the saved settings arrived (a failed load
// must not overwrite them with defaults), and never the defaults themselves.
let lastSaved: string | null = null
watch(prefs, (value) => {
  if (lastSaved === null || JSON.stringify(value) === lastSaved) return
  clearTimeout(saveTimer)
  saveTimer = setTimeout(async () => {
    try {
      await api.savePreferences(props.project.id, value)
      lastSaved = JSON.stringify(value)
    } catch {
      toast({ variant: 'error', title: t('project.toast.prefsFailed') })
    }
  }, 500)
}, { deep: true })

onMounted(async () => {
  const [, , loaded] = await Promise.all([
    board.load(),
    api.members().then((r) => (members.value = r.data)).catch(() => toast({ variant: 'error', title: t('project.toast.membersFailed') })),
    api.preferences(props.project.id).then((r) => r.data).catch(() => null),
  ])
  if (loaded === null) return // settings unknown: show defaults, save nothing
  // "Done" starts collapsed in the list until the person decides (UI/UX 5.3) — a default, not saved.
  const initial = loaded.collapsed === undefined ? { ...loaded, collapsed: board.sections.value.filter((s) => s.is_done_column).map((s) => s.id) } : loaded
  lastSaved = JSON.stringify(initial)
  // A choice made while the settings were loading wins over them (and is saved by the watcher).
  prefs.value = { ...initial, ...prefs.value }
  await nextTick()
  if (props.view === 'board' && initial.board_scroll) boardRef.value?.scroller?.scrollTo({ left: initial.board_scroll })
})

// UI/UX 5.4: the board remembers where it was scrolled.
let scrollTimer: ReturnType<typeof setTimeout> | undefined
function onBoardScroll(left: number) {
  clearTimeout(scrollTimer)
  scrollTimer = setTimeout(() => (prefs.value = { ...prefs.value, board_scroll: Math.round(left) }), 400)
}

const filter = computed(() => prefs.value.filter ?? {})
function setFilter(patch: NonNullable<ViewPreferences['filter']>) {
  prefs.value = { ...prefs.value, filter: { ...filter.value, ...patch } }
}
// ---- labels and custom fields beside the tasks (M3.4) ------------------------------------------
const extras = ref<ProjectExtras | null>(null)
const labelList = ref<Label[]>([])
async function loadExtras() {
  try {
    const api = fieldsApi(props.workspace.slug)
    const [mine, labels] = await Promise.all([api.projectExtras(props.project.id), api.labels()])
    extras.value = projectExtrasOf(mine.data)
    labelList.value = listOf<Label>(labels.data)
  } catch {
    // The list and board work without them; the filter simply has no labels to offer.
  }
}
onMounted(loadExtras)
const peopleNames = computed(() => Object.fromEntries(members.value.map((m) => [m.sub, m.name])))
const chips = computed(() => {
  const out: Record<string, { text: string; color: string | null }[]> = {}
  const data = extras.value
  if (!data) return out
  const byId = new Map(labelList.value.map((l) => [l.id, l]))
  const shown = data.fields.filter((f) => f.show_on_cards)
  for (const task of board.tasks.value) {
    const list: { text: string; color: string | null }[] = []
    for (const id of data.labels[task.id] ?? []) {
      const label = byId.get(id)
      if (label) list.push({ text: label.name, color: hueVar(label.color) })
    }
    for (const field of shown) {
      const text = displayValue(field, data.values[task.id]?.[field.id], locale.value, peopleNames.value)
      if (text !== '') list.push({ text: field.type === 'checkbox' ? field.name : text, color: null })
    }
    if (list.length > 0) out[task.id] = list
  }
  return out
})
const usedLabels = computed(() => {
  const used = new Set(Object.values(extras.value?.labels ?? {}).flat())
  return labelList.value.filter((l) => used.has(l.id) || (filter.value.labels ?? []).includes(l.id))
})
function toggleLabelFilter(id: string, event: Event) {
  const on = (event.target as HTMLInputElement).checked
  const current = filter.value.labels ?? []
  // The saved view keeps at most 10 labels (the server's limit): the newest ten win.
  setFilter({ labels: on ? [...current, id].slice(-10) : current.filter((x) => x !== id) })
}
// Fields one can filter by: the ones with a closed set of values.
const filterFields = computed(() => (extras.value?.fields ?? []).filter((f) => ['select', 'multi_select', 'person', 'checkbox'].includes(f.type)))
function fieldFilterOptions(field: CustomField) {
  const any = { value: '', label: t('project.filter.any') }
  if (field.type === 'checkbox') return [any, { value: '1', label: t('project.filter.checked') }]
  if (field.type === 'person') return [any, ...members.value.map((m) => ({ value: m.sub, label: m.name }))]
  return [any, ...field.options.map((o) => ({ value: o.id, label: o.name }))]
}
function setFieldFilter(fieldId: string, value: string) {
  const next = { ...(filter.value.fields ?? {}) }
  if (value === '') delete next[fieldId]
  else next[fieldId] = value
  // At most five field filters are kept (the server's limit): the oldest gives way.
  setFilter({ fields: Object.fromEntries(Object.entries(next).slice(-5)) })
}
const narrowed = computed(() => filterByExtras(board.tasks.value, extras.value, filter.value.labels ?? [], filter.value.fields ?? {}))
const visibleTasks = computed(() => {
  const filtered = filterTasks(narrowed.value, filter.value, me.value, today.value, weekStart.value, timeZone.value)
  const sort = prefs.value.sort
  if (!sort?.field.startsWith('field:')) return sortTasks(filtered, sort, locale.value, timeZone.value)
  return sortByField(filtered, extras.value?.fields.find((f) => f.id === sort.field.slice(6)), extras.value?.values ?? {}, sort.dir, locale.value, peopleNames.value)
})
const groups = computed<TaskGroup[]>(() => groupTasks(visibleTasks.value, board.sections.value, props.view === 'board' ? 'section' : (prefs.value.group ?? 'section'), today.value, timeZone.value))
const doneCount = computed(() => board.tasks.value.filter((x) => x.completed).length)

const groupLabel = (group: TaskGroup): string => {
  if (group.section) return group.section.name
  const by = prefs.value.group ?? 'section'
  if (group.key === 'none') return by === 'assignee' ? t('project.assignee.none') : by === 'due' ? t('project.dueBucket.none') : by === 'priority' ? t('project.priority.none') : t('project.noSection')
  if (by === 'assignee') return members.value.find((m) => m.sub === group.key)?.name ?? group.key
  if (by === 'priority') return t(`project.priority.${group.key}`)
  return t(`project.dueBucket.${group.key}`)
}

const sortItems = computed<VtMenuItem[]>(() => [
  ...(['position', 'due', 'priority', 'title', 'created'] as const).flatMap((field) =>
    field === 'position' ? [{ key: 'position:asc', label: t('project.sort.position') }]
    : (['asc', 'desc'] as const).map((dir) => ({ key: `${field}:${dir}`, label: t(`project.sort.${field}_${dir}`) })),
  ),
  // The project's custom fields (spec 7.5): by their typed value.
  ...(extras.value?.fields ?? []).filter((f) => f.type !== 'multi_select').flatMap((f) =>
    (['asc', 'desc'] as const).map((dir) => ({ key: `field:${f.id}:${dir}`, label: t(`project.sort.field_${dir}`, { field: f.name }) })),
  ),
])
const groupItems = computed<VtMenuItem[]>(() => (['section', 'assignee', 'priority', 'due'] as const).map((g) => ({ key: g, label: t(`project.group.${g}`) })))
const statusOptions = computed(() => (['all', 'open', 'done'] as const).map((s) => ({ value: s, label: t(`project.filter.status_${s}`) })))
const filterOpen = ref(false)
function toggleAssignee(sub: string, event: Event) {
  const on = (event.target as HTMLInputElement).checked
  const current = filter.value.assignees ?? []
  setFilter({ assignees: on ? [...current, sub] : current.filter((s) => s !== sub) })
}
const activeFilters = computed(() => [filter.value.mine, filter.value.week, filter.value.overdue, (filter.value.assignees?.length ?? 0) > 0, (filter.value.labels?.length ?? 0) > 0, Object.keys(filter.value.fields ?? {}).length > 0, filter.value.status && filter.value.status !== 'all'].filter(Boolean).length)

// ---- detail panel: its own URL (?task=), the Back button closes it (UI/UX 4) ------------------
const openTask = ref<string | null>(null)
const taskIdPattern = /^[0-9A-HJKMNP-TV-Z]{26}$/
function readTaskFromUrl() {
  const id = new URL(window.location.href).searchParams.get('task')
  openTask.value = id && taskIdPattern.test(id) ? id : null
}
// Entries this page pushed for the panel: closing steps back through them instead of adding more.
let pushed = 0
function showTask(id: string) {
  if (id.startsWith('tmp-') || id === openTask.value) return
  const url = new URL(window.location.href)
  url.searchParams.set('task', id)
  pushed++
  window.history.pushState({ ...(window.history.state ?? {}), vtPanelDepth: pushed }, '', url)
  openTask.value = id
}
function closeTask() {
  if (pushed > 0) {
    window.history.go(-pushed) // back to the view as it was before the panel; popstate closes it
    return
  }
  const url = new URL(window.location.href) // opened from a shared link: drop ?task= in place
  url.searchParams.delete('task')
  window.history.replaceState(window.history.state, '', url)
  openTask.value = null
}
/*
 * Back / Forward between this page's own entries (only ?task= differs) is the panel's business:
 * handled here and kept from Inertia, which would otherwise re-mount the page (lost scroll,
 * selection, drafts, focus). The history gate (historyGate.ts) runs ahead of Inertia's listener.
 */
const pagePath = typeof window !== 'undefined' ? window.location.pathname : ''
function onPopState(event: PopStateEvent): boolean {
  if (window.location.pathname !== pagePath) return false
  // Back and Forward alike: the entry says how deep into the panel it is.
  pushed = typeof event.state?.vtPanelDepth === 'number' ? event.state.vtPanelDepth : 0
  readTaskFromUrl()
  return true
}
let releaseHistory: (() => void) | null = null
let releaseLinks: (() => void) | null = null
onMounted(() => {
  readTaskFromUrl()
  releaseHistory = onOwnHistory(onPopState)
  // M6.2 T9: a task link in a description or comment opens that task here, in the panel.
  releaseLinks = onOpenTask(() => props.workspace.slug, (id) => showTask(id))
})
onBeforeUnmount(() => {
  releaseHistory?.()
  releaseLinks?.()
})
const sidebarProjects = computed(() => (page.props.shell?.projects ?? []).map((p) => ({ id: p.id, name: p.name })))

// ---- selection ------------------------------------------------------------------------------
const selected = ref<string[]>([])
let anchor: string | null = null
// A filter change narrows the selection to what is still on screen: a bulk delete never reaches hidden tasks.
watch(visibleTasks, (tasks) => {
  const shown = new Set(tasks.map((x) => x.id))
  if (selected.value.some((id) => !shown.has(id))) selected.value = selected.value.filter((id) => shown.has(id))
})
function select(id: string, mode: 'toggle' | 'range' | 'only') {
  const order = groups.value.flatMap((g) => g.tasks.map((x) => x.id))
  if (mode === 'range' && anchor) {
    const [a, b] = [order.indexOf(anchor), order.indexOf(id)].sort((x, y) => x - y)
    selected.value = Array.from(new Set([...selected.value, ...order.slice(a, b + 1)]))
  } else if (mode === 'toggle') {
    selected.value = selected.value.includes(id) ? selected.value.filter((x) => x !== id) : [...selected.value, id]
    anchor = id
  } else {
    selected.value = [id]
    anchor = id
  }
}
// ---- M6.2: the task context menu (Figma 129:12777) and real task links (U3) -------------------
const panelIntent = ref<{ id: string; intent: PanelIntent } | null>(null)
const taskHref = (id: string) => `/w/${props.workspace.slug}/p/${props.project.id}${props.view === 'list' ? '' : `/${props.view}`}?task=${id}`
const taskMenu = useTaskMenu<BoardTask>(
  () => ({
    canEdit: editable.value,
    canComplete: () => editable.value,
    members: members.value,
    sections: board.sections.value,
    projects: sidebarProjects.value.filter((p) => p.id !== props.project.id),
    today: today.value,
    timeZone: timeZone.value,
    selection: selected.value,
    can: { open: true, newTab: true, copyLink: true, complete: true, subtask: true, duplicate: true, followUp: true, convert: true, section: true, project: true, assign: true, due: true, priority: true, remind: true, delete: true },
  }),
  {
    api: () => api,
    find: (id) => board.task(id),
    href: (task) => taskHref(task.id),
    open: (task) => showTask(task.id),
    update: (task, changes) => void board.update(task.id, changes),
    bulk: (action, ids, value) => void board.bulk(action, ids, action === 'move' ? { project_id: props.project.id, ...value } : value),
    remove: (task) => void board.remove(task.id),
    moveToSection: (task, sectionId) => void moveTo(task.id, sectionId, {}),
    intent: (task, intent) => {
      panelIntent.value = { id: task.id, intent }
      showTask(task.id)
    },
    reload: () => void board.load(true),
    clearSelection: () => (selected.value = []),
  },
)

// U1 dev note 2: Esc clears the selection (when nothing else — the panel, a menu, a field — takes it).
function onEscape(event: KeyboardEvent) {
  if (event.key !== 'Escape' || event.defaultPrevented || selected.value.length === 0 || openTask.value || isTyping(event.target)) return
  selected.value = []
}
onMounted(() => document.addEventListener('keydown', onEscape))
onBeforeUnmount(() => document.removeEventListener('keydown', onEscape))

async function runBulk(action: string, value?: Record<string, unknown>) {
  const ids = [...selected.value]
  selected.value = []
  await board.bulk(action, ids, action === 'move' ? { project_id: props.project.id, ...value } : value)
}

// ---- moves (drag and keyboard) ---------------------------------------------------------------
const announcement = ref('')
const listRef = ref<InstanceType<typeof TaskList>>()
const boardRef = ref<InstanceType<typeof TaskBoard>>()
// Closing the panel (Esc, ×, Back) hands focus back to the task's row or card (UI/UX 5.3).
watch(openTask, (now) => presence.look(now), { immediate: true }) // others see which task I have open
watch(openTask, (now, before) => {
  if (before && !now) void (props.view === 'board' ? boardRef.value?.focusTask(before) : listRef.value?.focusTask(before))
})

async function announce(text: string) {
  // Cleared first, so the same sentence twice is read twice.
  announcement.value = ''
  await nextTick()
  announcement.value = text
}

async function moveTo(id: string, sectionId: string | null, at: { afterId?: string | null; beforeId?: string | null }) {
  const ok = await board.move(id, sectionId, at)
  if (!ok) return
  // The place as the person sees it (filters applied), read out (UI/UX 9): "Moved to Review, position 1 of 3".
  const column = groups.value.find((g) => g.key === sectionId)?.tasks ?? board.ordered(sectionId)
  const section = board.sections.value.find((s) => s.id === sectionId)?.name ?? t('project.noSection')
  await announce(t('project.moved', { section, position: column.findIndex((x) => x.id === id) + 1, total: column.length }))
}

/** Manual order shows positions as they are: only then does a keyboard move mean what it shows. */
const manualOrder = computed(() => (!prefs.value.sort || prefs.value.sort.field === 'position') && (props.view === 'board' || (prefs.value.group ?? 'section') === 'section'))

async function moveKey(id: string, direction: 'up' | 'down' | 'prev' | 'next') {
  const task = board.task(id)
  if (!task) return
  if (!manualOrder.value) {
    await announce(t('project.manualOrderOnly'))
    toast({ variant: 'info', title: t('project.manualOrderOnly') })
    return
  }
  const sectionIds = board.sections.value.map((s) => s.id)
  if (direction === 'up' || direction === 'down') {
    // Neighbours as shown on screen (a filter may hide some): the task jumps over the visible one.
    const siblings = groups.value.find((g) => g.key === task.section_id)?.tasks ?? []
    const index = siblings.findIndex((x) => x.id === id)
    const neighbour = siblings[index + (direction === 'up' ? -1 : 1)]
    if (!neighbour) return
    await moveTo(id, task.section_id, direction === 'up' ? { beforeId: neighbour.id } : { afterId: neighbour.id })
  } else {
    const target = sectionIds[sectionIds.indexOf(task.section_id ?? '') + (direction === 'prev' ? -1 : 1)]
    if (!target) return
    await moveTo(id, target, {})
  }
  void (props.view === 'board' ? boardRef.value?.focusTask(id) : listRef.value?.focusTask(id))
}

// ---- columns ---------------------------------------------------------------------------------
const dialog = ref<{ kind: 'rename' | 'wip'; sectionId: string; value: string } | null>(null)
async function columnAction(action: string, sectionId: string) {
  const section = board.sections.value.find((s) => s.id === sectionId)
  if (!section) return
  const ids = board.sections.value.map((s) => s.id)
  const index = ids.indexOf(sectionId)
  try {
    if (action === 'rename') dialog.value = { kind: 'rename', sectionId, value: section.name }
    else if (action === 'wip') dialog.value = { kind: 'wip', sectionId, value: section.wip_limit ? String(section.wip_limit) : '' }
    else if (action === 'done') await saveSection(sectionId, { is_done_column: !section.is_done_column })
    else if (action === 'left') await saveSection(sectionId, { before_id: ids[index - 1] })
    else if (action === 'right') await saveSection(sectionId, { after_id: ids[index + 1] })
    else if (action === 'completeAll') await board.bulk('complete', board.ordered(sectionId).filter((x) => !x.completed).map((x) => x.id), { completed: true })
    else if (action === 'delete') {
      const { undo_token } = await api.deleteSection(sectionId)
      board.sections.value = board.sections.value.filter((s) => s.id !== sectionId)
      undo.offer({ token: undo_token, title: t('project.toast.sectionDeleted'), onUndone: () => void board.load() })
    }
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.code === 'section_not_empty' ? t('project.toast.sectionNotEmpty') : t('toast.saveFailed') })
  }
}
async function saveSection(id: string, body: Record<string, unknown>) {
  const { data } = await api.updateSection(id, body)
  board.sections.value = board.sections.value.map((s) => (s.id === id ? { ...s, ...data } : s)).sort((a, b) => (a.position < b.position ? -1 : 1))
}
async function submitDialog() {
  const d = dialog.value
  if (!d) return
  dialog.value = null
  try {
    if (d.kind === 'rename' && d.value.trim() !== '') await saveSection(d.sectionId, { name: d.value.trim() })
    if (d.kind === 'wip') await saveSection(d.sectionId, { wip_limit: d.value.trim() === '' ? null : Number(d.value) })
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function addSection(name: string) {
  try {
    const { data } = await api.createSection(props.project.id, { name })
    board.sections.value = [...board.sections.value, data]
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

function toggleGroup(key: string) {
  const collapsed = prefs.value.collapsed ?? []
  prefs.value = { ...prefs.value, collapsed: collapsed.includes(key) ? collapsed.filter((k) => k !== key) : [...collapsed, key] }
}
function createIn(groupKey: string, title: string) {
  void board.create(board.sections.value.some((s) => s.id === groupKey) ? groupKey : (board.sections.value[0]?.id ?? null), title)
}
// B5 (Figma 131:13615): “New task” always creates — at the top of the first visible group (“No
// section” in a project without sections; today in the calendar) — and opens it in the panel with the
// title selected. Optimistic: the row shows at once (accent outline for 1.2 s); a failure removes it
// with an error toast (board.create).
const freshTask = ref<string | null>(null)
const focusTitleOf = ref<string | null>(null)
let freshTimer: ReturnType<typeof setTimeout> | undefined
async function newTask() {
  const { section_id, ...extra } = newTaskTarget(props.view, groups.value, prefs.value.group, today.value)
  const id = await board.create(section_id, t('project.untitledTask'), extra)
  if (!id) return
  freshTask.value = id
  clearTimeout(freshTimer)
  freshTimer = setTimeout(() => (freshTask.value = null), 1200)
  focusTitleOf.value = id
  showTask(id)
}
</script>

<template>
  <Head :title="project.name" />
  <AppShell :workspace="workspace" :title="project.name" :active-project="project.id">
    <div v-if="project.archived" class="archived" role="status">
      <VtIcon name="info" :size="16" />
      <p class="archived__text"><strong>{{ t('project.archived.title') }}</strong> {{ t('project.archived.text') }}</p>
      <VtButton v-if="projectAdmin" variant="primary" size="sm" icon="refresh" @click="unarchive">{{ t('project.archived.restore') }}</VtButton>
    </div>
    <header class="head">
      <span class="head__icon" aria-hidden="true"><span v-if="isEmojiIcon(project.icon)" class="head__emoji">{{ project.icon }}</span><VtIcon v-else name="layout" :size="20" /></span>
      <div class="head__text">
        <div class="head__title">
          <h2 class="head__name">{{ project.name }}</h2>
          <button
            type="button"
            class="head__star"
            :class="{ 'is-on': starred }"
            :aria-pressed="starred"
            :aria-label="starred ? t('sidebar.menu.unfavorite') : t('sidebar.menu.favorite')"
            :title="starred ? t('sidebar.menu.unfavorite') : t('sidebar.menu.favorite')"
            data-testid="project-star"
            @click="toggleStar"
          >
            <VtIcon name="star" :size="18" />
          </button>
        </div>
        <p class="head__meta"><template v-if="project.description">{{ project.description }} · </template>{{ t('project.progress', { done: doneCount, total: board.tasks.value.length }) }}</p>
      </div>
      <span v-if="presence.others.value.length" class="head__presence" role="group" :aria-label="t('realtime.alsoHere')">
        <VtAvatar v-for="m in presence.others.value" :key="m.sub" :name="m.name" size="sm" :title="m.name" :alt="m.name" />
      </span>
      <button type="button" class="head__mute" :aria-pressed="muted" :aria-label="t(muted ? 'inbox.unmute' : 'inbox.mute')" :title="t(muted ? 'inbox.unmute' : 'inbox.mute')" @click="toggleMute"><VtIcon :name="muted ? 'bell' : 'bell'" :size="16" /><span class="sr">{{ t(muted ? 'inbox.unmute' : 'inbox.mute') }}</span><span v-if="muted" class="head__muted">{{ t('inbox.muted') }}</span></button>
      <Link v-if="projectAdmin" :href="`/w/${workspace.slug}/p/${project.id}/settings`" class="head__mute" :aria-label="t('project.settings')" :title="t('project.settings')"><VtIcon name="sliders" :size="16" /></Link>
      <VtButton v-if="editable" icon="plus" data-testid="project-new-task" @click="newTask">{{ t('project.newTask') }}</VtButton>
    </header>

    <div class="bar">
      <nav class="tabs" :aria-label="t('project.views.label')">
        <Link :href="`/w/${workspace.slug}/p/${project.id}`" class="tab" :aria-current="view === 'list' ? 'page' : undefined">{{ t('project.views.list') }}</Link>
        <Link :href="`/w/${workspace.slug}/p/${project.id}/board`" class="tab" :aria-current="view === 'board' ? 'page' : undefined">{{ t('project.views.board') }}</Link>
        <Link v-if="calendarEnabled !== false" :href="`/w/${workspace.slug}/p/${project.id}/calendar`" class="tab" :aria-current="view === 'calendar' ? 'page' : undefined">{{ t('project.views.calendar') }}</Link>
        <span v-else class="tab is-unavailable" aria-disabled="true" :title="t('calendar.notInPlan')">{{ t('project.views.calendar') }}</span>
      </nav>
      <div class="tools">
        <VtChip :selected="!!filter.mine" @update:selected="(v) => setFilter({ mine: v })">{{ t('project.chips.mine') }}</VtChip>
        <VtChip :selected="!!filter.week" @update:selected="(v) => setFilter({ week: v })">{{ t('project.chips.week') }}</VtChip>
        <VtChip :selected="!!filter.overdue" @update:selected="(v) => setFilter({ overdue: v })">{{ t('project.chips.overdue') }}</VtChip>
        <VtPopover v-model:open="filterOpen" :label="t('project.filter.title')" placement="bottom-end">
          <template #trigger>
            <span class="tool"><VtIcon name="filter" :size="16" />{{ t('project.filter.title') }}<span v-if="activeFilters > 0" class="tool__count">{{ activeFilters }}</span></span>
          </template>
          <div class="filter">
            <div class="filter__head">
              <strong>{{ t('project.filter.title') }}</strong>
              <button type="button" class="link" @click="prefs = { ...prefs, filter: {} }">{{ t('project.filter.clear') }}</button>
            </div>
            <fieldset class="filter__row">
              <legend>{{ t('project.filter.assignee') }}</legend>
              <label v-for="m in members" :key="m.sub" class="filter__check">
                <input type="checkbox" :checked="filter.assignees?.includes(m.sub)" @change="toggleAssignee(m.sub, $event)" />
                {{ m.name }}
              </label>
            </fieldset>
            <fieldset v-if="usedLabels.length > 0" class="filter__row">
              <legend>{{ t('project.filter.labels') }}</legend>
              <label v-for="l in usedLabels" :key="l.id" class="filter__check">
                <input type="checkbox" :checked="filter.labels?.includes(l.id)" @change="toggleLabelFilter(l.id, $event)" />
                {{ l.name }}
              </label>
            </fieldset>
            <label v-for="f in filterFields" :key="f.id" class="filter__row">
              <span>{{ f.name }}</span>
              <VtSelect :model-value="filter.fields?.[f.id] ?? ''" :options="fieldFilterOptions(f)" size="sm" @update:model-value="(v) => setFieldFilter(f.id, String(v))" />
            </label>
            <label class="filter__row">
              <span>{{ t('project.filter.status') }}</span>
              <VtSelect :model-value="filter.status ?? 'all'" :options="statusOptions" size="sm" @update:model-value="(v) => setFilter({ status: v as 'all' | 'open' | 'done' })" />
            </label>
            <p class="filter__foot">
              <span>{{ t('project.filter.match', { shown: visibleTasks.length, total: board.tasks.value.length }) }}</span>
              <span>{{ t('project.filter.saved') }}</span>
            </p>
          </div>
        </VtPopover>
        <VtMenu :items="sortItems" :label="t('project.sort.title')" align="end" @select="(item) => { const at = item.key.lastIndexOf(':'); prefs = { ...prefs, sort: { field: item.key.slice(0, at) as 'due', dir: item.key.slice(at + 1) as 'asc' } } }">
          <template #trigger="slot"><button type="button" class="tool" v-bind="slot"><VtIcon name="sliders" :size="16" />{{ t('project.sort.title') }}</button></template>
        </VtMenu>
        <VtMenu v-if="view === 'list'" :items="groupItems" :label="t('project.group.title')" align="end" @select="(item) => (prefs = { ...prefs, group: item.key as 'section' })">
          <template #trigger="slot"><button type="button" class="tool" v-bind="slot"><VtIcon name="layers" :size="16" />{{ t('project.group.title') }}</button></template>
        </VtMenu>
      </div>
    </div>

    <ListSkeleton v-if="board.loading.value" />
    <TaskList
      v-else-if="view === 'list'"
      ref="listRef"
      :groups="groups"
      :collapsed="prefs.collapsed ?? []"
      :selected="selected"
      :members="members"
      :can-edit="editable"
      :today="today"
      :locale="locale"
      :week-start="weekStart"
      :group-label="groupLabel"
      :chips="chips"
      :time-zone="timeZone"
      :fresh="freshTask"
      :me="me"
      :menu="taskMenu"
      :href-of="taskHref"
      :can-manage="manageable && (prefs.group ?? 'section') === 'section'"
      @column="columnAction"
      @toggle-group="toggleGroup"
      @select="select"
      @update="(id, changes) => board.update(id, changes)"
      @create="createIn"
      @move-key="moveKey"
      @open="showTask"
    />
    <TaskCalendar
      v-else-if="view === 'calendar'"
      :tasks="visibleTasks"
      :today="today"
      :locale="locale"
      :week-start="weekStart"
      :time-zone="timeZone"
      :can-edit="editable"
      :menu="taskMenu"
      :href-of="taskHref"
      @open="showTask"
      @update="(id, changes) => board.update(id, changes)"
      @create="(day, title) => board.create(board.sections.value[0]?.id ?? null, title, { due_on: day })"
    />
    <TaskBoard
      v-else
      ref="boardRef"
      :columns="groups"
      :members="members"
      :can-edit="editable"
      :can-manage="manageable"
      :today="today"
      :locale="locale"
      :week-start="weekStart"
      :over-limit="board.overLimit"
      :chips="chips"
      :time-zone="timeZone"
      :fresh="freshTask"
      :me="me"
      :show-covers="prefs.card?.cover !== false"
      :menu="taskMenu"
      :href-of="taskHref"
      :selected="selected"
      @select="select"
      @drop="moveTo"
      @scroll-x="onBoardScroll"
      @update="(id, changes) => board.update(id, changes)"
      @create="(sectionId, title) => board.create(sectionId, title)"
      @move-key="moveKey"
      @column="columnAction"
      @add-section="addSection"
      @open="showTask"
    />

    <TaskPanel
      v-if="openTask"
      ref="panelRef"
      :viewers="viewers"
      :slug="workspace.slug"
      :key="openTask"
      :task-id="openTask"
      :api="api"
      :me="me"
      :members="members"
      :project-id="project.id"
      :sections="board.sections.value"
      :projects="sidebarProjects"
      :today="today"
      :locale="locale"
      :week-start="weekStart"
      :time-zone="timeZone"
      :focus-title="focusTitleOf === openTask"
      :intent="panelIntent?.id === openTask ? panelIntent.intent : null"
      @intent-done="panelIntent = null"
      @close="closeTask"
      @open="showTask"
      @changed="board.applyServer"
      :on-extras-saved="loadExtras"
      :on-dependencies-saved="board.load"
      :on-tasks-changed="board.load"
      :on-open-task="showTask"
      @reload="board.load"
    />

    <p class="sr" aria-live="polite">{{ announcement }}</p>

    <BulkBar
      v-if="selected.length > 0"
      :count="selected.length"
      :members="members"
      :sections="board.sections.value"
      :today="today"
      :locale="locale"
      :week-start="weekStart"
      @action="runBulk"
      @clear="selected = []"
    />

    <VtModal :open="dialog !== null" :title="dialog?.kind === 'wip' ? t('project.columnMenu.wip') : t('project.columnMenu.rename')" :close-label="t('shell.dismiss')" @update:open="(v) => !v && (dialog = null)">
      <form v-if="dialog" class="dialog" @submit.prevent="submitDialog">
        <VtInput
          id="column-dialog-input"
          v-model="dialog.value"
          :type="dialog.kind === 'wip' ? 'number' : 'text'"
          :aria-label="dialog.kind === 'wip' ? t('project.wip.input') : t('project.columnMenu.rename')"
        />
        <p v-if="dialog.kind === 'wip'" class="dialog__hint">{{ t('project.wip.hint') }}</p>
        <VtButton type="submit">{{ t('project.save') }}</VtButton>
      </form>
    </VtModal>
  </AppShell>
</template>

<style scoped>
.archived {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-3) var(--vt-space-4);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-accent-soft);
}
.archived__text {
  flex: 1;
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.archived__text strong {
  color: var(--vt-text-primary);
}
.head__mute {
  all: unset;
  display: inline-flex;
  gap: var(--vt-space-1);
  align-items: center;
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.head__mute[aria-pressed='true'] {
  color: var(--vt-status-warning);
}
.head__mute:hover,
.head__mute:focus-visible {
  background: var(--vt-surface-hover);
}
.head__muted {
  font-size: var(--vt-type-caption-size);
}
.head__presence {
  display: inline-flex;
  gap: var(--vt-space-1);
}
.head {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-3) + var(--vt-space-1) / 2);
}
.head__icon {
  display: inline-grid;
  place-items: center;
  width: calc(var(--vt-space-10) + var(--vt-space-1));
  height: calc(var(--vt-space-10) + var(--vt-space-1));
  border-radius: var(--vt-radius-md);
  background: var(--vt-accent-soft);
  color: var(--vt-app-task);
}
.head__text {
  flex: 1;
  min-width: 0;
}
.head__title {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
}
.head__star {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-tertiary);
  cursor: pointer;
}
.head__star:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.head__star.is-on {
  color: var(--vt-status-warning);
}
.head__star.is-on :deep(svg) {
  fill: currentColor;
}
.head__star:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.head__emoji {
  font: var(--vt-type-heading-h3);
  line-height: 1;
}
.head__name {
  margin: 0;
  overflow: hidden;
  font: var(--vt-type-heading-h1);
  font-family: var(--vt-font-display);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.head__meta {
  margin: 2px 0 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.bar {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--vt-space-2);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.tabs {
  display: flex;
  gap: var(--vt-space-4);
  margin-right: auto;
}
.tab {
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) calc(var(--vt-space-1) / 2);
  border-bottom: 2px solid transparent;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}
.tab[aria-current='page'] {
  border-bottom-color: var(--vt-accent);
  color: var(--vt-text-primary);
}
.tab:focus-visible,
.tool:focus-visible,
.link:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.tab.is-unavailable {
  cursor: default;
}
.tools {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  padding-bottom: var(--vt-space-2);
}
.tool {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  height: var(--vt-space-8);
  padding: 0 var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.tool:hover {
  background: var(--vt-surface-hover);
}
.tool__count {
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
  font: var(--vt-type-caption);
}
.filter {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  width: calc(var(--vt-space-14) * 5.5);
  max-height: 70vh;
  padding: var(--vt-space-2);
  overflow: auto;
}
/* Phones: the filter is a sheet above the tab bar — never wider or taller than the screen. */
@media (max-width: 767.98px) {
  .tools :deep(.vt-popover__panel) {
    position: fixed;
    inset: auto var(--vt-space-4) calc(var(--shell-bottom-inset, 0px) + var(--vt-space-4)) var(--vt-space-4);
    max-height: 70vh;
    overflow: auto;
  }
  .filter {
    width: auto;
    max-height: none;
    overflow: visible;
  }
}
.filter__head,
.filter__foot {
  display: flex;
  justify-content: space-between;
  gap: var(--vt-space-2);
  margin: 0;
  font: var(--vt-type-body-s);
}
.filter__foot {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.filter__row {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  border: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.filter__check {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-primary);
}
.link {
  all: unset;
  color: var(--vt-accent-hover);
  cursor: pointer;
}
.loading {
  color: var(--vt-text-secondary);
}
.dialog {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}
.dialog__hint {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
