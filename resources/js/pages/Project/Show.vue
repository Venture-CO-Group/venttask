<script setup lang="ts">
import { timer } from '@/time/timer'
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtAvatar, VtBadge, VtBanner, VtButton, VtChip, VtIcon, VtInput, VtMenu, VtModal, VtPopover, VtSelect, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { loadNamespace, useI18n, PSEUDO_LOCALE } from '@/i18n'
import { defaultWeekStart } from '@/i18n/format'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { onOwnHistory } from '@/historyGate'
import { onOpenTask } from '@/richtext/taskRefs'
import { isTyping } from '@/composables/useHotkeys'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import { templatesApi, type TemplateCard } from '@/templates/api'
import { openSaveTemplate, openTemplateManager, TEMPLATES_CHANGED } from '@/templates/dialogs'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { onChanges, usePresence } from '@/realtime/channels'
import { inboxApi } from '@/inbox/api'
import ListSkeleton from '@/components/ListSkeleton.vue'
import AppShell from '@/layouts/AppShell.vue'
import type TaskListType from '@/project/TaskList.vue'
import type TaskBoardType from '@/project/TaskBoard.vue'
import { levelsOf, resolveColumns, sortRows, type ColumnKey } from '@/project/table/columns'
import { useTableEdits } from '@/project/table/useTableEdits'
import BulkBar from '@/project/BulkBar.vue'
import CardAppearance from '@/project/CardAppearance.vue'
import StatusPill from '@/status/StatusPill.vue'
import { buildLanes, laneFields, laneKeyOf, laneWrite, NO_LANE, resolveCard, cardOf, type Lane, type ResolvedCard } from '@/project/lanes'
import type { BoardLane } from '@/project/TaskBoard.vue'
import { projectSettingsApi } from '@/project/settingsApi'
import { noteActor } from '@/project/assigneeToasts'
import { provideBlockedAssignees } from '@/project/cells/assigneeContext'
import { displayValue, fieldsApi, hueVar, listOf, projectExtrasOf, type CustomField, type Label, type ProjectExtras } from '@/fields/api'
import { filterByExtras, sortByField } from '@/fields/view'
import { projectApi, type TaskPayload } from '@/project/api'
import { isEmojiIcon, markOpened, sidebarApi, sidebarChanged } from '@/sidebar/api'
import { todayIn } from '@/project/dates'
import { useProjectBoard } from '@/project/useProjectBoard'
import { useTaskMenu, type PanelIntent } from '@/project/useTaskMenu'
import { filterTasks, groupTasks, newTaskTarget, sortTasks, type TaskGroup } from '@/project/view'
import SavedViewsMenu from '@/project/SavedViewsMenu.vue'
import { useSavedViews } from '@/project/useSavedViews'
import { configOf, filterCount, stableJson, viewHref } from '@/project/savedViews'
import { canEdit as roleCanEdit, type SortLevel, type BoardTask, type LaneBy, type Member, type ProjectStatus, type ProjectSummary, type ViewPreferences } from '@/project/types'
import type { ShellProps, WorkspaceItem } from '@/shell'
// The list, the board and the task panel are their own chunks: a first visit loads only what it shows (the bundle budget).
const TaskList = defineAsyncComponent(() => import('@/project/TaskList.vue'))
const TaskBoard = defineAsyncComponent(() => import('@/project/TaskBoard.vue'))
const TaskPanel = defineAsyncComponent(() => import('@/project/TaskPanel.vue'))

// The calendar only on its view: its own chunk (spec 19 first-visit budget).
const TaskCalendar = defineAsyncComponent(() => import('@/project/TaskCalendar.vue'))
// M7.5: the Timeline — its own chunk, loaded with its words (lang/*/timeline.json).
const TaskTimeline = defineAsyncComponent(() => Promise.all([import('@/project/TaskTimeline.vue'), loadNamespace('timeline').catch(() => undefined)]).then(([m]) => m))
// M7.4 (Figma 167:26614): the Table view and its words (lang/*/table.json) — their own chunk.
const TaskTable = defineAsyncComponent(() => Promise.all([import('@/project/table/TaskTable.vue'), loadNamespace('table')]).then(([m]) => m))
const ColumnPicker = defineAsyncComponent(() => import('@/project/table/ColumnPicker.vue'))
// M6.3 N6: the status dialog carries the rich-text editor — loaded when it first opens.
const StatusDialog = defineAsyncComponent(() => import('@/status/StatusDialog.vue'))
// M6.10 (Figma 156:26171, 156:26226): Duplicate project… and Export… from the header ···.
const DuplicateProjectDialog = defineAsyncComponent(() => import('@/project/ops/DuplicateProjectDialog.vue'))
const ExportProjectDialog = defineAsyncComponent(() => import('@/project/ops/ExportProjectDialog.vue'))
// M6.3 N8, N9: the Workload and the Dashboard — their own chunks, loaded with their tab.
const WorkloadGrid = defineAsyncComponent(() => import('@/workload/WorkloadGrid.vue'))
const DashboardView = defineAsyncComponent(() => import('@/dashboard/DashboardView.vue'))
// M6.6 E1, E2: Messages and Docs — their own chunks, loaded with their tab (M6.10: with their words, msgdocs).
const withMsgdocs = <T,>(load: () => Promise<T>) => () => Promise.all([load(), loadNamespace('msgdocs').catch(() => undefined)]).then(([m]) => m)
const MessagesView = defineAsyncComponent(withMsgdocs(() => import('@/messages/MessagesView.vue')))
const DocsView = defineAsyncComponent(withMsgdocs(() => import('@/docs/DocsView.vue')))
// M6.6 E3: the project's public forms (project ··· menu) — its own chunk.
const FormsView = defineAsyncComponent(() => import('@/forms/FormsView.vue'))
// M7.14 (Figma 167:26650): the Claude project chip — its own chunk, loaded after the page.
const ClaudeProjectLink = defineAsyncComponent(() => import('@/claude/ClaudeProjectLink.vue'))
const claudeLink = ref<{ openDialog: () => void; canLink: boolean } | null>(null)
// M7.9 (Figma 167:26634): Share… — the read-only public board link (project admin), its own chunk.
const ShareBoardDialog = defineAsyncComponent(() => import('@/boardlink/ShareBoardDialog.vue'))
// M7.3: the saved views' dialogs — their own chunks, loaded when first opened.
const SaveViewDialog = defineAsyncComponent(() => import('@/project/SaveViewDialog.vue'))
const ManageViewsDialog = defineAsyncComponent(() => import('@/project/ManageViewsDialog.vue'))

/**
 * A project's List and Board (M1.2; Figma 113:1488, 113:2009, 113:2662, 113:3350). The data comes
 * from /api/v1; every change is optimistic (useProjectBoard). Filter / sort / group / collapsed
 * sections / board scroll are saved per person and per project.
 */
const props = defineProps<{ workspace: WorkspaceItem; project: ProjectSummary; view: 'list' | 'board' | 'calendar' | 'table' | 'timeline' | 'messages' | 'docs' | 'workload' | 'dashboard' | 'forms'; projectAdmin?: boolean; calendarEnabled?: boolean; timelineEnabled?: boolean }>()
const { t, locale: displayLocale } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const page = usePage<{ shell: ShellProps | null; preferences: { weekStart: 0 | 1 | null; timezone: string } | null }>()

const locale = computed(() => (displayLocale.value === PSEUDO_LOCALE ? 'en' : displayLocale.value))
/** Tabs that are not a view of the task list (no filters, no grouping): Messages, Docs, Workload, Dashboard. */
const pageView = computed(() => ['messages', 'docs', 'workload', 'dashboard', 'forms'].includes(props.view))
const me = computed(() => page.props.shell?.user.sub ?? '')
const timeZone = computed(() => page.props.preferences?.timezone)
const today = computed(() => todayIn(timeZone.value))
const weekStart = computed(() => page.props.preferences?.weekStart ?? defaultWeekStart(locale.value))

const api = projectApi(props.workspace.slug)
// M7.4: the table reads its rows with the logged time (`?view=table`).
const board = useProjectBoard(props.project.id, api, { table: props.view === 'table' })
// M6.3: what this page changes on the project itself (status, card default, version) without a reload.
const projectState = ref({ status: props.project.status ?? null, card_defaults: props.project.card_defaults ?? null, version: props.project.version })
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
  // M7.2a: a 409 on the assignee list names who changed it last (Figma 182:28746).
  if (change.type === 'task' && change.actor) noteActor(change.id, members.value.find((m) => m.sub === change.actor)?.name ?? '')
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
// Until the board has loaded, the page's own prop knows the role: the header's New task button is
// there from the first paint, so nothing beside it (settings link, mute) shifts under a tap.
const editable = computed(() => roleCanEdit(board.loading.value && props.project.role ? props.project.role : board.role.value))
const manageable = computed(() => board.role.value === 'admin')

// ---- preferences ---------------------------------------------------------------------------
const prefs = ref<ViewPreferences>({})
// M7.3 (Figma 167:26610): a saved view goes over these preferences while it is on; view_preferences
// keeps saving the person's own (default) view settings — `persisted` — never the saved view's.
const savedViews = useSavedViews({
  slug: props.workspace.slug,
  projectId: props.project.id,
  viewType: () => (['list', 'board', 'calendar', 'table', 'timeline'].includes(props.view) ? (props.view as 'list' | 'board' | 'calendar' | 'table' | 'timeline') : null),
  prefs,
  navigate: (view) => router.visit(viewHref(props.workspace.slug, props.project.id, view)),
})
let saveTimer: ReturnType<typeof setTimeout> | undefined
// Only a person's own change is saved: never before the saved settings arrived (a failed load
// must not overwrite them with defaults), and never the defaults themselves.
let lastSaved: string | null = null
async function savePrefs(keepalive = false) {
  clearTimeout(saveTimer)
  saveTimer = undefined
  const value = savedViews.persisted.value
  const json = stableJson(value)
  if (lastSaved === null || json === lastSaved) return
  try {
    await api.savePreferences(props.project.id, value, keepalive)
    lastSaved = json
  } catch {
    toast({ variant: 'error', title: t('project.toast.prefsFailed') })
  }
}
// A change is saved after a short pause. A later change (a scroll, another click) rides along with
// the save already waiting instead of postponing it — a choice is never held back by scrolling.
watch(savedViews.persisted, (value) => {
  if (lastSaved === null || stableJson(value) === lastSaved || saveTimer !== undefined) return
  saveTimer = setTimeout(() => void savePrefs(), 500)
}, { deep: true })
// Leaving the page (reload, close, another page) sends a waiting change at once, so it is kept.
function flushPrefs() {
  if (saveTimer !== undefined) void savePrefs(true)
}
window.addEventListener('pagehide', flushPrefs)
onBeforeUnmount(() => {
  window.removeEventListener('pagehide', flushPrefs)
  flushPrefs()
})

// M7.2a (Figma 182:28632, rule 2): who may be assigned here (a private project: its members). Read
// once the person may edit tasks; everyone else in the workspace is shown locked in the pickers. If it
// cannot be read, nobody is locked — the server's 422 (assignee_cannot_see) still reverts and says why.
const assignableSubs = ref<string[] | null>(null)
const blockedAssignees = computed(() => (assignableSubs.value === null ? [] : members.value.map((m) => m.sub).filter((sub) => !assignableSubs.value!.includes(sub))))
provideBlockedAssignees(props.project.id, blockedAssignees)
let assignableAsked = false
async function loadAssignable(): Promise<void> {
  assignableAsked = true
  try {
    assignableSubs.value = (await api.assignable(props.project.id)).data
  } catch (error) {
    // Not silent: nobody is locked (the server still refuses a non-member), and the console says why.
    console.warn('[ventTask] could not read who may be assigned in this project; nobody is shown locked', error)
    assignableSubs.value = null
  }
}
watch(() => board.role.value, (role) => {
  if (!assignableAsked && roleCanEdit(role)) void loadAssignable()
}, { immediate: true })

onMounted(async () => {
  const [, , loaded] = await Promise.all([
    board.load(),
    api.members().then((r) => (members.value = r.data)).catch(() => toast({ variant: 'error', title: t('project.toast.membersFailed') })),
    api.preferences(props.project.id).then((r) => r.data).catch(() => null),
  ])
  if (loaded !== null) {
    // "Done" starts collapsed in the list until the person decides (UI/UX 5.3) — a default, not saved.
    const initial = loaded.collapsed === undefined ? { ...loaded, collapsed: board.sections.value.filter((s) => s.is_done_column).map((s) => s.id) } : loaded
    lastSaved = stableJson(initial)
    // A choice made while the settings were loading wins over them (and is saved by the watcher).
    prefs.value = { ...initial, ...prefs.value }
    // A saved view opened before they arrived keeps these as the default (never the empty ones).
    savedViews.rebaseDefaults(initial)
    await nextTick()
    if (props.view === 'board' && initial.board_scroll) boardRef.value?.scroller?.scrollTo({ left: initial.board_scroll })
  }
  // M7.3 dev note 1: ?view={id} opens a saved view over the person's settings (settings unknown: over the defaults).
  if (!pageView.value) await savedViews.fromUrl()
})
// The Views pill names the views and knows what this person may save from the first paint.
onMounted(() => {
  if (!pageView.value) void savedViews.load()
})

// ---- M7.3: saved views (Figma 167:26610) -------------------------------------------------------------
const saveDialog = ref<{ name: string; personalOnly: boolean } | null>(null)
const manageOpen = ref(false)
function openSave(kind: 'new' | 'copy' | 'personal') {
  const active = savedViews.active.value
  saveDialog.value = { name: kind === 'new' || !active ? '' : active.name, personalOnly: kind === 'personal' }
}
async function saveView(name: string, shared: boolean) {
  saveDialog.value = null
  await savedViews.create(name, shared)
}
function sortLabel(sort: NonNullable<ViewPreferences['sort']>): string {
  if (sort.field.startsWith('field:')) return t(`project.sort.field_${sort.dir}`, { field: extras.value?.fields.find((f) => f.id === sort.field.slice(6))?.name ?? '' })
  return sort.field === 'position' ? t('project.sort.position') : t(`project.sort.${sort.field}_${sort.dir}`)
}
/** Dev note 2: what the view saves — its type, how many filters, the sort, the grouping, lanes, card. */
const saveSummary = computed(() => {
  const config = configOf(prefs.value, props.view === 'table' || props.view === 'timeline' ? props.view : null)
  const parts = [t(`project.views.${pageView.value ? 'list' : props.view}`), t('savedViews.summary.filters', { count: filterCount(config) })]
  if (config.sort) parts.push(props.view === 'table' ? tableSortLabel.value : t('savedViews.summary.sort', { sort: sortLabel(config.sort) }))
  if (props.view === 'list' || props.view === 'table') parts.push(t(`project.group.${config.group ?? 'section'}`))
  if (props.view === 'board' && config.lanes) parts.push(t('savedViews.summary.lanes', { by: config.lanes.by === 'field' ? (laneField.value?.name ?? '') : t(`lanes.by.${config.lanes.by}`) }))
  if (props.view === 'board' && config.card) parts.push(t('savedViews.summary.card'))
  // M7.5: the Timeline's zoom and grouping (its own words, loaded with the view).
  if (props.view === 'timeline') parts.push(t(`timeline.zoomLevel.${config.zoom ?? 'week'}`), t('timeline.group', { by: t(`timeline.groupBy.${config.timeline_group ?? 'section'}`) }))
  return parts.join(' · ')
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
// ---- M6.3 N6: the status pill and "Post a status update" (Figma 140:21393); ?status=1 opens it ----
const isPhone = useMediaQuery('(max-width: 767.98px)')
const statusOpen = ref(typeof window !== 'undefined' && new URL(window.location.href).searchParams.get('status') === '1')
const mentionPeople = computed(() => members.value.map((m) => ({ id: m.sub, label: m.name })))
function onStatus(status: ProjectStatus | null, confirmed = false) {
  projectState.value.status = status
  // The sidebar's dot reads the server: once it has the change.
  if (confirmed) sidebarChanged()
}

// ---- M6.3 N2: card appearance (Figma 139:19947) — mine over the project's default -----------------
const projectCard = computed<ResolvedCard>(() => resolveCard(null, projectState.value.card_defaults, extras.value?.fields ?? []))
const card = computed<ResolvedCard>(() => resolveCard(prefs.value.card, projectState.value.card_defaults, extras.value?.fields ?? []))
const boardChips = computed(() => {
  const out: Record<string, { text: string; color: string | null }[]> = {}
  const data = extras.value
  if (!data) return out
  const byId = new Map(labelList.value.map((l) => [l.id, l]))
  const shown = card.value.fields.map((id) => data.fields.find((f) => f.id === id)).filter((f): f is CustomField => f !== undefined)
  for (const task of board.tasks.value) {
    const list: { text: string; color: string | null }[] = []
    if (card.value.labels) {
      for (const id of data.labels[task.id] ?? []) {
        const label = byId.get(id)
        if (label) list.push({ text: label.name, color: hueVar(label.color) })
      }
    }
    for (const field of shown) {
      const text = displayValue(field, data.values[task.id]?.[field.id], locale.value, peopleNames.value)
      if (text !== '') list.push({ text: field.type === 'checkbox' ? field.name : text, color: null })
    }
    if (list.length > 0) out[task.id] = list
  }
  return out
})
function setCard(next: ResolvedCard) {
  prefs.value = { ...prefs.value, card: cardOf(next) }
}
function resetCard() {
  const { card: _mine, ...rest } = prefs.value
  prefs.value = { ...rest, card: null }
}
async function setCardDefault(next: ResolvedCard) {
  const before = projectState.value.card_defaults
  projectState.value.card_defaults = cardOf(next)
  try {
    const { data } = await projectSettingsApi(props.workspace.slug, props.project.id).update(projectState.value.version, { card_defaults: cardOf(next) })
    projectState.value.version = data.version
    resetCard()
    toast({ variant: 'success', title: t('card.defaultSaved') })
  } catch {
    projectState.value.card_defaults = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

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
  // M7.4 (dev note 4): the table sorts level after level (three at most).
  if (props.view === 'table') return sortRows(filtered, tableLevels.value, { locale: locale.value, sections: board.sections.value, extras: extras.value, people: peopleNames.value, timeZone: timeZone.value })
  const sort = prefs.value.sort
  if (!sort?.field.startsWith('field:')) return sortTasks(filtered, sort, locale.value, timeZone.value)
  return sortByField(filtered, extras.value?.fields.find((f) => f.id === sort.field.slice(6)), extras.value?.values ?? {}, sort.dir, locale.value, peopleNames.value)
})
const groups = computed<TaskGroup[]>(() => groupTasks(visibleTasks.value, board.sections.value, props.view === 'board' ? 'section' : (prefs.value.group ?? 'section'), today.value, timeZone.value))
const doneCount = computed(() => board.tasks.value.filter((x) => x.completed).length)

// ---- M7.4: the Table view (Figma 167:26614) — its layout lives in the preferences / a table view ----
const tableReady = ref(false)
onMounted(() => {
  if (props.view === 'table') void loadNamespace('table').then(() => (tableReady.value = true)).catch(() => undefined)
})
const tableRef = ref<{ focusTask: (id: string) => Promise<void> }>()
const tableColumns = computed<ColumnKey[]>(() => resolveColumns(prefs.value.columns, extras.value?.fields ?? []))
const tableLevels = computed(() => levelsOf(prefs.value))
const columnName = (key: ColumnKey): string => (key.startsWith('field:') ? (extras.value?.fields.find((f) => f.id === key.slice(6))?.name ?? '') : t(`table.column.${key}`))
function setTableLayout(patch: { columns?: ColumnKey[]; widths?: Record<string, number> }): void {
  prefs.value = { ...prefs.value, ...(patch.columns ? { columns: patch.columns } : {}), ...(patch.widths ? { widths: patch.widths } : {}) }
}
function resetTableLayout(): void {
  const { columns: _c, widths: _w, ...rest } = prefs.value
  prefs.value = rest
}
function setTableSort(levels: SortLevel[]): void {
  // The Table's own levels: the list's sort is never touched from here (review).
  const { table_sort: _levels, ...rest } = prefs.value
  prefs.value = { ...rest, ...(levels.length > 0 ? { table_sort: levels } : {}) }
}
const columnsOpen = ref(false)
const tableEdits = useTableEdits({ board, slug: props.workspace.slug, extras, columnName, reloadExtras: () => loadExtras() })
/** "Sort: Due date ↑, Priority ↓" (Intl joins the levels in the reader's language). */
const tableSortLabel = computed(() => {
  if (tableLevels.value.length === 0) return t('table.bar.sortNone')
  const nameOfField = (field: string) => (field === 'created' ? t('table.column.created') : columnName((field === 'assignee' ? 'assignees' : field) as ColumnKey))
  const parts = tableLevels.value.map((l) => t(l.dir === 'asc' ? 'table.bar.levelAsc' : 'table.bar.levelDesc', { column: nameOfField(l.field) }))
  return t('table.bar.sort', { levels: new Intl.ListFormat(locale.value, { type: 'unit', style: 'narrow' }).format(parts) })
})
const tableSortItems = computed<VtMenuItem[]>(() => [
  { key: 'position:asc', label: t('table.bar.clearSort') },
  ...tableColumns.value.flatMap((key) => {
    const field = key === 'assignees' ? 'assignee' : key
    if (key === 'labels' || (key.startsWith('field:') && extras.value?.fields.find((f) => f.id === key.slice(6))?.type === 'multi_select')) return []
    return [
      { key: `${field}:asc`, label: t('table.bar.levelAsc', { column: columnName(key) }) },
      { key: `${field}:desc`, label: t('table.bar.levelDesc', { column: columnName(key) }) },
    ]
  }),
])
function chooseTableSort(key: string): void {
  const at = key.lastIndexOf(':')
  const field = key.slice(0, at)
  setTableSort(field === 'position' ? [] : [{ field: field as 'due', dir: key.slice(at + 1) as 'asc' }])
}
/** A column's "Filter by …": the Filter panel opens (its rows are the filters there are). */
function filterByColumn(): void {
  filterOpen.value = true
}
function selectAll(ids: string[]): void {
  selected.value = ids
}

const groupLabel = (group: TaskGroup): string => {
  if (group.section) return group.section.name
  const by = prefs.value.group ?? 'section'
  if (group.key === 'none') return by === 'assignee' ? t('project.assignee.none') : by === 'due' ? t('project.dueBucket.none') : by === 'priority' ? t('project.priority.none') : t('project.noSection')
  if (by === 'assignee') return members.value.find((m) => m.sub === group.key)?.name ?? group.key
  if (by === 'priority') return t(`project.priority.${group.key}`)
  return t(`project.dueBucket.${group.key}`)
}

// ---- M6.3 N1: swimlanes (Figma 140:20912) ----------------------------------------------------------
const laneBy = computed<LaneBy>(() => prefs.value.lanes?.by ?? 'none')
const laneField = computed(() => (laneBy.value === 'field' ? laneFields(extras.value?.fields).find((f) => f.id === prefs.value.lanes?.field) : undefined))
const sortedLabels = computed(() => [...labelList.value].sort((a, b) => a.name.localeCompare(b.name, locale.value)))
function laneLabel(key: string): string {
  const by = laneBy.value
  if (key === NO_LANE) return by === 'assignee' ? t('project.assignee.none') : by === 'priority' ? t('project.priority.none') : by === 'label' ? t('lanes.noLabel') : t('lanes.noValue', { field: laneField.value?.name ?? '' })
  if (by === 'assignee') return members.value.find((m) => m.sub === key)?.name ?? t('lanes.formerMember')
  if (by === 'priority') return t(`project.priority.${key}`)
  if (by === 'label') return labelList.value.find((l) => l.id === key)?.name ?? key
  return laneField.value?.options.find((o) => o.id === key)?.name ?? key
}
const lanes = computed<Lane[]>(() => {
  if (props.view !== 'board' || laneBy.value === 'none' || (laneBy.value === 'field' && !laneField.value)) return []
  return buildLanes(visibleTasks.value, board.sections.value, laneBy.value, { extras: extras.value, labels: sortedLabels.value, field: laneField.value, members: members.value, locale: locale.value })
})
const boardLanes = computed<BoardLane[] | null>(() =>
  lanes.value.length === 0 ? null : lanes.value.map((lane) => ({
    key: lane.key,
    label: laneLabel(lane.key),
    person: laneBy.value === 'assignee' && lane.key !== NO_LANE,
    note: lane.atLimit ? t('lanes.openAtLimit', { count: lane.open }) : t('lanes.open', { count: lane.open }),
    warn: lane.atLimit,
    columns: lane.columns,
  })),
)
const laneItems = computed<VtMenuItem[]>(() => [
  ...(['none', 'assignee', 'priority', 'label'] as const).map((by) => ({ key: by, label: t(`lanes.by.${by}`) })),
  ...laneFields(extras.value?.fields).map((f) => ({ key: `field:${f.id}`, label: t('lanes.byField', { field: f.name }) })),
])
const laneButton = computed(() => (laneBy.value === 'field' ? t('lanes.button', { by: laneField.value?.name ?? '' }) : t('lanes.button', { by: t(`lanes.by.${laneBy.value}`) })))
function chooseLanes(key: string) {
  const [by, field] = key.startsWith('field:') ? ['field' as const, key.slice(6)] : [key as LaneBy, undefined]
  prefs.value = { ...prefs.value, lanes: { by, ...(field ? { field } : {}), collapsed: [] } }
}
function toggleLane(key: string) {
  const current = prefs.value.lanes
  if (!current) return
  const collapsed = current.collapsed ?? []
  // The saved view keeps at most 20 collapsed lanes (the server's limit): the newest win.
  prefs.value = { ...prefs.value, lanes: { ...current, collapsed: collapsed.includes(key) ? collapsed.filter((k) => k !== key) : [...collapsed, key].slice(-20) } }
}

/** Writes a lane change (dev note 2: If-Match, optimistic, an Undo toast); false when refused. */
async function moveToLane(task: BoardTask, to: string, offerUndo = true): Promise<boolean> {
  const by = laneBy.value
  const from = laneKeyOf(task, by, extras.value, sortedLabels.value.map((l) => l.id), laneField.value?.id)
  const write = laneWrite(by, task, from, to, extras.value, laneField.value?.id)
  if (!write) return true
  const fields = fieldsApi(props.workspace.slug)
  const data = extras.value
  let ok = true
  if (write.kind === 'task') {
    const version = task.version
    await board.update(task.id, write.changes)
    ok = board.task(task.id)?.version !== version
  } else if (data) {
    const before = { labels: [...(data.labels[task.id] ?? [])], values: { ...(data.values[task.id] ?? {}) } }
    if (write.kind === 'labels') data.labels = { ...data.labels, [task.id]: write.ids }
    else data.values = { ...data.values, [task.id]: { ...(data.values[task.id] ?? {}), [write.fieldId]: write.value } }
    try {
      // Rule 7: the write bumps the task's version — the board keeps the new one for its next write.
      const version = write.kind === 'labels'
        ? (await fields.setLabels(task.id, write.ids, task.version)).meta?.version
        : (await fields.setValue(task.id, write.fieldId, write.value, task.version)).data?.version
      const now = board.task(task.id)
      if (now && typeof version === 'number' && version > now.version) board.applyServer({ ...now, version } as unknown as TaskPayload)
    } catch (error) {
      ok = false
      data.labels = { ...data.labels, [task.id]: before.labels }
      data.values = { ...data.values, [task.id]: before.values }
      const conflict = error instanceof HttpError && error.status === 409
      toast({ variant: conflict ? 'info' : 'error', title: conflict ? t('project.toast.conflict') : t('toast.saveFailed') })
      if (conflict) void board.load(true).then(loadExtras)
    }
  }
  if (ok) {
    await announce(t('lanes.moved', { title: task.title, lane: laneLabel(to) }))
    if (offerUndo) toast({ variant: 'undo', duration: 8000, title: t('lanes.moved', { title: task.title, lane: laneLabel(to) }), action: { label: t('actions.undo'), onAction: () => void undoLane(task.id, from) } })
  }
  return ok
}
async function undoLane(id: string, lane: string) {
  const task = board.task(id)
  if (task) await moveToLane(task, lane, false)
}
async function onDrop(id: string, sectionId: string, at: { afterId?: string | null; beforeId?: string | null }, lane?: string) {
  const task = board.task(id)
  if (!task) return
  await moveTo(id, sectionId, at)
  if (lane !== undefined) await moveToLane(board.task(id) ?? task, lane)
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
/** M7.2a: a cell's new assignee list is its own write (PUT …/assignees); everything else a PATCH. */
function updateTask(id: string, changes: Record<string, unknown>): void {
  if (Array.isArray(changes.assignees)) void board.setAssignees(id, changes.assignees as string[])
  else void board.update(id, changes)
}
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
    // M6.3 N1: with swimlanes on the board, "Move to lane" too (the keyboard's way across lanes).
    lanes: boardLanes.value ? { items: boardLanes.value.map((l) => ({ key: l.key, label: l.label })), of: (task) => laneKeyOf(board.task(task.id) ?? (task as BoardTask), laneBy.value, extras.value, sortedLabels.value.map((l) => l.id), laneField.value?.id) } : undefined,
    // M6.4 T5: commenters and up log time (a viewer does not).
    timerTask: timer.current?.elsewhere ? null : (timer.current?.task_id ?? null),
    can: { open: true, newTab: true, copyLink: true, complete: true, timer: board.role.value !== 'viewer', subtask: true, duplicate: true, template: props.workspace.role !== 'guest', followUp: true, convert: true, section: true, lane: true, project: true, assign: true, due: true, priority: true, remind: true, delete: true },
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
    moveToLane: (task, lane) => void moveToLane(board.task(task.id) ?? task, lane),
    intent: (task, intent) => {
      panelIntent.value = { id: task.id, intent }
      showTask(task.id)
    },
    reload: () => void board.load(true),
    clearSelection: () => (selected.value = []),
    slug: () => props.workspace.slug,
    project: () => ({ id: props.project.id, name: props.project.name }),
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
const listRef = ref<InstanceType<typeof TaskListType>>()
const boardRef = ref<InstanceType<typeof TaskBoardType>>()
// Closing the panel (Esc, ×, Back) hands focus back to the task's row or card (UI/UX 5.3).
watch(openTask, (now) => presence.look(now), { immediate: true }) // others see which task I have open
watch(openTask, (now, before) => {
  if (before && !now) void (props.view === 'board' ? boardRef.value?.focusTask(before) : props.view === 'table' ? tableRef.value?.focusTask(before) : listRef.value?.focusTask(before))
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
  const { section_id, ...extra } = newTaskTarget(pageView.value || props.view === 'table' ? 'list' : (props.view as 'list' | 'board' | 'calendar'), groups.value, prefs.value.group, today.value)
  const id = await board.create(section_id, t('project.untitledTask'), extra)
  if (!id) return
  freshTask.value = id
  clearTimeout(freshTimer)
  freshTimer = setTimeout(() => (freshTask.value = null), 1200)
  focusTitleOf.value = id
  showTask(id)
}

// M6.5 T6 (Figma 143:22216 + dev notes): "New task ▾" — the main part makes a blank task (B5), the
// chevron lists the task templates (the workspace's and mine); one goes in at the top of the same
// group as a blank one, its row at once, with an Undo. The project header's ▾ menu saves the
// project as a template (anyone but a guest; the dialog decides who may share it).
const contextMenu = useContextMenu()
const taskTemplates = ref<TemplateCard[] | null>(null)
const canUseTemplates = computed(() => props.workspace.role !== 'guest')
async function loadTaskTemplates(): Promise<TemplateCard[]> {
  if (taskTemplates.value === null) taskTemplates.value = (await templatesApi(props.workspace.slug).list('task', props.project.id)).data
  return taskTemplates.value
}
const forgetTaskTemplates = () => (taskTemplates.value = null)
onMounted(() => window.addEventListener(TEMPLATES_CHANGED, forgetTaskTemplates))
onBeforeUnmount(() => window.removeEventListener(TEMPLATES_CHANGED, forgetTaskTemplates))
async function openNewTaskMenu(event: MouseEvent) {
  const button = event.currentTarget as HTMLElement
  let list: TemplateCard[] = []
  try {
    ;[list] = await Promise.all([loadTaskTemplates(), loadOps()])
  } catch {
    toast({ variant: 'error', title: t('templates.gallery.loadFailed') })
  }
  // M6.10 (Figma 156:25999): Blank task (N), the templates, then "Manage task templates…".
  const items: ContextMenuItem[] = [
    { key: 'blank', label: t('templates.menu.blank'), icon: 'plus', shortcut: 'N', section: t('templates.menu.newTask'), testid: 'new-task-blank' },
    ...(list.length
      ? list.map((tpl, i): ContextMenuItem => ({
          key: `template:${tpl.id}`,
          label: tpl.name,
          icon: 'clipboard',
          meta: tpl.type && tpl.type !== 'task' ? t(`taskMenu.type.${tpl.type}`) : tpl.subtasks > 0 ? t('templates.menu.subtasks', { count: tpl.subtasks }) : undefined,
          divider: i === 0,
          testid: `new-task-template-${tpl.id}`,
        }))
      : [{ key: 'none', label: t('templates.menu.empty'), disabled: true, divider: true }]),
    { key: 'manage', label: opsReady.value ? t('projectops.menu.manage') : '…', icon: 'sliders', divider: true, testid: 'new-task-manage' },
  ]
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.right, box.bottom + 4, items, (item) => {
    if (item.key === 'blank') return void newTask()
    if (item.key === 'manage') return openTemplateManager(props.project.id, props.project.name, 'task')
    const tpl = list.find((x) => `template:${x.id}` === item.key)
    if (tpl) void applyTaskTemplate(tpl)
  }, button, { align: 'end', label: t('templates.menu.more') })
}
async function applyTaskTemplate(tpl: TemplateCard) {
  const { section_id } = newTaskTarget(pageView.value || props.view === 'table' ? 'list' : (props.view as 'list' | 'board' | 'calendar'), groups.value, prefs.value.group, today.value)
  const sectionId = section_id ?? null
  const id = await board.fromTemplate(sectionId, { title: tpl.title ?? tpl.name, type: tpl.type ?? 'task', subtasks: tpl.subtasks }, async () => {
    const res = await templatesApi(props.workspace.slug).applyToProject(props.project.id, tpl.id, sectionId)
    undo.offer({ token: res.undo_token, title: t('templates.menu.applied', { name: tpl.name }), onUndone: () => void board.load(true) })
    return res.data.task_id
  }, t('templates.menu.failed'))
  if (!id) return
  freshTask.value = id
  clearTimeout(freshTimer)
  freshTimer = setTimeout(() => (freshTask.value = null), 1200)
  showTask(id)
}
// M6.10 (Figma 156:26128, dev note 3 of 156:26360): the header ··· — Rename project, Add to
// favourites, Duplicate project…, Save as project template, Export…, Archive, Delete project. Renaming,
// archiving and deleting are the project admin's; duplicating is for whoever creates projects.
const opsReady = ref(false)
function loadOps(): Promise<void> {
  return loadNamespace('projectops').then(() => void (opsReady.value = true)).catch(() => undefined)
}
const opsDialog = ref<'duplicate' | 'export' | 'rename' | 'share' | null>(null)
async function openProjectMenu(event: MouseEvent) {
  const button = event.currentTarget as HTMLElement
  await loadOps()
  const guest = props.workspace.role === 'guest'
  const items: ContextMenuItem[] = [
    ...(props.projectAdmin ? [{ key: 'rename', label: t('projectops.header.rename'), icon: 'edit' as const, testid: 'header-menu-rename' }] : []),
    { key: 'favorite', label: starred.value ? t('sidebar.menu.unfavorite') : t('sidebar.menu.favorite'), icon: 'star', testid: 'header-menu-favorite' },
    // Closing review (security #3): duplicating copies the content — editors and up.
    ...(!guest && editable.value ? [{ key: 'duplicate', label: t('projectops.header.duplicate'), icon: 'copy' as const, divider: true, testid: 'header-menu-duplicate' }] : []),
    // M7.14: with no Claude project linked yet, editors link one from here (the chip's menu does the rest).
    ...(claudeLink.value?.canLink ? [{ key: 'claude', label: t('claudelink.menu.link'), icon: 'sparkle' as const, testid: 'header-menu-claude' }] : []),
    ...(canUseTemplates.value ? [{ key: 'template', label: t('projectops.header.saveTemplate'), icon: 'layers' as const, testid: 'header-menu-template' }] : []),
    { key: 'export', label: t('projectops.header.export'), icon: 'download', testid: 'header-menu-export' },
    // M6.6 E3: the forms are reached from here (lost from the menu in part 4; M6.10 part 6 puts it back).
    ...(props.projectAdmin ? [{ key: 'forms', label: t('forms.menuItem'), icon: 'clipboard' as const, testid: 'header-menu-forms' }] : []),
    // M7.9: the public board link (ADR-0023) — the project admin's to hand out.
    ...(props.projectAdmin ? [{ key: 'share', label: t('boardlinkMenu.share'), icon: 'globe' as const, testid: 'header-menu-share' }] : []),
    ...(props.projectAdmin && !props.project.archived ? [{ key: 'archive', label: t('projectops.header.archive'), icon: 'archive' as const, divider: true, testid: 'header-menu-archive' }] : []),
    ...(props.projectAdmin ? [{ key: 'delete', label: t('projectops.header.delete'), icon: 'trash' as const, danger: true, divider: !!props.project.archived, testid: 'header-menu-delete' }] : []),
  ]
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.left, box.bottom + 4, items, (item) => {
    if (item.key === 'favorite') return void toggleStar()
    if (item.key === 'claude') return claudeLink.value?.openDialog()
    if (item.key === 'template') return openSaveTemplate('project', props.project.id, props.project.name)
    if (item.key === 'rename' || item.key === 'duplicate' || item.key === 'export' || item.key === 'share') return void (opsDialog.value = item.key)
    if (item.key === 'archive') return void archiveProject()
    if (item.key === 'delete') return void deleteProject()
    if (item.key === 'forms') return void router.visit(`/w/${props.workspace.slug}/p/${props.project.id}/forms`)
  }, button, { label: t('projectops.header.label') })
}
async function archiveProject() {
  try {
    const res = await sidebarApi(props.workspace.slug).archive(props.project.id)
    undo.offer({ token: res.undo_token, title: t('projectops.header.archived', { name: props.project.name }), onUndone: () => router.reload() })
    sidebarChanged()
    router.reload()
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
async function deleteProject() {
  try {
    const res = await projectSettingsApi(props.workspace.slug, props.project.id).remove()
    const { slug } = props.workspace
    const id = props.project.id
    undo.offer({ token: res.undo_token, title: t('projectops.header.deleted', { name: props.project.name }), onUndone: () => { sidebarChanged(); router.visit(`/w/${slug}/p/${id}`) } })
    sidebarChanged()
    router.visit(`/w/${slug}`)
  } catch {
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
const renameValue = ref('')
watch(opsDialog, (d) => d === 'rename' && (renameValue.value = props.project.name))
async function renameProject() {
  const name = renameValue.value.trim()
  opsDialog.value = null
  if (name === '' || name === props.project.name) return
  try {
    await projectSettingsApi(props.workspace.slug, props.project.id).update(props.project.version, { name })
    sidebarChanged()
    router.reload()
  } catch (error) {
    toast({ variant: 'error', title: error instanceof HttpError && error.status === 409 ? t('projectSettings.conflict') : t('toast.saveFailed') })
  }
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
          <button type="button" class="head__star" aria-haspopup="menu" :aria-label="t('templates.projectMenu.label')" :title="t('templates.projectMenu.label')" data-testid="project-header-menu" @click="openProjectMenu">
            <VtIcon name="chevron-down" :size="18" />
          </button>
          <ClaudeProjectLink ref="claudeLink" :slug="workspace.slug" subject-type="project" :subject-id="project.id" :backlink="`/w/${workspace.slug}/p/${project.id}`" variant="header" />
          <StatusPill v-if="!isPhone && (projectState.status || projectAdmin)" :status="projectState.status" @open="statusOpen = true" />
        </div>
        <p class="head__meta"><template v-if="project.description">{{ project.description }} · </template>{{ t('project.progress', { done: doneCount, total: board.tasks.value.length }) }}</p>
      </div>
      <span v-if="presence.others.value.length" class="head__presence" role="group" :aria-label="t('realtime.alsoHere')">
        <VtAvatar v-for="m in presence.others.value" :key="m.sub" :name="m.name" size="sm" :title="m.name" :alt="m.name" />
      </span>
      <button type="button" class="head__mute" :aria-pressed="muted" :aria-label="t(muted ? 'inbox.unmute' : 'inbox.mute')" :title="t(muted ? 'inbox.unmute' : 'inbox.mute')" @click="toggleMute"><VtIcon :name="muted ? 'bell' : 'bell'" :size="16" /><span class="sr">{{ t(muted ? 'inbox.unmute' : 'inbox.mute') }}</span><span v-if="muted" class="head__muted">{{ t('inbox.muted') }}</span></button>
      <!-- M7.8: the project's automations — for everyone who sees the project (the admin manages them there). -->
      <Link :href="`/w/${workspace.slug}/p/${project.id}/automations`" class="head__mute" :aria-label="t('project.automations')" :title="t('project.automations')" data-testid="project-automations"><VtIcon name="zap" :size="16" /></Link>
      <Link v-if="projectAdmin" :href="`/w/${workspace.slug}/p/${project.id}/settings`" class="head__mute" :aria-label="t('project.settings')" :title="t('project.settings')"><VtIcon name="sliders" :size="16" /></Link>
      <span v-if="editable" class="split">
        <VtButton icon="plus" data-testid="project-new-task" @click="newTask">{{ t('project.newTask') }}</VtButton>
        <VtButton v-if="canUseTemplates" class="split__more" icon="chevron-down" aria-haspopup="menu" :aria-label="t('templates.menu.more')" :title="t('templates.menu.more')" data-testid="project-new-task-more" @click="openNewTaskMenu" />
      </span>
    </header>

    <!-- Phone: the title row has no room — the status pill gets its own line under it. -->
    <div v-if="isPhone && (projectState.status || projectAdmin)" class="head__statusline"><StatusPill :status="projectState.status" @open="statusOpen = true" /></div>

    <div class="bar">
      <nav class="tabs" :aria-label="t('project.views.label')">
        <Link :href="`/w/${workspace.slug}/p/${project.id}`" class="tab" :aria-current="view === 'list' ? 'page' : undefined">{{ t('project.views.list') }}</Link>
        <Link :href="`/w/${workspace.slug}/p/${project.id}/board`" class="tab" :aria-current="view === 'board' ? 'page' : undefined">{{ t('project.views.board') }}</Link>
        <Link v-if="calendarEnabled !== false" :href="`/w/${workspace.slug}/p/${project.id}/calendar`" class="tab" :aria-current="view === 'calendar' ? 'page' : undefined">{{ t('project.views.calendar') }}</Link>
        <span v-else class="tab is-unavailable" aria-disabled="true" :title="t('calendar.notInPlan')">{{ t('project.views.calendar') }}</span>
        <Link :href="`/w/${workspace.slug}/p/${project.id}/table`" class="tab" :aria-current="view === 'table' ? 'page' : undefined" data-testid="tab-table">{{ t('project.views.table') }}</Link>
        <Link v-if="timelineEnabled !== false" :href="`/w/${workspace.slug}/p/${project.id}/timeline`" class="tab" :aria-current="view === 'timeline' ? 'page' : undefined" data-testid="tab-timeline">{{ t('project.views.timeline') }}</Link>
        <span v-else class="tab is-unavailable" aria-disabled="true" :title="t('project.views.timelineNotInPlan')">{{ t('project.views.timeline') }}</span>
        <Link :href="`/w/${workspace.slug}/p/${project.id}/messages`" class="tab" :aria-current="view === 'messages' ? 'page' : undefined" data-testid="tab-messages">{{ t('project.views.messages') }}</Link>
        <Link :href="`/w/${workspace.slug}/p/${project.id}/docs`" class="tab" :aria-current="view === 'docs' ? 'page' : undefined" data-testid="tab-docs">{{ t('project.views.docs') }}</Link>
        <Link :href="`/w/${workspace.slug}/p/${project.id}/workload`" class="tab" :aria-current="view === 'workload' ? 'page' : undefined" data-testid="tab-workload">{{ t('project.views.workload') }}</Link>
        <Link :href="`/w/${workspace.slug}/p/${project.id}/dashboard`" class="tab" :aria-current="view === 'dashboard' ? 'page' : undefined" data-testid="tab-dashboard">{{ t('project.views.dashboard') }}</Link>
      </nav>
      <div v-if="!pageView" class="tools">
        <SavedViewsMenu
          :views="savedViews.views.value"
          :meta="savedViews.meta.value"
          :active-id="savedViews.active.value?.id ?? null"
          :active-name="savedViews.active.value?.name ?? null"
          :modified="savedViews.modified.value"
          :can-update="savedViews.active.value?.can_edit === true"
          :load-failed="savedViews.loadFailed.value"
          :guest="workspace.role === 'guest'"
          :locale="locale"
          @open="savedViews.load"
          @retry="savedViews.load"
          @select="savedViews.select"
          @save-as="openSave('new')"
          @update="savedViews.update"
          @manage="manageOpen = true"
        />
        <VtBadge v-if="savedViews.modified.value" tone="warning" data-testid="saved-view-modified">{{ t('savedViews.modified') }}</VtBadge>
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
              <!-- M7.2a (Figma 182:28707): a person matches a task whichever assignee they are. -->
              <p class="filter__hint">{{ t('project.filter.anyAssignee') }}</p>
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
        <template v-if="view === 'table' && tableReady">
          <VtMenu :items="tableSortItems" :label="t('project.sort.title')" align="end" @select="(item) => chooseTableSort(item.key)">
            <template #trigger="slot"><button type="button" class="tool" :class="{ 'is-on': tableLevels.length > 0 }" v-bind="slot" data-testid="table-sort"><VtIcon name="list" :size="16" />{{ tableSortLabel }}</button></template>
          </VtMenu>
          <VtMenu :items="groupItems" :label="t('project.group.title')" align="end" @select="(item) => (prefs = { ...prefs, group: item.key as 'section' })">
            <template #trigger="slot"><button type="button" class="tool" v-bind="slot" data-testid="table-group"><VtIcon name="layers" :size="16" />{{ t('table.bar.group', { group: t(`project.group.${prefs.group ?? 'section'}`) }) }}</button></template>
          </VtMenu>
          <VtPopover v-model:open="columnsOpen" :label="t('table.picker.title')" placement="bottom-end">
            <template #trigger><span class="tool" data-testid="table-columns"><VtIcon name="columns" :size="16" />{{ t('table.bar.columns') }}</span></template>
            <ColumnPicker :columns="tableColumns" :fields="extras?.fields ?? []" :locale="locale" :name-of="columnName" @change="(columns) => setTableLayout({ columns })" @reset="resetTableLayout" @close="columnsOpen = false" />
          </VtPopover>
        </template>
        <VtMenu v-if="view !== 'table'" :items="sortItems" :label="t('project.sort.title')" align="end" @select="(item) => { const at = item.key.lastIndexOf(':'); prefs = { ...prefs, sort: { field: item.key.slice(0, at) as 'due', dir: item.key.slice(at + 1) as 'asc' } } }">
          <template #trigger="slot"><button type="button" class="tool" v-bind="slot"><VtIcon name="sliders" :size="16" />{{ t('project.sort.title') }}</button></template>
        </VtMenu>
        <VtMenu v-if="view === 'board'" :items="laneItems" :label="t('lanes.title')" align="end" @select="(item) => chooseLanes(item.key)">
          <template #trigger="slot"><button type="button" class="tool" :class="{ 'is-on': laneBy !== 'none' }" v-bind="slot" data-testid="swimlanes"><VtIcon name="layers" :size="16" />{{ laneButton }}</button></template>
        </VtMenu>
        <CardAppearance
          v-if="view === 'board'"
          :card="card"
          :project-default="projectCard"
          :fields="extras?.fields ?? []"
          :can-set-default="manageable"
          @change="setCard"
          @reset="resetCard"
          @set-default="setCardDefault"
        />
        <VtMenu v-if="view === 'list'" :items="groupItems" :label="t('project.group.title')" align="end" @select="(item) => (prefs = { ...prefs, group: item.key as 'section' })">
          <template #trigger="slot"><button type="button" class="tool" v-bind="slot"><VtIcon name="layers" :size="16" />{{ t('project.group.title') }}</button></template>
        </VtMenu>
      </div>
    </div>

    <!-- M7.3 dev note 3 (Figma 168:26797): what to do with the changes to the open view. -->
    <div v-if="!pageView && savedViews.active.value && savedViews.modified.value" class="viewmod" role="group" :aria-label="t('savedViews.bar.label', { name: savedViews.active.value.name })" data-testid="saved-view-changes">
      <template v-if="savedViews.active.value.can_edit">
        <VtButton variant="secondary" size="sm" icon="refresh" data-testid="saved-view-update" @click="savedViews.update">{{ t('savedViews.bar.update') }}</VtButton>
        <VtButton variant="ghost" size="sm" icon="plus" data-testid="saved-view-save-new" @click="openSave('copy')">{{ t('savedViews.bar.saveAsNew') }}</VtButton>
      </template>
      <VtButton v-else-if="savedViews.meta.value.can_save_personal" variant="secondary" size="sm" icon="plus" data-testid="saved-view-save-personal" @click="openSave('personal')">{{ t('savedViews.bar.saveAsPersonal') }}</VtButton>
      <VtButton variant="ghost" size="sm" icon="x" data-testid="saved-view-reset" @click="savedViews.reset">{{ t('savedViews.bar.reset') }}</VtButton>
    </div>
    <!-- Dev note 5 (Figma 168:27036): a ?view= that cannot be opened — the default view is shown. -->
    <VtBanner v-if="!pageView && savedViews.unavailable.value" tone="warning" :title="t('savedViews.unavailable.title')" :description="t('savedViews.unavailable.text')" data-testid="saved-view-unavailable" />

    <MessagesView v-if="view === 'messages'" :slug="workspace.slug" :project-id="project.id" :me="me" :people="mentionPeople" :locale="locale" :time-zone="timeZone" />
    <FormsView v-else-if="view === 'forms'" :slug="workspace.slug" :project-id="project.id" :members="members.map((m) => ({ sub: m.sub, name: m.name }))" />
    <DocsView v-else-if="view === 'docs'" :slug="workspace.slug" :project-id="project.id" :people="mentionPeople" :locale="locale" :time-zone="timeZone" :project-admin="project.role === 'admin'" :workspace-admin="workspace.role === 'owner' || workspace.role === 'admin'" :project-private="project.visibility === 'private'" />
    <WorkloadGrid v-else-if="view === 'workload'" :slug="workspace.slug" :project-id="project.id" :me="me" :locale="locale" :time-zone="timeZone ?? 'UTC'" />
    <DashboardView v-else-if="view === 'dashboard'" :slug="workspace.slug" :project-id="project.id" :locale="locale" />
    <TaskTimeline
      v-else-if="view === 'timeline'"
      :tasks="visibleTasks"
      :sections="board.sections.value"
      :group-by="prefs.timeline_group ?? 'section'"
      :zoom="prefs.zoom ?? 'week'"
      :today="today"
      :locale="locale"
      :week-start="weekStart"
      :time-zone="timeZone"
      :can-edit="editable"
      :read-only="isPhone"
      :loading="board.loading.value"
      :failed="board.failed.value"
      :names="peopleNames"
      :menu="taskMenu"
      :href-of="taskHref"
      :write="(id: string, changes: Record<string, unknown>) => board.update(id, changes, () => undefined)"
      @open="showTask"
      @zoom="(zoom: 'day' | 'week' | 'month') => (prefs = { ...prefs, zoom })"
      @group="(by: 'section' | 'assignee') => (prefs = { ...prefs, timeline_group: by })"
      @retry="board.load()"
    />
    <TaskTable
      v-else-if="view === 'table'"
      ref="tableRef"
      :groups="groups"
      :collapsed="prefs.collapsed ?? []"
      :selected="selected"
      :columns="tableColumns"
      :widths="prefs.widths ?? {}"
      :levels="tableLevels"
      :group="prefs.group ?? 'section'"
      :members="members"
      :sections="board.sections.value"
      :labels="labelList"
      :extras="extras"
      :can-edit="editable"
      :today="today"
      :locale="locale"
      :week-start="weekStart"
      :time-zone="timeZone"
      :me="me"
      :group-label="groupLabel"
      :column-name="columnName"
      :href-of="taskHref"
      :menu="taskMenu"
      :fresh="freshTask"
      :loading="board.loading.value"
      :filtered="activeFilters > 0"
      :phone="isPhone"
      @toggle-group="toggleGroup"
      @select="select"
      @select-all="selectAll"
      @open="showTask"
      @create="createIn"
      @edit="tableEdits.edit"
      @layout="setTableLayout"
      @sort="setTableSort"
      @group="(g: 'section' | 'assignee' | 'priority' | 'due') => (prefs = { ...prefs, group: g })"
      @filter="filterByColumn"
      @picker="columnsOpen = true"
      @clear-filters="prefs = { ...prefs, filter: {} }"
    />
    <ListSkeleton v-else-if="board.loading.value" />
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
      @update="(id, changes) => updateTask(id, changes)"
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
      :names="peopleNames"
      @open="showTask"
      @update="(id, changes) => updateTask(id, changes)"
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
      :chips="boardChips"
      :time-zone="timeZone"
      :fresh="freshTask"
      :me="me"
      :card="card"
      :lanes="boardLanes"
      :collapsed-lanes="prefs.lanes?.collapsed ?? []"
      :menu="taskMenu"
      :href-of="taskHref"
      :selected="selected"
      @select="select"
      @drop="onDrop"
      @toggle-lane="toggleLane"
      @scroll-x="onBoardScroll"
      @update="(id, changes) => updateTask(id, changes)"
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

    <DuplicateProjectDialog v-if="opsDialog === 'duplicate'" :slug="workspace.slug" :project="{ id: project.id, name: project.name }" :today="today" :comments-allowed="project.visibility !== 'private' || projectAdmin" @close="opsDialog = null" />
    <ShareBoardDialog v-if="opsDialog === 'share'" :slug="workspace.slug" :project="{ id: project.id, name: project.name }" @close="opsDialog = null" />
    <ExportProjectDialog v-if="opsDialog === 'export'" :slug="workspace.slug" :project="{ id: project.id, name: project.name }" :today="today" :workspace-admin="workspace.role === 'owner' || workspace.role === 'admin'" @close="opsDialog = null" />
    <VtModal :open="opsDialog === 'rename'" :title="opsReady ? t('projectops.header.renameTitle') : ''" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => !v && (opsDialog = null)">
      <form data-testid="rename-project" @submit.prevent="renameProject">
        <VtInput v-model="renameValue" maxlength="120" autofocus :aria-label="opsReady ? t('projectops.header.projectName') : ''" data-testid="rename-project-name" />
      </form>
      <template #footer>
        <VtButton variant="ghost" @click="opsDialog = null">{{ t('actions.cancel') }}</VtButton>
        <VtButton :disabled="renameValue.trim() === ''" data-testid="rename-project-save" @click="renameProject">{{ t('projectops.manager.save') }}</VtButton>
      </template>
    </VtModal>
    <SaveViewDialog
      v-if="saveDialog"
      :open="saveDialog !== null"
      :initial-name="saveDialog.name"
      :can-share="savedViews.meta.value.can_save_shared"
      :personal-only="saveDialog.personalOnly"
      :summary="saveSummary"
      @close="saveDialog = null"
      @save="saveView"
    />
    <ManageViewsDialog
      v-if="manageOpen"
      :open="manageOpen"
      :views="savedViews.views.value ?? []"
      @close="manageOpen = false"
      @rename="savedViews.rename"
      @move="savedViews.move"
      @remove="savedViews.remove"
    />
    <StatusDialog v-if="statusOpen" v-model:open="statusOpen" :slug="workspace.slug" :project-id="project.id" :status="projectState.status" :people="mentionPeople" @status="onStatus" />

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
.split {
  display: inline-flex;
  flex: none;
  gap: calc(var(--vt-space-1) / 4);
}
.split :deep(.split__more) {
  padding-inline: var(--vt-space-2);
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
.head__statusline {
  display: flex;
  margin-top: calc(var(--vt-space-2) * -1);
}
.head__name {
  min-width: 0;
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
  min-width: 0;
  max-width: 100%;
  margin-right: auto;
  /* M6.6: seven tabs — on a phone they scroll sideways instead of widening the page. */
  overflow-x: auto;
  scrollbar-width: none;
}
.tab {
  flex: none;
  padding: calc(var(--vt-space-2) + var(--vt-space-1) / 2) calc(var(--vt-space-1) / 2);
  white-space: nowrap;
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
.tool.is-on {
  color: var(--vt-text-primary);
  background: var(--vt-surface-2);
  box-shadow: inset 0 0 0 1px var(--vt-border-strong);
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
.viewmod {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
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
.filter__hint {
  margin: 0;
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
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
