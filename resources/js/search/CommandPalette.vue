<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { VtCommandPalette, useToast, type VtCommandGroup, type VtCommandItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { WorkspaceItem } from '@/shell'
import { keycaps, shortcutById } from '@/composables/useHotkeys'
import { sidebarApi, type RecentItem } from '@/sidebar/api'
import { searchApi, type SearchResults, type TaskHit } from './api'
import { useUndo } from '@/composables/useUndo'
import { projectApi } from '@/project/api'
import { todayIn } from '@/project/dates'
import { useTaskMenu } from '@/project/useTaskMenu'
import type { MenuTask } from '@/project/taskMenu'
import type { ShellProps } from '@/shell'

/**
 * ⌘K (spec 7.6, Figma 112:2417): tasks and projects of the active workspace first, then the same
 * from my other workspaces (labelled), and commands. Typing searches after a short pause; a late
 * answer never overwrites a newer one; a failure says so instead of showing an empty list.
 * M6.1 U2 (Figma 137:18054): empty, it shows the last 10 tasks and projects I opened in this
 * workspace (the server's list: newest first, only what I may still see), then the actions.
 */
const props = defineProps<{ workspace: WorkspaceItem; locale: string; ai?: boolean }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ newTask: [text: string]; switchWorkspace: []; shortcuts: []; ask: [text: string] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()

const query = ref('')
const results = ref<SearchResults | null>(null)
const loading = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let asked = 0

function onQuery(q: string) {
  query.value = q
  clearTimeout(timer)
  if (q.trim() === '') {
    results.value = null
    loading.value = false
    return
  }
  loading.value = results.value === null
  timer = setTimeout(() => void ask(q.trim()), 120)
}
async function ask(q: string) {
  const mine = ++asked
  try {
    const { data } = await searchApi.search(q)
    if (mine === asked) results.value = data
  } catch {
    if (mine === asked) toast({ variant: 'error', title: t('search.failed') })
  } finally {
    if (mine === asked) loading.value = false
  }
}

// U2: the recently opened list, asked for each time the palette opens (it changes as I work).
const recent = ref<RecentItem[]>([])
watch(
  open,
  async (isOpen) => {
    if (!isOpen) return
    try {
      const { data } = await sidebarApi(props.workspace.slug).recent(10)
      recent.value = Array.isArray(data) ? data : []
    } catch {
      recent.value = [] // the palette still searches; the list is only a shortcut
    }
  },
  { immediate: true },
)
const relative = computed(() => new Intl.RelativeTimeFormat(props.locale, { numeric: 'auto', style: 'short' }))
function ago(iso: string): string {
  const seconds = Math.round((Date.parse(iso) - Date.now()) / 1000)
  const steps: [Intl.RelativeTimeFormatUnit, number][] = [['second', 60], ['minute', 60], ['hour', 24], ['day', 7], ['week', 4.35], ['month', 12], ['year', Infinity]]
  let value = seconds
  for (const [unit, size] of steps) {
    if (Math.abs(value) < size) return relative.value.format(Math.round(value), unit)
    value /= size
  }
  return ''
}
function recentItem(item: RecentItem): VtCommandItem {
  const when = ago(item.opened_at)
  const description =
    item.type === 'project'
      ? t('search.recent.projectMeta', { ago: when })
      : item.project
        ? t('search.recent.taskMeta', { project: item.project.name, ago: when })
        : t('search.recent.privateTaskMeta', { ago: when })
  return { id: `recent:${item.type}:${item.id}`, label: item.icon && item.type === 'project' ? `${item.icon} ${item.title}` : item.title, description }
}
const hint = (id: string) => keycaps(shortcutById(id).keys[0]).join(' ')

const dates = computed(() => new Intl.DateTimeFormat(props.locale, { month: 'short', day: 'numeric', timeZone: 'UTC' }))
function taskItem(task: TaskHit, elsewhere: boolean): VtCommandItem {
  const where = task.project?.name ?? t('search.privateTask')
  const due = task.due_on ? dates.value.format(new Date(`${task.due_on}T00:00:00Z`)) : t('search.noDate')
  return { id: `task:${task.id}`, label: task.title, description: t('search.taskMeta', { project: where, due }), hint: elsewhere ? task.workspace.name : undefined }
}

const commands = computed<VtCommandItem[]>(() => {
  const q = query.value.trim()
  const all: VtCommandItem[] = [
    q !== '' ? { id: 'cmd:new', label: t('search.cmd.newTask', { text: q }), hint: hint('quickAdd') } : { id: 'cmd:create', label: t('search.cmd.create'), hint: hint('quickAdd') },
    // M6.9: "Ask ventTask…" with what is typed as the prompt.
    ...(props.ai ? [{ id: 'cmd:ask', label: t('search.cmd.ask'), description: q || undefined, hint: hint('assistant') }] : []),
    { id: 'cmd:myDay', label: t('search.cmd.myDay'), hint: hint('goMyDay') },
    { id: 'cmd:inbox', label: t('search.cmd.inbox'), hint: hint('goInbox') },
    { id: 'cmd:switch', label: t('search.cmd.switch'), hint: hint('switchWorkspace') },
    { id: 'cmd:shortcuts', label: t('search.cmd.shortcuts'), hint: hint('help') },
    { id: 'cmd:settings', label: t('search.cmd.settings') },
  ]
  const needle = q.toLocaleLowerCase(props.locale)
  return all.filter((c) => c.id === 'cmd:new' || c.id === 'cmd:create' || c.id === 'cmd:ask' || needle === '' || c.label.toLocaleLowerCase(props.locale).includes(needle))
})

const groups = computed<VtCommandGroup[]>(() => {
  const r = results.value
  const here = (w: { id: string }) => w.id === props.workspace.id
  const out: VtCommandGroup[] = []
  if (r && query.value.trim() !== '') {
    const tasks = r.tasks.filter((x) => here(x.workspace)).map((x) => taskItem(x, false))
    const projects = r.projects.filter((x) => here(x.workspace)).map((p) => ({ id: `project:${p.id}`, label: p.name, description: t('search.projectTasks', { count: p.tasks }) }))
    const elsewhere = [
      ...r.tasks.filter((x) => !here(x.workspace)).map((x) => taskItem(x, true)),
      ...r.projects.filter((x) => !here(x.workspace)).map((p) => ({ id: `project:${p.id}`, label: p.name, description: t('search.projectTasks', { count: p.tasks }), hint: p.workspace.name })),
    ]
    if (tasks.length) out.push({ key: 'tasks', label: t('search.groups.tasks'), items: tasks })
    if (projects.length) out.push({ key: 'projects', label: t('search.groups.projects'), items: projects })
    // M6.6: docs and messages of projects I see (any of my workspaces; the hint names another one).
    const docs = (r.docs ?? []).map((d) => ({
      id: `doc:${d.kind}:${d.id}`, label: d.title, description: t(d.kind === 'doc' ? 'search.docMeta' : 'search.postMeta', { project: d.project.name }),
      ...(here(d.workspace) ? {} : { hint: d.workspace.name }),
    }))
    if (docs.length) out.push({ key: 'docs', label: t('search.groups.docs'), items: docs })
    if (elsewhere.length) out.push({ key: 'elsewhere', label: t('search.groups.elsewhere'), items: elsewhere })
  }
  if (query.value.trim() === '' && recent.value.length) out.push({ key: 'recent', label: t('search.groups.recent'), items: recent.value.map(recentItem) })
  if (commands.value.length) out.push({ key: 'commands', label: query.value.trim() === '' ? t('search.groups.actions') : t('search.groups.commands'), items: commands.value })
  return out
})

// ---- M6.2: the task menu on a task hit (Figma 129:12777 dev note 1) --------------------------
// The palette's rows are the library's; a right-click on one is read from its option id (its index
// among the shown items). A hit carries no version: actions that need one read the task first.
type HitTask = MenuTask & { workspace: { slug: string } }
const page = usePage<{ shell: ShellProps | null; preferences?: { timezone: string } | null }>()
const roleIn = (slug: string) => page.props.shell?.workspaces.find((w) => w.slug === slug)?.role
const hitMenu = useTaskMenu<HitTask>(
  () => {
    const slug = menuHit.value?.workspace.slug ?? props.workspace.slug
    const guest = roleIn(slug) === 'guest'
    const timeZone = page.props.preferences?.timezone
    return { canEdit: !guest, canComplete: () => !guest, today: todayIn(timeZone), timeZone, can: { open: true, newTab: true, copyLink: true, complete: true, remind: true, delete: true } }
  },
  {
    api: (task) => projectApi(task.workspace.slug),
    find: () => undefined,
    href: (task) => `/w/${task.workspace.slug}?task=${task.id}`,
    open: (task) => {
      open.value = false
      router.visit(`/w/${task.workspace.slug}?task=${task.id}`)
    },
    update: async (task, changes) => {
      const api = projectApi(task.workspace.slug)
      try {
        const { data } = await api.getTask(task.id)
        await api.updateTask(task.id, data.version, changes)
        if (results.value) results.value = { ...results.value, tasks: results.value.tasks.map((x) => (x.id === task.id ? { ...x, completed: Boolean(changes.completed ?? x.completed) } : x)) }
      } catch {
        toast({ variant: 'error', title: t('toast.saveFailed') })
      }
    },
    remove: async (task) => {
      try {
        const { undo_token } = await projectApi(task.workspace.slug).deleteTask(task.id)
        if (results.value) results.value = { ...results.value, tasks: results.value.tasks.filter((x) => x.id !== task.id) }
        undo.offer({ token: undo_token, title: t('toast.taskDeleted') })
      } catch {
        toast({ variant: 'error', title: t('toast.saveFailed') })
      }
    },
  },
)
const menuHit = ref<HitTask | null>(null)
function hitAt(target: EventTarget | null): HitTask | null {
  const option = (target as HTMLElement | null)?.closest?.('.vt-cp__option')
  const index = Number(/-opt-(\d+)$/.exec(option?.id ?? '')?.[1] ?? NaN)
  const item = Number.isNaN(index) ? undefined : groups.value.flatMap((g) => g.items)[index]
  if (!item) return null
  const [kind, rest] = [item.id.slice(0, item.id.indexOf(':')), item.id.slice(item.id.indexOf(':') + 1)]
  if (kind === 'task') {
    const hit = results.value?.tasks.find((x) => x.id === rest)
    return hit ? { id: hit.id, title: hit.title, completed: hit.completed, workspace: hit.workspace } : null
  }
  if (kind === 'recent' && rest.startsWith('task:')) {
    const recentTask = recent.value.find((r) => r.type === 'task' && r.id === rest.slice(5))
    return recentTask ? { id: recentTask.id, title: recentTask.title, completed: Boolean(recentTask.completed), workspace: props.workspace } : null
  }
  return null
}
function onPaletteContext(event: MouseEvent) {
  if (!open.value) return
  const hit = hitAt(event.target)
  if (!hit) return
  menuHit.value = hit
  hitMenu.handlers(hit).onContextmenu(event)
}
onMounted(() => document.addEventListener('contextmenu', onPaletteContext, true))
onBeforeUnmount(() => document.removeEventListener('contextmenu', onPaletteContext, true))

function onSelect(item: VtCommandItem) {
  const [kind, id] = [item.id.slice(0, item.id.indexOf(':')), item.id.slice(item.id.indexOf(':') + 1)]
  const r = results.value
  if (kind === 'recent') {
    const [type, itemId] = id.split(':')
    router.visit(type === 'task' ? `/w/${props.workspace.slug}?task=${itemId}` : `/w/${props.workspace.slug}/p/${itemId}`)
  } else if (kind === 'task') {
    const task = r?.tasks.find((x) => x.id === id)
    if (task) router.visit(`/w/${task.workspace.slug}?task=${task.id}`)
  } else if (kind === 'project') {
    const project = r?.projects.find((x) => x.id === id)
    if (project) router.visit(`/w/${project.workspace.slug}/p/${project.id}`)
  } else if (kind === 'doc') {
    const [docKind, docId] = id.split(':')
    const doc = r?.docs?.find((x) => x.id === docId && x.kind === docKind)
    if (doc) router.visit(`/w/${doc.workspace.slug}/p/${doc.project.id}/${doc.kind === 'doc' ? `docs?doc=${doc.id}` : `messages?post=${doc.id}`}`)
  } else if (id === 'new') emit('newTask', query.value.trim())
  else if (id === 'ask') emit('ask', query.value.trim())
  else if (id === 'myDay') router.visit(`/w/${props.workspace.slug}`)
  else if (id === 'inbox') router.visit(`/w/${props.workspace.slug}/inbox`)
  else if (id === 'switch') emit('switchWorkspace')
  else if (id === 'settings') router.visit(`/w/${props.workspace.slug}/settings/notifications`)
  query.value = ''
  results.value = null
}
</script>

<template>
  <VtCommandPalette
    v-model:open="open"
    :groups="groups"
    :loading="loading"
    :title="t('search.title')"
    :placeholder="t('search.placeholder')"
    :empty-text="t('search.empty')"
    :loading-text="t('search.loading')"
    @query="onQuery"
    @select="onSelect"
  />
</template>
