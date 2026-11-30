<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { VtIcon, useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import { contextMenuHandlers, useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import type { SidebarProject, SidebarState, WorkspaceItem } from '@/shell'
import StatusDot from '@/status/StatusDot.vue'
import { openSaveTemplate } from '@/templates/dialogs'
import ProjectMark from '@/projects/mark/ProjectMark.vue'
import { SIDEBAR_CHANGED, sidebarApi } from './api'
// Loaded when first opened: they stay out of every page's first bundle (check-bundle budget).
const FloatingIconPicker = defineAsyncComponent(() => import('@/projects/mark/FloatingIconPicker.vue'))
const FolderDialog = defineAsyncComponent(() => import('./FolderDialog.vue'))

/**
 * The sidebar's projects (M6.1 N3, N4, U6 — Figma 136:17418 and its dev notes):
 * 1. "Favourites" on top, mine only: star from the project menu or drag a project into the block;
 *    projects and folders are re-ordered by drag, per person — Alt+↑/↓ on a focused row does the same.
 * 2. Folders (the workspace's; owners and admins manage them), collapsible per person. The server
 *    sends only what I may see: a private project — and a folder that is empty for me — never arrives.
 * 3. A project's icon (emoji or glyph) replaces its colour dot; "Icon & colour" in the project menu
 *    opens the picker beside the row (M6.10, Figma 152:25740).
 * 4. Right-click / Shift+F10: the project menu on the shared ContextMenu; Archive is undoable.
 * 5. Folders (M6.10, Figma 152:25801): "New folder" and "Rename" are a dialog (1–60 characters, unique
 *    per workspace — the refusal shows under the field); the folder's ··· / right-click menu has
 *    Rename, New project in folder, Delete folder (owners and admins). Delete never deletes projects:
 *    they move to "No folder", with Undo (8 s).
 * Every change shows at once; a refusal puts it back and says so (rule 6).
 */
const props = defineProps<{
  workspace: WorkspaceItem
  projects: SidebarProject[]
  state: SidebarState | null
  activeProject?: string
  isRail: boolean
  canCreate: boolean
  tip: (event: Event, text: string) => void
  hideTip: () => void
}>()
const emit = defineEmits<{ newProject: [folderId?: string] }>()
const { t } = useI18n()
const { toast } = useToast()
const undo = useUndo()
const api = computed(() => sidebarApi(props.workspace.slug))

// What is shown: the server's word, with my unconfirmed changes on top (put back on a refusal).
const projects = ref<SidebarProject[]>([])
const favorites = ref<string[]>([])
const folders = ref<{ id: string; name: string }[]>([])
const collapsed = ref<string[]>([])
watch(
  () => [props.projects, props.state] as const,
  ([list, state]) => {
    projects.value = list.map((p) => ({ ...p }))
    favorites.value = [...(state?.favorites ?? [])]
    folders.value = (state?.folders ?? []).map((f) => ({ ...f }))
    collapsed.value = [...(state?.collapsed ?? [])]
  },
  { immediate: true },
)
const canManageFolders = computed(() => props.state?.can_manage_folders ?? false)
const byId = computed(() => new Map(projects.value.map((p) => [p.id, p])))
const favoriteProjects = computed(() => favorites.value.map((id) => byId.value.get(id)).filter((p): p is SidebarProject => !!p))
const folderIds = computed(() => new Set(folders.value.map((f) => f.id)))
const grouped = computed(() => folders.value.map((folder) => ({ folder, items: projects.value.filter((p) => p.folder_id === folder.id) })))
const loose = computed(() => projects.value.filter((p) => !p.folder_id || !folderIds.value.has(p.folder_id)))
const groupOf = (p: SidebarProject) => (p.folder_id && folderIds.value.has(p.folder_id) ? p.folder_id : null)

const failed = () => toast({ variant: 'error', title: t('toast.saveFailed') })
const projectLabel = (p: SidebarProject) => t('shell.rail.project', { name: p.name, count: p.open })
const href = (p: SidebarProject) => `/w/${props.workspace.slug}/p/${p.id}`
/** Re-read the sidebar from the server (after an undo, or a change made elsewhere on the page). */
async function reloadShell() {
  try {
    const { data } = await api.value.sidebar()
    const open = new Map(projects.value.map((p) => [p.id, p.open]))
    projects.value = data.projects.map((p) => ({ ...p, open: open.get(p.id) ?? 0 }))
    favorites.value = data.favorites
    folders.value = data.folders
    collapsed.value = data.collapsed
  } catch {
    // the next page visit brings the server's sidebar
  }
}
const onChangedElsewhere = () => void reloadShell()
onMounted(() => window.addEventListener(SIDEBAR_CHANGED, onChangedElsewhere))
onBeforeUnmount(() => window.removeEventListener(SIDEBAR_CHANGED, onChangedElsewhere))

// ---- favourites ---------------------------------------------------------------------------------
async function toggleFavorite(p: SidebarProject, at?: number) {
  const before = [...favorites.value]
  const starred = before.includes(p.id)
  if (starred) favorites.value = before.filter((id) => id !== p.id)
  else {
    const next = [...before]
    next.splice(at ?? next.length, 0, p.id)
    favorites.value = next
  }
  try {
    if (starred) await api.value.unfavorite(p.id)
    else {
      await api.value.favorite(p.id)
      if (at !== undefined && at < before.length) await api.value.orderFavorites(favorites.value)
    }
  } catch {
    favorites.value = before
    failed()
  }
}
async function orderFavorites(next: string[]) {
  const before = favorites.value
  favorites.value = next
  try {
    await api.value.orderFavorites(next)
  } catch {
    favorites.value = before
    failed()
  }
}

// ---- my order and collapsed folders -------------------------------------------------------------
async function saveOrder(kind: 'project' | 'folder', apply: () => void, rollback: () => void) {
  apply()
  try {
    await api.value.preferences(kind === 'project' ? { project_order: projects.value.map((p) => p.id) } : { folder_order: folders.value.map((f) => f.id) })
  } catch {
    rollback()
    failed()
  }
}
function moveInList<T extends { id: string }>(list: T[], id: string, targetId: string, after: boolean): T[] {
  const moving = list.find((x) => x.id === id)
  if (!moving || id === targetId) return list
  const rest = list.filter((x) => x.id !== id)
  const index = rest.findIndex((x) => x.id === targetId)
  if (index < 0) return list
  rest.splice(after ? index + 1 : index, 0, moving)
  return rest
}
function placeProject(id: string, targetId: string, after: boolean) {
  const before = projects.value
  void saveOrder('project', () => (projects.value = moveInList(before, id, targetId, after)), () => (projects.value = before))
}
function placeFolder(id: string, targetId: string, after: boolean) {
  const before = folders.value
  void saveOrder('folder', () => (folders.value = moveInList(before, id, targetId, after)), () => (folders.value = before))
}
async function toggleFolder(id: string) {
  const before = collapsed.value
  collapsed.value = before.includes(id) ? before.filter((x) => x !== id) : [...before, id]
  try {
    await api.value.preferences({ collapsed: collapsed.value })
  } catch {
    collapsed.value = before
    failed()
  }
}

// ---- project changes (rename, icon, folder, archive) --------------------------------------------
// One write at a time per project: each reads the version just before its If-Match, so quick choices
// in a row (an icon, then a colour) never trip over each other with a 409.
const writes = new Map<string, Promise<void>>()
function changeProject(p: SidebarProject, changes: Partial<Pick<SidebarProject, 'name' | 'icon' | 'color' | 'folder_id'>>): Promise<void> {
  const keys = Object.keys(changes) as (keyof typeof changes)[]
  const before = Object.fromEntries(keys.map((k) => [k, p[k]])) as typeof changes
  Object.assign(p, changes)
  const run = (writes.get(p.id) ?? Promise.resolve()).then(async () => {
    try {
      await api.value.updateProject(p.id, changes)
    } catch (error) {
      Object.assign(p, before)
      toast({ variant: 'error', title: error instanceof HttpError && error.status === 409 ? t('projectSettings.conflict') : t('toast.saveFailed') })
    }
  })
  writes.set(p.id, run)
  return run
}
async function archive(p: SidebarProject) {
  const before = projects.value
  projects.value = before.filter((x) => x.id !== p.id)
  try {
    const res = await api.value.archive(p.id)
    undo.offer({ token: res.undo_token, title: t('sidebar.archived', { name: p.name }), onUndone: reloadShell })
    if (props.activeProject === p.id) router.reload()
  } catch {
    projects.value = before
    failed()
  }
}
async function copyLink(p: SidebarProject) {
  try {
    await navigator.clipboard.writeText(`${window.location.origin}${href(p)}`)
    toast({ variant: 'success', title: t('sidebar.linkCopied') })
  } catch {
    toast({ variant: 'error', title: t('sidebar.linkFailed') })
  }
}

// ---- folders (owners and admins) ----------------------------------------------------------------
async function deleteFolder(id: string) {
  const folder = folders.value.find((f) => f.id === id)
  if (!folder) return
  const before = { folders: folders.value, projects: projects.value }
  const moved = projects.value.filter((p) => p.folder_id === id).length
  folders.value = folders.value.filter((f) => f.id !== id)
  projects.value = projects.value.map((p) => (p.folder_id === id ? { ...p, folder_id: null } : p))
  try {
    const res = await api.value.deleteFolder(id)
    undo.offer({ token: res.undo_token, title: t('sidebar.folder.deleted', { name: folder.name }), description: t('sidebar.folder.movedOut', { count: moved }), onUndone: reloadShell })
  } catch {
    folders.value = before.folders
    projects.value = before.projects
    failed()
  }
}

// ---- inline editing: rename a project ------------------------------------------------------------
type Editing = { kind: 'project'; id: string; value: string }
const editing = ref<Editing | null>(null)
const editInput = ref<HTMLInputElement[]>([])
async function startEditing(next: Editing) {
  editing.value = next
  await nextTick()
  editInput.value[0]?.focus()
  editInput.value[0]?.select()
}
async function commitEditing() {
  const current = editing.value
  editing.value = null
  if (!current) return
  const name = current.value.trim()
  const p = byId.value.get(current.id)
  if (p && name !== '' && name !== p.name) await changeProject(p, { name })
}

// ---- the folder dialog (it saves; the sidebar shows the result): New folder (maybe for a project), Rename
const folderDialog = ref<{ mode: 'create' | 'rename'; id: string | null; initial: string; project: string | null } | null>(null)
let folderOrigin: HTMLElement | null = null
function openFolderDialog(next: NonNullable<typeof folderDialog.value>) {
  folderOrigin = document.activeElement instanceof HTMLElement ? document.activeElement : null
  folderDialog.value = next
}
function closeFolderDialog() {
  folderDialog.value = null
  folderOrigin?.focus()
}
function onFolderSaved(saved: { id: string; name: string }) {
  const dialog = folderDialog.value
  const folder = folders.value.find((f) => f.id === saved.id)
  if (folder) folder.name = saved.name
  else folders.value = [...folders.value, saved]
  const p = dialog?.project ? byId.value.get(dialog.project) : undefined
  closeFolderDialog()
  if (p) void changeProject(p, { folder_id: saved.id })
}

// ---- the icon & colour picker beside a project row ----------------------------------------------
const picking = ref<{ id: string; anchor: DOMRect; origin: HTMLElement | null } | null>(null)
const pickingProject = computed(() => (picking.value ? (byId.value.get(picking.value.id) ?? null) : null))
function openPicker(p: SidebarProject) {
  const row = document.querySelector<HTMLElement>(`.sb [data-project-row="${p.id}"] .sb__item`)
  if (!row) return
  picking.value = { id: p.id, anchor: row.getBoundingClientRect(), origin: row }
}

function onEditKey(event: KeyboardEvent) {
  if (event.key === 'Enter') {
    event.preventDefault()
    void commitEditing()
  } else if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    editing.value = null
  }
}

// ---- menus --------------------------------------------------------------------------------------
function projectItems(p: SidebarProject): ContextMenuItem[] {
  const starred = favorites.value.includes(p.id)
  const items: ContextMenuItem[] = [
    { key: 'favorite', label: starred ? t('sidebar.menu.unfavorite') : t('sidebar.menu.favorite'), icon: 'star', testid: 'project-menu-favorite' },
  ]
  if (p.manage) {
    items.push({ key: 'rename', label: t('sidebar.menu.rename'), icon: 'edit', testid: 'project-menu-rename' })
    items.push({ key: 'icon', label: t('sidebar.menu.icon'), icon: 'smile', testid: 'project-menu-icon' })
  }
  // M6.5 T6 (Figma 143:22216 dev note 2): anyone but a guest saves a template (theirs; owners and admins also the workspace's).
  if (props.canCreate) items.push({ key: 'template', label: t('templates.projectMenu.saveAsTemplate'), icon: 'layers', testid: 'project-menu-template' })
  if (canManageFolders.value) {
    items.push({
      key: 'folder',
      label: t('sidebar.menu.moveToFolder'),
      icon: 'folder',
      heading: t('sidebar.menu.moveToFolder'),
      testid: 'project-menu-folder',
      children: [
        ...folders.value.map((f) => ({ key: `folder:${f.id}`, label: f.name, icon: 'folder' as const, checked: p.folder_id === f.id, testid: `project-folder-${f.id}` })),
        { key: 'folder:', label: t('sidebar.menu.noFolder'), icon: 'x', checked: !p.folder_id, testid: 'project-folder-none' },
        { key: 'newFolder', label: t('sidebar.menu.newFolder'), icon: 'plus', divider: true, testid: 'project-folder-new' },
      ],
    })
  }
  items.push({ key: 'copy', label: t('sidebar.menu.copyLink'), icon: 'link', testid: 'project-menu-copy' })
  if (p.manage) {
    items.push({ key: 'settings', label: t('sidebar.menu.settings'), icon: 'sliders', testid: 'project-menu-settings' })
    items.push({ key: 'archive', label: t('sidebar.menu.archive'), icon: 'archive', divider: true, testid: 'project-menu-archive' })
  }
  return items
}
function onProjectMenu(p: SidebarProject, item: ContextMenuItem) {
  if (item.key === 'favorite') return void toggleFavorite(p)
  if (item.key === 'rename') return void startEditing({ kind: 'project', id: p.id, value: p.name })
  if (item.key === 'icon') return void openPicker(p)
  if (item.key.startsWith('folder:')) return void changeProject(p, { folder_id: item.key.slice(7) || null })
  if (item.key === 'newFolder') return void openFolderDialog({ mode: 'create', id: null, initial: '', project: p.id })
  if (item.key === 'copy') return void copyLink(p)
  if (item.key === 'template') return void openSaveTemplate('project', p.id, p.name)
  if (item.key === 'settings') return void router.visit(`${href(p)}/settings`)
  if (item.key === 'archive') return void archive(p)
}
const projectMenu = (p: SidebarProject) => contextMenuHandlers(() => projectItems(p), (item) => onProjectMenu(p, item))
function folderItems(): ContextMenuItem[] {
  return canManageFolders.value
    ? [
        { key: 'rename', label: t('sidebar.menu.rename'), icon: 'edit', testid: 'folder-menu-rename' },
        { key: 'newProject', label: t('sidebar.folder.newProject'), icon: 'plus', testid: 'folder-menu-new-project' },
        { key: 'delete', label: t('sidebar.folder.delete'), icon: 'trash', danger: true, testid: 'folder-menu-delete' },
      ]
    : []
}
function onFolderMenu(id: string, item: ContextMenuItem) {
  const folder = folders.value.find((f) => f.id === id)
  if (item.key === 'rename' && folder) openFolderDialog({ mode: 'rename', id, initial: folder.name, project: null })
  if (item.key === 'newProject') emit('newProject', id)
  if (item.key === 'delete') void deleteFolder(id)
}
const folderMenu = (id: string) => contextMenuHandlers(folderItems, (item) => onFolderMenu(id, item))
const contextMenu = useContextMenu()
/** The folder row's ··· button: the same menu, under the button. */
function openFolderMore(event: MouseEvent, id: string) {
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  contextMenu.openAt(box.left, box.bottom, folderItems(), (item) => onFolderMenu(id, item), button)
}

// ---- drag and drop (and its keyboard twin, Alt+↑/↓) --------------------------------------------
type Dragging = { kind: 'project'; id: string; from: 'favorites' | 'projects' } | { kind: 'folder'; id: string }
const dragging = ref<Dragging | null>(null)
const hint = ref<{ zone: 'favorites' | 'projects' | 'folder'; id: string | null; after: boolean } | null>(null)
function onDragStart(event: DragEvent, drag: Dragging) {
  dragging.value = drag
  event.dataTransfer?.setData('text/plain', drag.id)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}
function onDragEnd() {
  dragging.value = null
  hint.value = null
}
const isAfter = (event: DragEvent) => {
  const box = (event.currentTarget as HTMLElement).getBoundingClientRect()
  return event.clientY > box.top + box.height / 2
}
function onDragOver(event: DragEvent, zone: 'favorites' | 'projects' | 'folder', id: string | null) {
  const drag = dragging.value
  if (!drag) return
  const allowed = drag.kind === 'folder' ? zone === 'folder' : zone !== 'folder' || canManageFolders.value
  if (!allowed) return
  event.preventDefault()
  event.stopPropagation()
  hint.value = { zone, id, after: id ? isAfter(event) : true }
}
function onDrop(event: DragEvent) {
  event.preventDefault()
  event.stopPropagation()
  const drag = dragging.value
  const where = hint.value
  onDragEnd()
  if (!drag || !where) return
  if (drag.kind === 'folder') {
    if (where.zone === 'folder' && where.id) placeFolder(drag.id, where.id, where.after)
    return
  }
  const p = byId.value.get(drag.id)
  if (!p) return
  if (where.zone === 'favorites') {
    const list = favorites.value.filter((id) => id !== p.id)
    const at = where.id ? list.indexOf(where.id) + (where.after ? 1 : 0) : list.length
    if (favorites.value.includes(p.id)) {
      list.splice(Math.max(0, at), 0, p.id)
      void orderFavorites(list)
    } else void toggleFavorite(p, Math.max(0, at))
    return
  }
  if (where.zone === 'folder' && where.id) {
    if (canManageFolders.value && p.folder_id !== where.id) void changeProject(p, { folder_id: where.id })
    return
  }
  if (where.zone === 'projects' && where.id && where.id !== p.id) {
    const target = byId.value.get(where.id)
    if (!target) return
    if (groupOf(target) !== groupOf(p)) {
      if (!canManageFolders.value) return
      void changeProject(p, { folder_id: groupOf(target) })
    }
    placeProject(p.id, target.id, where.after)
  }
}
function onReorderKey(event: KeyboardEvent, zone: 'favorites' | 'projects' | 'folder', id: string) {
  if (!event.altKey || event.metaKey || event.ctrlKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return
  event.preventDefault()
  const up = event.key === 'ArrowUp'
  const refocus = (selector: string) => void nextTick(() => document.querySelector<HTMLElement>(selector)?.focus())
  if (zone === 'favorites') {
    const list = [...favorites.value]
    const i = list.indexOf(id)
    const j = up ? i - 1 : i + 1
    if (i < 0 || j < 0 || j >= list.length) return
    ;[list[i], list[j]] = [list[j], list[i]]
    void orderFavorites(list)
    refocus(`[data-fav-row="${id}"] a`)
  } else if (zone === 'folder') {
    const list = folders.value
    const i = list.findIndex((f) => f.id === id)
    const neighbour = list[up ? i - 1 : i + 1]
    if (i < 0 || !neighbour) return
    placeFolder(id, neighbour.id, !up)
    refocus(`[data-folder-row="${id}"] button`)
  } else {
    const p = byId.value.get(id)
    if (!p) return
    const siblings = projects.value.filter((x) => groupOf(x) === groupOf(p))
    const i = siblings.findIndex((x) => x.id === id)
    const neighbour = siblings[up ? i - 1 : i + 1]
    if (!neighbour) return
    placeProject(id, neighbour.id, !up)
    refocus(`[data-project-row="${id}"] a`)
  }
}
const hinted = (zone: string, id: string) => (hint.value?.zone === zone && hint.value.id === id ? (hint.value.after ? 'is-drop-after' : 'is-drop-before') : '')
</script>

<template>
  <div class="sb" :class="{ 'is-dragging': dragging, 'is-rail': isRail }">
    <!-- 1 · Favourites: mine, in my order; a project dragged here is starred. -->
    <section
      v-if="favoriteProjects.length > 0 || dragging?.kind === 'project'"
      class="sb__block"
      :class="{ 'is-target': hint?.zone === 'favorites' && hint.id === null }"
      data-testid="sidebar-favorites"
      @dragover="onDragOver($event, 'favorites', null)"
      @drop="onDrop"
    >
      <p class="sb__section"><VtIcon name="star" :size="12" class="sb__section-icon" />{{ t('sidebar.favorites') }}</p>
      <p v-if="favoriteProjects.length === 0" class="sb__drop-here">{{ t('sidebar.dropToFavorite') }}</p>
      <ul class="sb__list">
        <li
          v-for="p in favoriteProjects"
          :key="`fav-${p.id}`"
          :data-fav-row="p.id"
          :class="hinted('favorites', p.id)"
          draggable="true"
          @dragstart="onDragStart($event, { kind: 'project', id: p.id, from: 'favorites' })"
          @dragend="onDragEnd"
          @dragover="onDragOver($event, 'favorites', p.id)"
          @drop="onDrop"
          @keydown="projectMenu(p).onKeydown($event); onReorderKey($event, 'favorites', p.id)"
          @contextmenu="projectMenu(p).onContextmenu($event)"
        >
          <Link
            :href="href(p)"
            class="sb__item"
            :aria-current="activeProject === p.id ? 'page' : undefined"
            :aria-label="isRail ? projectLabel(p) : undefined"
            aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
            @pointerenter="tip($event, projectLabel(p))"
            @pointerleave="hideTip"
            @focus="tip($event, projectLabel(p))"
            @blur="hideTip"
          >
            <span class="sb__mark"><ProjectMark :icon="p.icon" :color="p.color" :size="isRail ? 20 : 16" /></span>
            <span class="sb__label">{{ p.name }}</span>
            <StatusDot v-if="!isRail && p.status" :status="p.status" class="sb__status" /><span v-if="!isRail" class="sb__open" :title="t('nav.openTasks', { count: p.open })">{{ p.open }}</span>
          </Link>
        </li>
      </ul>
    </section>

    <!-- 2 · Projects: folders (collapsible, mine), then the projects outside any folder. -->
    <section class="sb__block" data-testid="sidebar-projects">
      <div class="sb__head">
        <p class="sb__section">{{ t('nav.projects') }}</p>
        <button v-if="canCreate && !isRail" type="button" class="sb__add" data-testid="sidebar-new-project" :aria-label="t('projectsPage.new')" :title="t('projectsPage.new')" @click="emit('newProject')">
          <VtIcon name="plus" :size="14" />
        </button>
      </div>
      <ul class="sb__list">
        <li v-for="g in grouped" :key="`folder-${g.folder.id}`" class="sb__folder" :data-folder-row="g.folder.id" :class="hinted('folder', g.folder.id)">
          <div class="sb__folder-line">
          <button
            type="button"
            class="sb__item sb__folder-row"
            :class="{ 'is-target': hint?.zone === 'folder' && hint.id === g.folder.id && dragging?.kind === 'project' }"
            :aria-expanded="!collapsed.includes(g.folder.id)"
            :aria-label="isRail ? g.folder.name : undefined"
            :draggable="canManageFolders || undefined"
            data-testid="sidebar-folder"
            @contextmenu="folderMenu(g.folder.id).onContextmenu($event)"
            @click="toggleFolder(g.folder.id)"
            @keydown="folderMenu(g.folder.id).onKeydown($event); onReorderKey($event, 'folder', g.folder.id)"
            @dragstart="onDragStart($event, { kind: 'folder', id: g.folder.id })"
            @dragend="onDragEnd"
            @dragover="onDragOver($event, 'folder', g.folder.id)"
            @drop="onDrop"
            @pointerenter="tip($event, g.folder.name)"
            @pointerleave="hideTip"
            @focus="tip($event, g.folder.name)"
            @blur="hideTip"
          >
            <VtIcon v-if="!isRail" :name="collapsed.includes(g.folder.id) ? 'chevron-right' : 'chevron-down'" :size="14" class="sb__chevron" />
            <VtIcon name="folder" :size="isRail ? 20 : 16" />
            <span class="sb__label">{{ g.folder.name }}</span>
          </button>
          <button
            v-if="canManageFolders && !isRail"
            type="button"
            class="sb__more"
            :aria-label="t('sidebar.folder.more', { name: g.folder.name })"
            :title="t('sidebar.folder.more', { name: g.folder.name })"
            aria-haspopup="menu"
            data-testid="sidebar-folder-more"
            @click="openFolderMore($event, g.folder.id)"
          >
            <VtIcon name="more" :size="14" />
          </button>
          </div>
          <ul v-if="!collapsed.includes(g.folder.id)" class="sb__list sb__list--nested">
            <li
              v-for="p in g.items"
              :key="p.id"
              :data-project-row="p.id"
              :class="hinted('projects', p.id)"
              draggable="true"
              @dragstart="onDragStart($event, { kind: 'project', id: p.id, from: 'projects' })"
              @dragend="onDragEnd"
              @dragover="onDragOver($event, 'projects', p.id)"
              @drop="onDrop"
              @keydown="projectMenu(p).onKeydown($event); onReorderKey($event, 'projects', p.id)"
              @contextmenu="projectMenu(p).onContextmenu($event)"
            >
              <input v-if="editing?.kind === 'project' && editing.id === p.id" ref="editInput" v-model="editing.value" class="sb__edit" maxlength="120" :aria-label="t('sidebar.menu.rename')" @keydown="onEditKey" @blur="commitEditing" />
              <Link
                v-else
                :href="href(p)"
                class="sb__item"
                :aria-current="activeProject === p.id ? 'page' : undefined"
                :aria-label="isRail ? projectLabel(p) : undefined"
                aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
                @pointerenter="tip($event, projectLabel(p))"
                @pointerleave="hideTip"
                @focus="tip($event, projectLabel(p))"
                @blur="hideTip"
              >
                <span class="sb__mark"><ProjectMark :icon="p.icon" :color="p.color" :size="isRail ? 20 : 16" /></span>
                <span class="sb__label">{{ p.name }}</span>
                <StatusDot v-if="!isRail && p.status" :status="p.status" class="sb__status" /><span v-if="!isRail" class="sb__open" :title="t('nav.openTasks', { count: p.open })">{{ p.open }}</span>
              </Link>
            </li>
          </ul>
        </li>
        <li
          v-for="p in loose"
          :key="p.id"
          :data-project-row="p.id"
          :class="hinted('projects', p.id)"
          draggable="true"
          @dragstart="onDragStart($event, { kind: 'project', id: p.id, from: 'projects' })"
          @dragend="onDragEnd"
          @dragover="onDragOver($event, 'projects', p.id)"
          @drop="onDrop"
          @keydown="projectMenu(p).onKeydown($event); onReorderKey($event, 'projects', p.id)"
          @contextmenu="projectMenu(p).onContextmenu($event)"
        >
          <input v-if="editing?.kind === 'project' && editing.id === p.id" ref="editInput" v-model="editing.value" class="sb__edit" maxlength="120" :aria-label="t('sidebar.menu.rename')" @keydown="onEditKey" @blur="commitEditing" />
          <Link
            v-else
            :href="href(p)"
            class="sb__item"
            :aria-current="activeProject === p.id ? 'page' : undefined"
            :aria-label="isRail ? projectLabel(p) : undefined"
            aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
            @pointerenter="tip($event, projectLabel(p))"
            @pointerleave="hideTip"
            @focus="tip($event, projectLabel(p))"
            @blur="hideTip"
          >
            <span class="sb__mark"><ProjectMark :icon="p.icon" :color="p.color" :size="isRail ? 20 : 16" /></span>
            <span class="sb__label">{{ p.name }}</span>
            <StatusDot v-if="!isRail && p.status" :status="p.status" class="sb__status" /><span v-if="!isRail" class="sb__open" :title="t('nav.openTasks', { count: p.open })">{{ p.open }}</span>
          </Link>
        </li>
      </ul>
    </section>

    <FolderDialog
      v-if="folderDialog"
      :slug="workspace.slug"
      :mode="folderDialog.mode"
      :folder-id="folderDialog.id"
      :initial="folderDialog.initial"
      @saved="onFolderSaved"
      @close="closeFolderDialog"
    />
    <FloatingIconPicker
      v-if="pickingProject"
      :open="!!pickingProject"
      :anchor="picking?.anchor ?? null"
      :origin="picking?.origin ?? null"
      :icon="pickingProject?.icon ?? null"
      :color="pickingProject?.color ?? null"
      @close="picking = null"
      @update:icon="(icon) => pickingProject && changeProject(pickingProject, { icon })"
      @update:color="(color) => pickingProject && changeProject(pickingProject, { color })"
    />
  </div>
</template>

<style scoped>
.sb {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
}
.sb__block {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  border-radius: var(--vt-radius-md);
}
.sb__block.is-target {
  background: var(--vt-accent-soft);
}
.sb__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: var(--vt-space-3) var(--vt-space-2) 0;
}
.sb__head .sb__section {
  margin: 0;
}
.sb__section {
  display: flex;
  align-items: center;
  gap: var(--vt-space-1);
  margin: var(--vt-space-3) var(--vt-space-2) 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.sb__drop-here {
  margin: 0 var(--vt-space-2);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
.sb__add {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.sb__add:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.sb__add:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.sb__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.sb__list--nested {
  margin-top: var(--vt-space-1);
  padding-left: var(--vt-space-4);
}
.sb__list li {
  position: relative;
}
.sb__list li.is-drop-before::before,
.sb__list li.is-drop-after::after {
  content: '';
  position: absolute;
  right: var(--vt-space-2);
  left: var(--vt-space-2);
  height: 2px;
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent);
}
.sb__list li.is-drop-before::before {
  top: calc(var(--vt-space-1) / -2);
}
.sb__list li.is-drop-after::after {
  bottom: calc(var(--vt-space-1) / -2);
}
.sb__item {
  box-sizing: border-box;
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  width: 100%;
  padding: var(--vt-space-2);
  border: 0;
  border-radius: var(--vt-radius-md);
  background: none;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  text-align: left;
  text-decoration: none;
  cursor: pointer;
  transition: background var(--vt-motion-instant-duration) var(--vt-motion-instant-easing);
}
.sb__item:hover {
  background: var(--vt-surface-hover);
}
.sb__item:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.sb__item[aria-current='page'] {
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
}
.sb__folder-row {
  gap: var(--vt-space-2);
}
.sb:not(.is-rail) .sb__folder-line .sb__folder-row {
  padding-inline-end: var(--vt-space-8);
}
.sb__folder-row.is-target {
  background: var(--vt-accent-soft);
}
.sb__chevron {
  flex: none;
  color: var(--vt-text-tertiary);
}
.sb__label {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.sb__mark {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: var(--vt-space-4);
  font: var(--vt-type-body-s);
  line-height: 1;
}
.sb__folder-line {
  position: relative;
  display: flex;
  align-items: center;
}
.sb__more {
  all: unset;
  position: absolute;
  inset-inline-end: var(--vt-space-1);
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-6);
  height: var(--vt-space-6);
  border-radius: var(--vt-radius-sm);
  color: var(--vt-text-secondary);
  cursor: pointer;
  opacity: 0;
}
.sb__folder-line:hover .sb__more,
.sb__more:focus-visible,
.sb__more[aria-expanded='true'] {
  opacity: 1;
}
@media (hover: none) {
  .sb__more {
    opacity: 1;
  }
}
.sb__more:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.sb__more:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.sb__open {
  margin-left: auto;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.sb__edit {
  box-sizing: border-box;
  width: 100%;
  padding: var(--vt-space-2);
  border: 1px solid var(--vt-accent);
  border-radius: var(--vt-radius-md);
  outline: none;
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
}
/* B12 rail: icons only, names for the screen reader and the tooltip. */
.is-rail .sb__label,
.is-rail .sb__section,
.is-rail .sb__drop-here {
  position: absolute;
  top: 0;
  left: 0;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.sb.is-rail .sb__item {
  justify-content: center;
  min-height: var(--vt-space-12);
  padding: var(--vt-space-3);
}
.sb.is-rail .sb__list--nested {
  padding-left: 0;
}
.sb.is-rail .sb__mark {
  width: var(--vt-space-5);
}
.sb.is-rail .sb__head {
  justify-content: center;
}
</style>
