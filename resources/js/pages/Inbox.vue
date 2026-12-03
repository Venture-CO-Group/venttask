<script setup lang="ts">
import { openSettings } from '@/settings/modal'
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { VtAvatar, VtButton, VtIcon, VtMenu, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import ListSkeleton from '@/components/ListSkeleton.vue'
import AppShell from '@/layouts/AppShell.vue'
import { projectApi } from '@/project/api'
import { todayIn } from '@/project/dates'
import type { Member } from '@/project/types'
import { onChanges } from '@/realtime/channels'
import { inboxApi, type InboxFilter, type InboxItem, type InboxPage } from '@/inbox/api'
import type { ShellProps, WorkspaceItem } from '@/shell'
import { isAssignee } from '@/project/assignees'
// The list, the board and the task panel are their own chunks: a first visit loads only what it shows (the bundle budget).
const TaskPanel = defineAsyncComponent(() => import('@/project/TaskPanel.vue'))
// M6.10 (Figma 153:25744): an approval asked of me is decided right in its line — own chunk and words.
const InboxApproval = defineAsyncComponent(() => import('@/tasklevel/InboxApproval.vue'))

/**
 * The Inbox (spec 10, Figma 112:2959): what happened to me across every workspace — newest first,
 * by day, unread marked. "Done" archives a line, "Later" brings it back tomorrow morning, a click
 * opens the task right here. Every mark shows at once and jumps back on a refusal (rule 6).
 */
const props = defineProps<{ workspace: WorkspaceItem }>()
const { t, locale: displayLocale } = useI18n()
const { toast } = useToast()
const page = usePage<{ shell: ShellProps | null; preferences: { weekStart: 0 | 1 | null; timezone: string } | null }>()
const locale = computed(() => (displayLocale.value === PSEUDO_LOCALE ? 'en' : displayLocale.value))
const timeZone = computed(() => page.props.preferences?.timezone)
const me = computed(() => page.props.shell?.user.sub ?? '')

const FILTERS: InboxFilter[] = ['all', 'mentions', 'assigned', 'comments', 'due', 'archived']
const filter = ref<InboxFilter>('all')
const scope = ref<string>('all')
const data = ref<InboxPage | null>(null)
const loading = ref(true)

// A list read that was asked for before a mark (read, done, later…) answered would put the old
// state back over the optimistic one: such a read is dropped, and the list is read again once every
// mark in flight has answered.
let marks = 0
let marking = 0
let reloadAfterMarks = false
async function load(): Promise<void> {
  const startedAt = marks
  try {
    const fresh = await inboxApi.page(scope.value, filter.value)
    if (startedAt !== marks || marking > 0) {
      if (marking > 0) reloadAfterMarks = true
      else void load()
      return
    }
    data.value = fresh
  } catch {
    toast({ variant: 'error', title: t('inbox.toast.loadFailed') })
  } finally {
    loading.value = false
  }
}
async function more(): Promise<void> {
  if (!data.value?.next_cursor) return
  try {
    const next = await inboxApi.page(scope.value, filter.value, data.value.next_cursor)
    data.value = { ...next, items: [...data.value.items, ...next.items] }
  } catch {
    toast({ variant: 'error', title: t('inbox.toast.loadFailed') })
  }
}
onMounted(load)
watch([filter, scope], () => void load())

// Something new arrived (another device, another person): read the list again, quietly.
let timer: ReturnType<typeof setTimeout> | undefined
if (me.value) onChanges(`user.${me.value}`, (c) => {
  if (c.type !== 'inbox') return
  clearTimeout(timer)
  timer = setTimeout(() => void load(), 250)
})
onBeforeUnmount(() => clearTimeout(timer))

// ---- reading ------------------------------------------------------------------------------------
const day = (iso: string): string => new Intl.DateTimeFormat('en-CA', { timeZone: timeZone.value }).format(new Date(iso))
const groups = computed(() => {
  const today = todayIn(timeZone.value)
  const yesterday = new Date(`${today}T12:00:00Z`)
  yesterday.setUTCDate(yesterday.getUTCDate() - 1)
  const y = yesterday.toISOString().slice(0, 10)
  const out: { key: string; label: string; items: InboxItem[] }[] = []
  for (const item of data.value?.items ?? []) {
    const d = day(item.created_at)
    const key = d === today ? 'today' : d === y ? 'yesterday' : d
    let group = out.find((g) => g.key === key)
    if (!group) {
      const label = key === 'today' || key === 'yesterday' ? t(`inbox.day.${key}`)
        : t('inbox.day.on', { date: new Intl.DateTimeFormat(locale.value, { month: 'long', day: 'numeric', timeZone: 'UTC' }).format(new Date(`${d}T00:00:00Z`)) })
      group = { key, label, items: [] }
      out.push(group)
    }
    group.items.push(item)
  }
  return out
})
const sentence = (item: InboxItem) => item.pin && (item.kind === 'commented' || item.kind === 'mentioned')
  // M6.6 E4: a comment on a proofing pin names the image and the pin.
  ? t(`inbox.kind.pin_${item.kind}`, { name: item.actor?.name || t('realtime.someone'), task: item.task?.title ?? '', file: item.pin.file, number: item.pin.number })
  // H65 (3): an infected file's line names the file (a task's or a post's).
  : t(`inbox.kind.${item.kind}`, { name: item.actor?.name || t('realtime.someone'), task: item.task?.title ?? item.project?.name ?? '', file: item.file ?? '', doc: item.doc ?? '', endpoint: item.endpoint ?? '', rule: item.rule ?? '' })
const when = (iso: string) => t('collab.at', { time: new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit', timeZone: timeZone.value }).format(new Date(iso)) })
const header = computed(() => t('inbox.header', { scope: scope.value === 'all' ? t('myDay.allWorkspaces') : (data.value?.workspaces.find((w) => w.id === scope.value)?.name ?? ''), count: data.value?.unread ?? 0 }))
const scopeItems = computed<VtMenuItem[]>(() => [{ key: 'all', label: t('myDay.allWorkspaces') }, ...(data.value?.workspaces ?? []).map((w) => ({ key: w.id, label: w.name }))])

// ---- marking (optimistic) ------------------------------------------------------------------------
async function mark(item: InboxItem, what: 'read' | 'done' | 'later' | 'undone'): Promise<void> {
  if (!data.value) return
  const before = { items: [...data.value.items], unread: data.value.unread }
  if (what === 'read' && !item.read) {
    item.read = true
    data.value.unread--
  } else if (what === 'done' || what === 'later' || what === 'undone') {
    data.value.items = data.value.items.filter((x) => x.id !== item.id)
    if (!item.read) data.value.unread--
  }
  marks++
  marking++
  try {
    await inboxApi.mark(item.id, what)
    if (what === 'done') toast({ variant: 'success', title: t('inbox.toast.done'), action: { label: t('actions.undo'), onAction: () => void inboxApi.mark(item.id, 'undone').then(load).catch(() => toast({ variant: 'error', title: t('toast.saveFailed') })) } })
    if (what === 'later') toast({ variant: 'success', title: t('inbox.toast.later') })
  } catch {
    data.value.items = before.items
    data.value.unread = before.unread
    toast({ variant: 'error', title: t('toast.saveFailed') })
  } finally {
    marking--
    if (marking === 0 && reloadAfterMarks) {
      reloadAfterMarks = false
      void load()
    }
  }
}
async function readAll(): Promise<void> {
  if (!data.value) return
  const before = data.value.items.map((i) => ({ ...i }))
  const unread = data.value.unread
  data.value.items.forEach((i) => (i.read = true))
  data.value.unread = 0
  try {
    await inboxApi.readAll(scope.value)
  } catch {
    data.value.items = before
    data.value.unread = unread
    toast({ variant: 'error', title: t('toast.saveFailed') })
  }
}

// ---- the task, right here -----------------------------------------------------------------------
const open = ref<InboxItem | null>(null)
const members = ref<Member[]>([])
async function openItem(item: InboxItem): Promise<void> {
  if (!item.task && item.link) {
    // M6.10 extra 4: a project export's signed link is the file itself (an attachment download), not a page.
    if (item.kind === 'project_export_ready') {
      void mark(item, 'read')
      window.location.assign(item.link)
      return
    }
    router.visit(item.link)
    return
  }
  if (!item.task || !item.workspace) return
  open.value = item
  void mark(item, 'read')
  try {
    members.value = (await projectApi(item.workspace.slug).members()).data
  } catch {
    members.value = []
  }
}
const today = computed(() => todayIn(timeZone.value))
</script>

<template>
  <Head :title="t('nav.inbox')" />
  <AppShell :workspace="workspace" :title="t('nav.inbox')" active="inbox">
    <header class="ib__head">
      <div>
        <p class="ib__scope">{{ header }}</p>
        <h2 class="ib__title">{{ t('nav.inbox') }}</h2>
        <p class="ib__sub">{{ t('inbox.subtitle') }}</p>
      </div>
      <div class="ib__tools">
        <VtMenu :items="scopeItems" :label="t('myDay.filter')" align="end" @select="(i) => (scope = i.key)">
          <template #trigger="slot"><button type="button" class="tool" v-bind="slot"><VtIcon name="filter" :size="16" />{{ scope === 'all' ? t('myDay.allWorkspaces') : data?.workspaces.find((w) => w.id === scope)?.name }}</button></template>
        </VtMenu>
        <VtButton variant="secondary" icon="check" :disabled="!data?.unread" @click="readAll">{{ t('inbox.readAll') }}</VtButton>
        <a :href="`/w/${workspace.slug}/settings/notifications`" class="tool tool--icon" :aria-label="t('inbox.settings')" :title="t('inbox.settings')" @click.prevent="openSettings(workspace.slug, 'notifications')"><VtIcon name="sliders" :size="16" /></a>
      </div>
    </header>

    <nav class="ib__filters" :aria-label="t('inbox.filters')">
      <button v-for="f in FILTERS" :key="f" type="button" class="chip" :aria-pressed="filter === f" @click="filter = f">{{ t(`inbox.filter.${f}`) }}</button>
    </nav>

    <ListSkeleton v-if="loading" />
    <p v-else-if="!data?.items.length" class="ib__state">{{ t(filter === 'all' ? 'inbox.empty' : 'inbox.emptyFiltered') }}</p>

    <section v-for="g in groups" :key="g.key" class="ib__group" :aria-label="g.label">
      <h3 class="ib__day">{{ g.label }}</h3>
      <ul class="ib__list">
        <li v-for="item in g.items" :key="item.id" class="line" :class="{ 'is-unread': !item.read, 'is-open': open?.id === item.id }">
          <span class="line__dot" :aria-label="item.read ? undefined : t('inbox.unread')" />
          <VtAvatar v-if="item.actor" :name="item.actor.name" size="sm" alt="" />
          <span v-else class="line__icon"><VtIcon name="clock" :size="14" /></span>
          <InboxApproval
            v-if="item.kind === 'assigned' && item.task?.type === 'approval' && isAssignee(item.task, me) && item.workspace"
            :task="item.task"
            :slug="item.workspace.slug"
            :actor="item.actor?.name ?? ''"
            :me="me"
            :locale="locale"
            :time-zone="timeZone"
            :when="when(item.created_at)"
            :created-at="item.created_at"
            @open="openItem(item)"
            @changed="load"
          />
          <button v-else type="button" class="line__main" @click="openItem(item)">
            <span class="line__text">{{ sentence(item) }}</span>
            <span v-if="item.excerpt" class="line__excerpt">“{{ item.excerpt }}”</span>
            <!-- M7.2a (Figma 182:28746): who else is on it — “With Bence and 2 others”. -->
            <span v-if="item.kind === 'assigned' && item.with" class="line__excerpt" data-testid="inbox-with">{{ t('inbox.with', { name: item.with.name, others: item.with.others }) }}</span>
            <span class="line__meta">
              <span v-if="item.workspace" class="tag">{{ item.workspace.name }}</span>
              <time :datetime="item.created_at">{{ when(item.created_at) }}</time>
            </span>
          </button>
          <span v-if="!item.archived" class="line__actions">
            <button type="button" class="icon" :aria-label="t('inbox.done', { task: item.task?.title ?? item.project?.name ?? '' })" :title="t('inbox.doneShort')" @click="mark(item, 'done')"><VtIcon name="check" :size="16" /></button>
            <button type="button" class="icon" :aria-label="t('inbox.later', { task: item.task?.title ?? item.project?.name ?? '' })" :title="t('inbox.laterShort')" @click="mark(item, 'later')"><VtIcon name="clock" :size="16" /></button>
          </span>
          <button v-else type="button" class="icon" :aria-label="t('inbox.restore')" :title="t('inbox.restore')" @click="mark(item, 'undone')"><VtIcon name="refresh" :size="16" /></button>
        </li>
      </ul>
    </section>
    <VtButton v-if="data?.next_cursor" variant="ghost" @click="more">{{ t('inbox.more') }}</VtButton>

    <TaskPanel
      v-if="open?.task && open.workspace"
      :key="open.id"
      :task-id="open.task.id"
      :slug="open.workspace.slug"
      :api="projectApi(open.workspace.slug)"
      :me="me"
      :members="members"
      project-id=""
      :sections="[]"
      :projects="[]"
      :today="today"
      :locale="locale"
      :week-start="page.props.preferences?.weekStart ?? 1"
      :time-zone="timeZone"
      @close="open = null"
      @changed="() => {}"
      @reload="load"
    />
  </AppShell>
</template>

<style scoped>
.ib__head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-4);
  align-items: flex-end;
  justify-content: space-between;
  margin-bottom: var(--vt-space-4);
}
.ib__scope {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-overline-size);
  text-transform: uppercase;
}
.ib__title {
  margin: var(--vt-space-1) 0;
  font: var(--vt-type-heading-h2-size) / 1.2 var(--vt-font-display);
}
.ib__sub {
  margin: 0;
  color: var(--vt-text-secondary);
}
.ib__tools {
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
}
.tool {
  all: unset;
  display: inline-flex;
  gap: var(--vt-space-2);
  align-items: center;
  height: var(--vt-space-10);
  padding: 0 var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-primary);
  cursor: pointer;
}
.tool--icon {
  justify-content: center;
  width: var(--vt-space-10);
  padding: 0;
}
.ib__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  margin-bottom: var(--vt-space-4);
}
.chip {
  all: unset;
  padding: var(--vt-space-1) var(--vt-space-3);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.chip[aria-pressed='true'] {
  border-color: var(--vt-accent-line);
  background: var(--vt-accent-soft);
  color: var(--vt-text-primary);
}
.chip:focus-visible,
.tool:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.ib__state {
  color: var(--vt-text-secondary);
}
.ib__group {
  margin-bottom: var(--vt-space-4);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-surface-1);
}
.ib__day {
  margin: 0;
  padding: var(--vt-space-2) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-overline-size);
  text-transform: uppercase;
}
.ib__list {
  margin: 0;
  padding: 0;
  list-style: none;
}
.line {
  display: grid;
  grid-template-columns: var(--vt-space-2) auto minmax(0, 1fr) auto;
  gap: var(--vt-space-3);
  align-items: start;
  padding: var(--vt-space-3) var(--vt-space-4);
  border-bottom: 1px solid var(--vt-border-subtle);
}
.line:last-child {
  border-bottom: 0;
}
.line.is-open {
  background: var(--vt-surface-hover);
}
.line__dot {
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  margin-top: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
}
.line.is-unread .line__dot {
  background: var(--vt-accent);
}
.line__icon {
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-2);
  color: var(--vt-status-warning);
}
.line__main {
  all: unset;
  display: grid;
  gap: var(--vt-space-1);
  min-width: 0;
  cursor: pointer;
}
.line__main:focus-visible {
  outline: 2px solid var(--vt-accent);
}
.line__text {
  color: var(--vt-text-primary);
}
.line.is-unread .line__text {
  font-weight: var(--vt-weight-medium);
}
.line__excerpt {
  overflow: hidden;
  color: var(--vt-text-secondary);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.line__meta {
  display: flex;
  gap: var(--vt-space-2);
  align-items: center;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
}
.tag {
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-accent-soft);
  color: var(--vt-accent-hover); /* AA on the soft fill (M5.6) */
}
.line__actions {
  display: flex;
  gap: var(--vt-space-1);
}
.icon {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.icon:hover,
.icon:focus-visible {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
/* M6.1 (U4): compact density — tighter lines, Body/S. */
:root[data-density='compact'] .line {
  padding-top: var(--vt-space-1);
  padding-bottom: var(--vt-space-1);
  font: var(--vt-type-body-s);
}
</style>
