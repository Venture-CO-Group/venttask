<script setup lang="ts">
import { timer } from '@/time/timer'
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import { VtButton, VtIcon, VtMenu, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import { defaultWeekStart } from '@/i18n/format'
import ListSkeleton from '@/components/ListSkeleton.vue'
import AppShell from '@/layouts/AppShell.vue'
import MomentumLine from '@/components/MomentumLine.vue'
import QuickAdd from '@/myday/QuickAdd.vue'
import { useUndo } from '@/composables/useUndo'
import { onChanges } from '@/realtime/channels'
import { QueuedOffline } from '@/offline/queue'
import { taskWrite } from '@/offline/labels'
import { myDayApi, type DayItem, type MyDayAnswer } from '@/myday/api'
import { projectApi, type TaskPayload } from '@/project/api'
import { shortDate, todayIn } from '@/project/dates'
import type { Member } from '@/project/types'
import type { ShellProps, WorkspaceItem } from '@/shell'
import { sidebarApi, type RecentItem } from '@/sidebar/api'
import { onOpenTask } from '@/richtext/taskRefs'
import { isTyping } from '@/composables/useHotkeys'
import { HttpError } from '@/http'
import BulkBar from '@/project/BulkBar.vue'
import { longPress, useTaskMenu, type PanelIntent } from '@/project/useTaskMenu'
// The list, the board and the task panel are their own chunks: a first visit loads only what it shows (the bundle budget).
const TaskPanel = defineAsyncComponent(() => import('@/project/TaskPanel.vue'))

/**
 * My Day (spec 6, UI/UX 5.1; Figma 112:736): across all my workspaces (or one), in four blocks —
 * Overdue, Today (with what I finished today), Next 7 days, Later. "Do today" plans a task for
 * today without touching its due date; Today keeps my own order (drag, or ⌘↑↓).
 */
const props = defineProps<{ workspace: WorkspaceItem; alone?: boolean }>()
// M6.1 U2; M6.10 (Figma 152:25696 + dev note 1 of 152:25876): "Jump back in" — the last 5 tasks and
// projects I opened in this workspace, the ⌘K recents (the server's list: only what I may still see).
// Only a shortcut: it hides when empty.
// Its own chunk: it shows only once the recents arrive (and My Day's first bundle has a budget).
const JumpBackIn = defineAsyncComponent(() => import('@/myday/JumpBackIn.vue'))
// M6.10 (Figma 153:25699, 153:25790): an approval row decides inline — its own chunk and words, only
// approvals need it. A decided row stays on the day for the server's Undo window (60 s), even if the
// day read again no longer lists it (an approved one is done).
const DayApproval = defineAsyncComponent(() => import('@/tasklevel/DayApproval.vue'))
const held = ref<{ item: DayItem; block: BlockKey }[]>([])
function hold(item: DayItem, block: BlockKey) {
  held.value = [...held.value.filter((h) => h.item.id !== item.id), { item, block }]
  setTimeout(() => (held.value = held.value.filter((h) => h.item !== item)), 60_000)
}
const jumpBack = ref<RecentItem[]>([])
const showJump = computed(() => !loading.value && jumpBack.value.length > 0)
onMounted(() => {
  sidebarApi(props.workspace.slug).recent(5).then(({ data }) => (jumpBack.value = data)).catch(() => (jumpBack.value = []))
})
// spec 12 step 4: while one is alone in the workspace, a quiet reminder to invite the team (hidden per device).
const reminderKey = computed(() => `venttask.invite-reminder.${props.workspace.id}`)
const reminderHidden = ref(false)
try {
  reminderHidden.value = window.localStorage.getItem(reminderKey.value) === '1'
} catch {
  reminderHidden.value = false
}
function hideReminder() {
  reminderHidden.value = true
  try {
    window.localStorage.setItem(reminderKey.value, '1')
  } catch {
    // storage unavailable: hidden for this visit only
  }
}
const { t, locale: displayLocale } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const page = usePage<{ shell: ShellProps | null; preferences: { weekStart: 0 | 1 | null; timezone: string } | null }>()

const locale = computed(() => (displayLocale.value === PSEUDO_LOCALE ? 'en' : displayLocale.value))
const timeZone = computed(() => page.props.preferences?.timezone)
const me = computed(() => page.props.shell?.user.sub ?? '')
const myName = computed(() => (page.props.shell?.user.name ?? '').split(' ')[0] ?? '')
const weekStart = computed(() => page.props.preferences?.weekStart ?? defaultWeekStart(locale.value))

const filter = ref<string>('all')
const data = ref<MyDayAnswer | null>(null)
const loading = ref(true)
const today = computed(() => data.value?.today ?? todayIn(timeZone.value))
const many = computed(() => (data.value?.workspaces.length ?? 0) > 1)

async function load() {
  try {
    data.value = await myDayApi.day(filter.value)
  } catch {
    toast({ variant: 'error', title: t('project.toast.loadFailed') })
  } finally {
    loading.value = false
  }
}

const members = ref<Member[]>([])

// Realtime (ADR-0012): a task assigned to me or on my day changed elsewhere — read the day again (once per burst).
let reloadTimer: ReturnType<typeof setTimeout> | undefined
if (me.value) {
  const later = () => {
    clearTimeout(reloadTimer)
    reloadTimer = setTimeout(() => void load(), 300)
  }
  onChanges(`user.${me.value}`, later, later) // (re)connected: catch up too
}
// Back online and the waiting changes sent: read the day again.
const onSynced = () => void load()
onMounted(() => window.addEventListener('vt:synced', onSynced))
onBeforeUnmount(() => window.removeEventListener('vt:synced', onSynced))
onMounted(async () => {
  // A link with ?task= (e.g. ⌘Enter in the quick add modal) opens that task here.
  const linked = new URL(window.location.href).searchParams.get('task')
  if (linked && /^[0-9A-HJKMNP-TV-Z]{26}$/.test(linked)) open.value = { id: linked } as TaskPayload
  await load()
  try {
    members.value = (await projectApi(props.workspace.slug).members()).data
  } catch {
    members.value = []
  }
})

// ---- header -----------------------------------------------------------------------------------
const dateLine = computed(() => t('myDay.dateLine', { date: new Intl.DateTimeFormat(locale.value, { weekday: 'long', month: 'long', day: 'numeric', timeZone: 'UTC' }).format(new Date(`${today.value}T00:00:00Z`)) }))
const scopeName = computed(() => (filter.value === 'all' ? t('myDay.allWorkspaces') : (data.value?.workspaces.find((w) => w.id === filter.value)?.name ?? '')))
const hour = computed(() => Number(new Intl.DateTimeFormat('en-GB', { hour: 'numeric', hourCycle: 'h23', timeZone: timeZone.value }).format(new Date())))
const greeting = computed(() => t(hour.value < 12 ? 'myDay.morning' : hour.value < 18 ? 'myDay.afternoon' : 'myDay.evening', { name: myName.value }))
const filterItems = computed<VtMenuItem[]>(() => [{ key: 'all', label: t('myDay.allWorkspaces') }, ...(data.value?.workspaces ?? []).map((w) => ({ key: w.id, label: w.name }))])
function setFilter(key: string) {
  filter.value = key
  void load()
}

// ---- blocks -----------------------------------------------------------------------------------
type BlockKey = 'overdue' | 'today' | 'next' | 'later'
const COLLAPSE = 'vt-myday-collapsed'
const readCollapsed = (): BlockKey[] => {
  try {
    const saved = JSON.parse(localStorage.getItem(COLLAPSE) ?? 'null')
    return Array.isArray(saved) ? saved : ['next', 'later']
  } catch {
    return ['next', 'later']
  }
}
const collapsed = ref<BlockKey[]>(readCollapsed())
function toggle(block: BlockKey) {
  collapsed.value = collapsed.value.includes(block) ? collapsed.value.filter((b) => b !== block) : [...collapsed.value, block]
  try {
    localStorage.setItem(COLLAPSE, JSON.stringify(collapsed.value))
  } catch {
    // a per-viewer convenience only
  }
}
const blocks = computed(() => {
  const b = data.value?.blocks
  if (!b) return []
  const listed = new Set([b.overdue, b.today, b.done, b.next, b.later].flat().map((x) => x.id))
  const withHeld = (key: BlockKey, items: DayItem[]) => [...items, ...held.value.filter((h) => h.block === key && !listed.has(h.item.id)).map((h) => h.item)]
  return ([
    ...(b.overdue.length || held.value.some((h) => h.block === 'overdue') ? [{ key: 'overdue', items: withHeld('overdue', b.overdue) }] : []),
    { key: 'today', items: withHeld('today', [...b.today, ...b.done]) },
    { key: 'next', items: withHeld('next', b.next) },
    { key: 'later', items: withHeld('later', b.later) },
  ] as { key: BlockKey; items: DayItem[] }[])
})
const nextDays = computed(() => {
  const counts = new Map<string, number>()
  for (const item of data.value?.blocks.next ?? []) counts.set(item.day ?? '', (counts.get(item.day ?? '') ?? 0) + 1)
  return [...counts].map(([day, n]) => `${new Intl.DateTimeFormat(locale.value, { weekday: 'short', day: 'numeric', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`))} · ${n}`).join(' · ')
})

function dueLabel(item: DayItem): string {
  if (!item.due_date) return ''
  const time = item.due_at ? new Intl.DateTimeFormat(locale.value, { hour: 'numeric', minute: '2-digit', timeZone: timeZone.value }).format(new Date(item.due_at)) : null
  const day = item.due_date === today.value ? t('project.due.today') : shortDate(item.due_date, locale.value)
  return time ? t('project.panel.dateAt', { date: day, time }) : day
}
const overdue = (item: DayItem) => !item.completed && item.due_date !== null && item.due_date < today.value
const APP_HUES = ['hub', 'pay', 'sso', 'sec', 'mail', 'cookie', 'vault', 'sign', 'support', 'url', 'docs', 'studio', 'pass', 'os', 'post', 'engh', 'task']
const dot = (color: string | null) => `var(--vt-app-${color && APP_HUES.includes(color) ? color : 'task'})`

// ---- actions (optimistic, never silent) -------------------------------------------------------
async function complete(item: DayItem) {
  const before = item.completed
  item.completed = !before
  try {
    await projectApi(item.workspace.slug).updateTask(item.id, item.version, { completed: !before }, taskWrite(before ? 'reopened' : 'completed', item.title, { completed: before }))
    // The row slides to the done group after the tick has been seen (UI/UX 5.1: 320 ms).
    setTimeout(() => void load(), 320)
  } catch (error) {
    if (error instanceof QueuedOffline) return // waits on this device, stays ticked
    item.completed = before
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}
type Blocks = MyDayAnswer['blocks']
const snapshot = (): Blocks | null => (data.value ? (JSON.parse(JSON.stringify(data.value.blocks)) as Blocks) : null)
function restore(saved: Blocks | null) {
  if (data.value && saved) data.value.blocks = saved
  toast({ variant: 'error', title: t('toast.saveFailed') })
}
/** Shows Today in the given order at once (pulling rows in from other blocks); the server confirms. */
function showToday(ids: string[]) {
  const b = data.value?.blocks
  if (!b) return
  const all = [...b.overdue, ...b.today, ...b.next, ...b.later]
  const moved = ids.map((id) => all.find((x) => x.id === id)).filter((x): x is DayItem => x !== undefined)
  const keep = (list: DayItem[]) => list.filter((x) => !ids.includes(x.id))
  b.overdue = keep(b.overdue)
  b.next = keep(b.next)
  b.later = keep(b.later)
  b.today = moved.map((x) => ({ ...x, my_day: { date: today.value, carried: false, position: x.my_day?.position ?? '' } }))
}
const openToday = () => (data.value?.blocks.today ?? []).map((x) => x.id)

async function reorder(ids: string[]) {
  const saved = snapshot()
  showToday(ids)
  try {
    await myDayApi.order(ids)
    await load()
  } catch {
    restore(saved)
  }
}
async function planToday(item: DayItem) {
  const saved = snapshot()
  showToday([...openToday().filter((id) => id !== item.id), item.id])
  announcement.value = t('myDay.planned', { title: item.title })
  try {
    await myDayApi.plan(item.workspace.slug, item.id, {}, taskWrite('planned', item.title))
    await load()
  } catch (error) {
    if (error instanceof QueuedOffline) return
    restore(saved)
  }
}
async function unplan(item: DayItem) {
  const saved = snapshot()
  if (data.value && item.due_date !== today.value) data.value.blocks.today = data.value.blocks.today.filter((x) => x.id !== item.id)
  try {
    const { undo_token } = await myDayApi.unplan(item.workspace.slug, item.id, taskWrite('unplanned', item.title))
    if (undo_token) undo.offer({ token: undo_token, title: t('myDay.removed', { title: item.title }), onUndone: () => void load() })
    await load()
  } catch (error) {
    if (error instanceof QueuedOffline) return
    restore(saved)
  }
}

// Drag within / into Today (anywhere else a drop does nothing); ⌘↑↓ for the keyboard. Both send the
// whole open Today list — the same set the block shows — so mixed planned / due-today rows stay put.
const dragging = ref<DayItem | null>(null)
function onDrop(target: DayItem | null) {
  const item = dragging.value
  dragging.value = null
  if (!item || item.completed || item.id === target?.id || target?.completed) return
  const ids = openToday().filter((id) => id !== item.id)
  const at = target ? ids.indexOf(target.id) : -1
  ids.splice(at < 0 ? ids.length : at, 0, item.id)
  void reorder(ids)
}
async function onRowKey(event: KeyboardEvent, item: DayItem, block: BlockKey) {
  if (block !== 'today' || item.completed || !(event.metaKey || event.ctrlKey) || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return
  event.preventDefault()
  const ids = openToday()
  const index = ids.indexOf(item.id)
  const to = index + (event.key === 'ArrowUp' ? -1 : 1)
  if (index < 0 || to < 0 || to >= ids.length) return
  ;[ids[index], ids[to]] = [ids[to] as string, ids[index] as string]
  await reorder(ids)
}
const announcement = ref('')

// ---- quick add and the panel -----------------------------------------------------------------
const quick = ref<InstanceType<typeof QuickAdd>>()
const people = computed(() => Object.fromEntries(members.value.map((m) => [m.sub, m.name])))
const projectNames = computed(() => Object.fromEntries((page.props.shell?.projects ?? []).map((p) => [p.id, p.name])))
const open = ref<DayItem | TaskPayload | null>(null)
const openSlug = ref(props.workspace.slug)
function onAdded(task: TaskPayload, openIt: boolean) {
  void load()
  if (openIt) {
    openSlug.value = props.workspace.slug
    open.value = task
  }
}
function openItem(item: DayItem) {
  openSlug.value = item.workspace.slug
  open.value = item
}
const panelApi = computed(() => projectApi(openSlug.value))
// ---- M6.2: real links (U3), multi-select (U1) and the task menu (Figma 129:12777) ---------------
const dayHref = (item: { id: string; workspace: { slug: string } }) => `/w/${item.workspace.slug}?task=${item.id}`
const shown = computed(() => blocks.value.filter((b) => !collapsed.value.includes(b.key)).flatMap((b) => b.items))
const selected = ref<string[]>([])
let anchor: string | null = null
function select(id: string, mode: 'toggle' | 'range') {
  const order = shown.value.map((x) => x.id)
  if (mode === 'range' && anchor && order.includes(anchor)) {
    const [a, b] = [order.indexOf(anchor), order.indexOf(id)].sort((x, y) => x - y)
    selected.value = Array.from(new Set([...selected.value, ...order.slice(a, b + 1)]))
    return
  }
  selected.value = selected.value.includes(id) ? selected.value.filter((x) => x !== id) : [...selected.value, id]
  anchor = id
}
function onTitleClick(event: MouseEvent, item: DayItem) {
  if (event.metaKey || event.ctrlKey || event.altKey || event.button !== 0) {
    event.stopPropagation() // the browser opens the new tab; the row does not also select
    return
  }
  event.preventDefault()
  if (event.shiftKey) select(item.id, 'range')
  else openItem(item)
}
function onRowClick(event: MouseEvent, item: DayItem) {
  if ((event.target as HTMLElement).closest('button, a, input')) return
  if (event.metaKey || event.ctrlKey) select(item.id, 'toggle')
  else if (event.shiftKey) select(item.id, 'range')
}
function onEscape(event: KeyboardEvent) {
  if (event.key !== 'Escape' || event.defaultPrevented || selected.value.length === 0 || open.value || isTyping(event.target)) return
  selected.value = []
}
onMounted(() => document.addEventListener('keydown', onEscape))
onBeforeUnmount(() => document.removeEventListener('keydown', onEscape))
const itemOf = (id: string) => shown.value.find((x) => x.id === id) ?? blocks.value.flatMap((b) => b.items).find((x) => x.id === id)
const roleIn = (slug: string) => page.props.shell?.workspaces.find((w) => w.slug === slug)?.role
/** One change on the server, then the day read again; a refusal says so (rule 6). */
async function changeDay(item: DayItem, changes: Record<string, unknown>) {
  const before = { ...item }
  Object.assign(item, changes)
  try {
    await projectApi(item.workspace.slug).updateTask(item.id, item.version, changes)
    void load()
  } catch (error) {
    Object.assign(item, before)
    toast({ variant: error instanceof HttpError && error.status === 409 ? 'info' : 'error', title: t(error instanceof HttpError && error.status === 409 ? 'project.toast.conflict' : 'toast.saveFailed') })
  }
}
/** The selection, workspace by workspace (one bulk request each, each with its own Undo). */
async function bulkDay(action: string, ids: string[], value?: Record<string, unknown>) {
  selected.value = []
  const bySlug = new Map<string, string[]>()
  for (const id of ids) {
    const item = itemOf(id)
    if (item) bySlug.set(item.workspace.slug, [...(bySlug.get(item.workspace.slug) ?? []), id])
  }
  for (const [slug, list] of bySlug) {
    try {
      const result = await projectApi(slug).bulk(action, list, value)
      undo.offer({ token: result.undo_token, title: t('project.toast.bulkChanged', { count: result.data.count }), onUndone: () => void load() })
    } catch {
      toast({ variant: 'error', title: t('toast.saveFailed') })
    }
  }
  void load()
}
const panelIntent = ref<{ id: string; intent: PanelIntent } | null>(null)
const dayMenu = useTaskMenu<DayItem>(
  () => {
    const one = selected.value.length <= 1
    const item = menuItem.value
    const guest = item ? roleIn(item.workspace.slug) === 'guest' : true
    return {
      canEdit: !guest,
      canComplete: () => true,
      // People to assign are this workspace's: only for its own tasks.
      members: item && item.workspace.slug === props.workspace.slug ? members.value : undefined,
      today: today.value,
      timeZone: timeZone.value,
      selection: selected.value,
      // M6.4 T5: my timer, on a task of this workspace (a viewer of its project is refused by the server).
      timerTask: timer.current?.elsewhere ? null : (timer.current?.task_id ?? null),
      can: { open: true, newTab: true, copyLink: true, complete: true, timer: one && !!item && item.workspace.slug === props.workspace.slug, subtask: one, duplicate: one, followUp: one, convert: one, assign: true, due: true, priority: true, remind: true, delete: true },
    }
  },
  {
    api: (item) => projectApi(item.workspace.slug),
    find: (id) => itemOf(id),
    href: dayHref,
    open: openItem,
    update: (item, changes) => void (changes.completed !== undefined ? complete(item) : changeDay(item, changes)),
    bulk: (action, ids, value) => void bulkDay(action, ids, value),
    remove: (item) => void bulkDay('delete', [item.id]),
    intent: (item, intent) => {
      panelIntent.value = { id: item.id, intent }
      openItem(item)
    },
    reload: () => void load(),
    clearSelection: () => (selected.value = []),
    slug: (item) => item.workspace.slug,
  },
)
const menuItem = ref<DayItem | null>(null)
function rowHandlers(item: DayItem) {
  const h = dayMenu.handlers(item)
  return {
    onContextmenu: (event: MouseEvent) => {
      menuItem.value = item
      h.onContextmenu(event)
    },
    onKeydown: (event: KeyboardEvent) => {
      menuItem.value = item
      h.onKeydown(event)
    },
  }
}
function openMore(item: DayItem, anchor: HTMLElement, at?: { x: number; y: number }) {
  menuItem.value = item
  dayMenu.openFrom(item, anchor, at)
}
const presses = new Map<string, ReturnType<typeof longPress>>()
function press(item: DayItem) {
  let p = presses.get(item.id)
  if (!p) {
    p = longPress((event) => openMore(item, event.target as HTMLElement, { x: event.clientX, y: event.clientY }))
    presses.set(item.id, p)
  }
  return p
}

// M6.7 E5 (Figma 146:25502 dev note 2): the browser-notification card, once — its own chunk, and only
// where it could be offered (the browser can, has not been asked, and the card was not dismissed).
const PushOptIn = defineAsyncComponent(() => import('@/push/PushOptIn.vue'))
const offerPush = ref(false)
onMounted(() => {
  if (typeof window === 'undefined' || !('PushManager' in window) || typeof Notification === 'undefined' || Notification.permission !== 'default') return
  void import('@/push/device').then((m) => (offerPush.value = !m.optInDismissed()))
})

// M6.2 T9: a task link opens the task in this panel, whichever of my workspaces it is in.
let releaseLinks: (() => void) | null = null
onMounted(() => {
  releaseLinks = onOpenTask(() => null, (id, slug) => {
    openSlug.value = slug
    open.value = { id } as TaskPayload
  })
})
onBeforeUnmount(() => releaseLinks?.())
</script>

<template>
  <Head :title="t('nav.myDay')" />
  <AppShell :workspace="workspace" :title="t('nav.myDay')" active="myDay" :quick-add="() => quick?.focus()">
    <!-- M6.4 U7 (dev note 1): focus mode from the My Day header (and F anywhere). -->
    <template #actions>
      <VtButton variant="secondary" size="sm" icon="target" :href="`/w/${workspace.slug}/focus`" data-testid="focus-open" aria-keyshortcuts="F">{{ t('focus.open') }}</VtButton>
    </template>
    <p v-if="alone && !reminderHidden && (workspace.role === 'owner' || workspace.role === 'admin')" class="day__alone" role="note">
      <VtIcon name="users" :size="16" />
      <span>{{ t('onboarding.reminder.text') }}</span>
      <a :href="`/w/${workspace.slug}/settings/members`" class="day__alone-link">{{ t('onboarding.reminder.invite') }}</a>
      <button type="button" class="day__alone-x" :aria-label="t('onboarding.reminder.dismiss')" @click="hideReminder"><VtIcon name="x" :size="14" /></button>
    </p>
    <PushOptIn v-if="offerPush" />
    <!-- M6.10 (Figma 152:25696): "Jump back in" is a 320 px card in the right column; below on narrow screens. -->
    <div class="day__layout" :class="{ 'has-side': showJump }">
    <div class="day__main">
    <header class="day__head">
      <div class="day__intro">
        <p class="day__date">{{ dateLine }}<template v-if="many"> · {{ scopeName }}</template></p>
        <h2 class="day__greeting">{{ greeting }}</h2>
        <p class="day__summary">
          {{ t('myDay.summary', { done: data?.summary.done ?? 0, total: data?.summary.total ?? 0 }) }}<template v-if="(data?.blocks.overdue.length ?? 0) > 0"> · {{ t('myDay.overdueCount', { count: data?.blocks.overdue.length ?? 0 }) }}</template>
        </p>
      </div>
      <VtMenu v-if="many" :items="filterItems" :label="t('myDay.filter')" align="end" @select="(item) => setFilter(item.key)">
        <template #trigger="slot"><button type="button" class="tool" v-bind="slot"><VtIcon name="filter" :size="16" />{{ scopeName }}</button></template>
      </VtMenu>
      <VtButton icon="plus" @click="quick?.focus()">{{ t('project.newTask') }}</VtButton>
    </header>
    <div class="day__momentum">
      <MomentumLine :done="data?.summary.done ?? 0" :total="data?.summary.total ?? 0" />
      <span class="day__ratio" aria-hidden="true">{{ data?.summary.done ?? 0 }} / {{ data?.summary.total ?? 0 }}</span>
    </div>

    <QuickAdd ref="quick" :slug="workspace.slug" :locale="locale" :today="today" :people="people" :projects="projectNames" autofocus @added="onAdded" />

    <ListSkeleton v-if="loading" />
    <section v-for="block in blocks" v-else :key="block.key" class="block" :data-block="block.key" :aria-label="t(`myDay.blocks.${block.key}`)" @dragover.prevent @drop.prevent="block.key === 'today' && onDrop(null)">
      <header class="block__head">
        <button type="button" class="block__toggle" :aria-expanded="!collapsed.includes(block.key)" @click="toggle(block.key)">
          <VtIcon :name="collapsed.includes(block.key) ? 'chevron-right' : 'chevron-down'" :size="14" />
          <span class="block__name">{{ t(`myDay.blocks.${block.key}`) }}</span>
        </button>
        <span class="count">{{ block.items.length }}</span>
        <span class="block__hint">{{ block.key === 'today' ? t('myDay.dragHint') : block.key === 'next' ? nextDays : '' }}</span>
      </header>
      <ul v-if="!collapsed.includes(block.key)" class="rows">
        <li
          v-for="item in block.items"
          :key="item.id"
          class="row"
          tabindex="0"
          draggable="true"
          :data-task-id="item.id"
          :aria-selected="selected.length > 0 ? selected.includes(item.id) : undefined"
          :class="{ 'is-done': item.completed, 'is-selected': selected.includes(item.id), 'is-context': dayMenu.isContext(item.id) }"
          @dragstart="dragging = item"
          @dragend="dragging = null"
          @dragover.prevent
          @drop.prevent.stop="block.key === 'today' ? onDrop(item) : (dragging = null)"
          @keydown="rowHandlers(item).onKeydown($event); onRowKey($event, item, block.key)"
          @contextmenu="rowHandlers(item).onContextmenu($event)"
          @click="onRowClick($event, item)"
          @click.capture="press(item).onClickCapture($event)"
          @pointerdown="press(item).onPointerdown($event)"
          @pointermove="press(item).onPointermove($event)"
          @pointerup="press(item).onPointerup()"
          @pointercancel="press(item).onPointercancel()"
        >
          <DayApproval
            v-if="item.type === 'approval'"
            :item="item"
            :href="dayHref(item)"
            :me="me"
            :people="data?.people ?? {}"
            :meta="[...(many ? [item.workspace.name] : []), item.project?.name ?? '']"
            :due="dueLabel(item)"
            :locale="locale"
            :time-zone="timeZone"
            @open="(e: MouseEvent) => onTitleClick(e, item)"
            @decided="hold(item, block.key)"
            @changed="load"
          />
          <template v-else>
          <button type="button" class="check" role="checkbox" :aria-checked="item.completed" :aria-label="t('project.complete', { title: item.title })" @click="complete(item)">
            <VtIcon v-if="item.completed" name="check" :size="12" />
          </button>
          <a class="row__title" :href="dayHref(item)" data-testid="task-link" @click="onTitleClick($event, item)">{{ item.title }}</a>
          <span v-if="item.my_day?.carried && !item.completed" class="tag tag--carried">{{ t('myDay.fromYesterday') }}</span>
          <span v-if="many" class="tag">{{ item.workspace.name }}</span>
          <span class="row__project"><template v-if="item.project"><span class="dot" :style="{ background: dot(item.project.color) }" aria-hidden="true" />{{ item.project.name }}</template></span>
          <span class="row__due" :class="{ 'is-overdue': overdue(item), 'is-today': item.due_date === today }">{{ dueLabel(item) }}</span>
          <span class="row__prio" :data-priority="item.priority" :title="t(`project.priority.${item.priority}`)"><VtIcon v-if="item.priority !== 'none'" name="flag" :size="14" /><span class="sr">{{ t(`project.priority.${item.priority}`) }}</span></span>
          <button v-if="block.key !== 'today' && !item.completed" type="button" class="icon" :title="t('myDay.doToday')" :aria-label="t('myDay.doTodayTask', { title: item.title })" @click="planToday(item)"><VtIcon name="target" :size="14" /></button>
          <button v-else-if="item.my_day && !item.completed" type="button" class="icon" :title="t('myDay.removeToday')" :aria-label="t('myDay.removeTodayTask', { title: item.title })" @click="unplan(item)"><VtIcon name="x" :size="14" /></button>
          <span v-else class="icon" aria-hidden="true" />
          </template>
          <button type="button" class="icon row__more" :aria-label="t('taskMenu.label', { title: item.title })" data-testid="task-more" @click.stop="openMore(item, $event.currentTarget as HTMLElement)"><VtIcon name="more" :size="14" /></button>
        </li>
      </ul>
    </section>

    </div>
    <aside v-if="showJump" class="day__side">
      <JumpBackIn :slug="workspace.slug" :items="jumpBack" :locale="locale" />
    </aside>
    </div>

    <p class="sr" aria-live="polite">{{ announcement }}</p>

    <BulkBar
      v-if="selected.length > 0"
      :count="selected.length"
      :members="[]"
      :sections="[]"
      :today="today"
      :locale="locale"
      :week-start="weekStart"
      :only="['due', 'priority', 'complete', 'delete']"
      @action="(action, value) => bulkDay(action, [...selected], value)"
      @clear="selected = []"
    />

    <TaskPanel
      v-if="open"
      :key="open.id"
      :task-id="open.id"
      :slug="openSlug"
      :api="panelApi"
      :me="me"
      :members="members"
      :project-id="'project' in open && open.project ? open.project.id : ''"
      :sections="[]"
      :projects="[]"
      :today="today"
      :locale="locale"
      :week-start="weekStart"
      :time-zone="timeZone"
      :intent="panelIntent?.id === open.id ? panelIntent.intent : null"
      @intent-done="panelIntent = null"
      @close="open = null"
      @open="(id) => (open = { ...(open as TaskPayload), id })"
      @changed="load"
      @reload="load"
    />
  </AppShell>
</template>

<style scoped>
.day__layout {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
  min-width: 0;
}
.day__main {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
  min-width: 0;
}
@media (min-width: 1200px) {
  .day__layout.has-side {
    display: grid;
    grid-template-columns: minmax(0, 1fr) calc(var(--vt-space-10) * 8);
    align-items: start;
    gap: var(--vt-space-6);
  }
  .day__side {
    position: sticky;
    top: var(--vt-space-5);
  }
}
.day__alone {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0 0 var(--vt-space-4);
  padding: var(--vt-space-2) var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.day__alone-link {
  color: var(--vt-accent);
  text-decoration: none;
}
.day__alone-x {
  display: inline-grid;
  place-items: center;
  margin-inline-start: auto;
  padding: var(--vt-space-1);
  border: 0;
  background: none;
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.day__head {
  display: flex;
  align-items: flex-end;
  gap: var(--vt-space-3);
}
.day__intro {
  flex: 1;
  min-width: 0;
}
.day__date {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.day__greeting {
  margin: var(--vt-space-1) 0 0;
  font: var(--vt-type-heading-h1);
  font-family: var(--vt-font-display);
}
.day__summary {
  margin: var(--vt-space-1) 0 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.day__momentum {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
}
.day__momentum > :first-child {
  flex: 1;
}
.day__ratio {
  /* H43: Figma draws app/task here; a text token keeps AA in both themes. */
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
}
.day__state {
  color: var(--vt-text-secondary);
}
.tool {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  height: var(--vt-space-10);
  padding: 0 var(--vt-space-4);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.block {
  overflow: hidden;
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.block__title {
  margin: 0;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
.block__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-4);
}
.block__toggle {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
[data-block='overdue'] .block__name {
  color: var(--vt-status-danger);
}
.block__hint {
  margin-left: auto;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.count {
  padding: calc(var(--vt-space-1) / 4) calc(var(--vt-space-2) - var(--vt-space-1) / 4);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.rows {
  margin: 0;
  padding: 0;
  list-style: none;
}
.row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  min-height: calc(var(--vt-space-10) + var(--vt-space-1));
  padding: 0 var(--vt-space-4);
  border-top: 1px solid var(--vt-border-subtle);
  transition: background var(--vt-motion-instant-duration) var(--vt-motion-instant-easing);
}
.row:hover {
  background: var(--vt-surface-hover);
}
/* M6.2: selected rows (U1) and the row whose menu is open (dev note 2). */
.row.is-selected,
.row.is-context {
  background: var(--vt-accent-soft);
  box-shadow: inset 2px 0 0 var(--vt-accent);
}
.row__more {
  opacity: 0;
}
.row:hover .row__more,
.row:focus-within .row__more,
.row.is-context .row__more {
  opacity: 1;
}
@media (pointer: coarse) {
  .row__more {
    opacity: 1;
  }
}
.row.is-done .row__title {
  color: var(--vt-text-secondary);
  text-decoration: line-through;
}
.row:focus-visible,
.check:focus-visible,
.row__title:focus-visible,
.icon:focus-visible,
.block__toggle:focus-visible,
.tool:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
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
.row__title {
  all: unset;
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m);
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
.tag {
  flex: none;
  padding: calc(var(--vt-space-1) / 2) var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover);
  font: var(--vt-type-caption);
}
.tag--carried {
  background: var(--vt-status-warning-soft);
  color: var(--vt-status-warning);
}
.row__project {
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: var(--vt-space-2);
  width: calc(var(--vt-space-14) * 2.5);
  overflow: hidden;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
  white-space: nowrap;
}
.dot {
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  flex: none;
  border-radius: var(--vt-radius-full);
}
.row__due {
  flex: none;
  width: calc(var(--vt-space-14) * 2);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.row__due.is-today {
  color: var(--vt-status-warning);
}
.row__due.is-overdue {
  color: var(--vt-status-danger);
}
.row__prio {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-5);
  color: var(--vt-text-secondary);
}
.row__prio[data-priority='high'],
.row__prio[data-priority='medium'] {
  color: var(--vt-status-warning);
}
.row__prio[data-priority='urgent'] {
  color: var(--vt-status-danger);
}
.icon {
  all: unset;
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.icon:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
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
  /* The workspace and project names make room on a phone; "from yesterday" is information and stays. */
  .row__project,
  .tag:not(.tag--carried) {
    display: none;
  }
}
/* M6.1 (U4): compact density — 32 px rows, Body/S. */
:root[data-density='compact'] .row {
  min-height: var(--vt-space-8);
  font: var(--vt-type-body-s);
}
</style>
