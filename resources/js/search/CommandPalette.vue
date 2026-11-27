<script setup lang="ts">
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { VtCommandPalette, useToast, type VtCommandGroup, type VtCommandItem } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import type { WorkspaceItem } from '@/shell'
import { searchApi, type SearchResults, type TaskHit } from './api'

/**
 * ⌘K (spec 7.6, Figma 112:2417): tasks and projects of the active workspace first, then the same
 * from my other workspaces (labelled), and commands. Typing searches after a short pause; a late
 * answer never overwrites a newer one; a failure says so instead of showing an empty list.
 */
const props = defineProps<{ workspace: WorkspaceItem; locale: string }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ newTask: [text: string]; switchWorkspace: [] }>()
const { t } = useI18n()
const { toast } = useToast()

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

const dates = computed(() => new Intl.DateTimeFormat(props.locale, { month: 'short', day: 'numeric', timeZone: 'UTC' }))
function taskItem(task: TaskHit, elsewhere: boolean): VtCommandItem {
  const where = task.project?.name ?? t('search.privateTask')
  const due = task.due_on ? dates.value.format(new Date(`${task.due_on}T00:00:00Z`)) : t('search.noDate')
  return { id: `task:${task.id}`, label: task.title, description: t('search.taskMeta', { project: where, due }), hint: elsewhere ? task.workspace.name : undefined }
}

const commands = computed<VtCommandItem[]>(() => {
  const q = query.value.trim()
  const all: VtCommandItem[] = [
    ...(q !== '' ? [{ id: 'cmd:new', label: t('search.cmd.newTask', { text: q }), hint: 'Q' }] : []),
    { id: 'cmd:myDay', label: t('search.cmd.myDay'), hint: 'G M' },
    { id: 'cmd:inbox', label: t('search.cmd.inbox'), hint: 'G I' },
    { id: 'cmd:switch', label: t('search.cmd.switch'), hint: 'G W' },
    { id: 'cmd:settings', label: t('search.cmd.settings') },
  ]
  const needle = q.toLocaleLowerCase(props.locale)
  return all.filter((c) => c.id === 'cmd:new' || needle === '' || c.label.toLocaleLowerCase(props.locale).includes(needle))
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
    if (elsewhere.length) out.push({ key: 'elsewhere', label: t('search.groups.elsewhere'), items: elsewhere })
  }
  if (commands.value.length) out.push({ key: 'commands', label: t('search.groups.commands'), items: commands.value })
  return out
})

function onSelect(item: VtCommandItem) {
  const [kind, id] = [item.id.slice(0, item.id.indexOf(':')), item.id.slice(item.id.indexOf(':') + 1)]
  const r = results.value
  if (kind === 'task') {
    const task = r?.tasks.find((x) => x.id === id)
    if (task) router.visit(`/w/${task.workspace.slug}?task=${task.id}`)
  } else if (kind === 'project') {
    const project = r?.projects.find((x) => x.id === id)
    if (project) router.visit(`/w/${project.workspace.slug}/p/${project.id}`)
  } else if (id === 'new') emit('newTask', query.value.trim())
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
