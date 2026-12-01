<script setup lang="ts">
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { VtAppIcon, VtAvatar, VtButton, VtDrawer, VtGlowLine, VtIcon, VtModal, VtToast, useToast } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE, SUPPORTED_LOCALES, type Locale } from '@/i18n'
import QuickAdd from '@/myday/QuickAdd.vue'
import CommandPalette from '@/search/CommandPalette.vue'
import ShortcutSheet from '@/components/ShortcutSheet.vue'
import SidebarProjects from '@/sidebar/SidebarProjects.vue'
import { newProjectDialog, openNewProject, saveTemplateDialog, templateManager } from '@/templates/dialogs'
import { todayIn } from '@/project/dates'
import type { TaskPayload } from '@/project/api'
import { useShortcuts } from '@/composables/useHotkeys'
import { useContextMenu, type ContextMenuItem } from '@/composables/useContextMenu'
import { forgetSettings, openSettings, settingsModal, type SettingsTab } from '@/settings/modal'
import { appearance, applyAppearance, followSystemTheme, toastMs, type Appearance } from '@/settings/appearance'
import { switchLanguage } from '@/settings/account'
import { LANGUAGE_NAMES } from '@/settings/languages'
import { awayBadge } from '@/settings/away'
import { settingsApi, type Theme } from '@/settings/api'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useUndo } from '@/composables/useUndo'
import WorkspaceList from '@/components/WorkspaceList.vue'
import ContextMenu from '@/components/ContextMenu.vue'
import WorkspaceSwitcher from '@/components/WorkspaceSwitcher.vue'
import MobileTabBar from '@/mobile/MobileTabBar.vue'
import OfflineBanner from '@/offline/OfflineBanner.vue'
import { installOfflineSync } from '@/offline/sync'
import { forgetQueue, useQueueOf } from '@/offline/queue'
import { onChanges } from '@/realtime/channels'
import { inboxApi } from '@/inbox/api'
import { forgetCachedApp } from '@/pwa'
import type { NavItem, ShellProps, WorkspaceItem } from '@/shell'
import { onTaskRefFailure, setWorkspaces } from '@/richtext/taskRefs'
import TimerPill from '@/time/TimerPill.vue'
import { setTimer, timer } from '@/time/timer'

/**
 * The app shell (UI/UX plan §4, Figma 112:736): 248 px sidebar + 60 px topbar + content with the
 * task GlowLine on top; a 64 px icon rail on tablets; a bottom tab bar on phones. G then W toggles the
 * workspace switcher (G then W), ⌘Z undoes the latest change while its toast is on screen.
 */
const props = defineProps<{
  workspace: WorkspaceItem
  title: string
  active?: string
  activeProject?: string
  /** A page with its own quick add field (My Day) focuses it on Q; elsewhere Q opens the modal. */
  quickAdd?: () => void
}>()
const i18n = useI18n()
const { t, locale } = i18n
const page = usePage()
const shell = computed(() => (page?.props?.shell ?? null) as ShellProps | null)
const workspaces = computed(() => shell.value?.workspaces ?? [props.workspace])
const isGuest = computed(() => props.workspace.role === 'guest')
// M6.2 T9: task links resolve against my workspaces; a failed lookup says so once per burst.
watch(workspaces, (list) => setWorkspaces(list), { immediate: true })
let refToastAt = 0
onTaskRefFailure(() => {
  if (Date.now() - refToastAt < 5000) return
  refToastAt = Date.now()
  shellToast({ variant: 'error', title: t('richtext.taskRef.failed') })
})

const isPhone = useMediaQuery('(max-width: 767.98px)')
// M6.4 T5: my running timer comes with every page (its start is the server's), so it keeps running.
watch(() => shell.value?.timer, (value) => setTimer(value ?? null), { immediate: true })

// The phone tab bar's height, for bars that float above it (the bulk bar): --shell-bottom-inset.
const tabbar = ref<InstanceType<typeof MobileTabBar>>()
let tabbarObserver: ResizeObserver | null = null
function setBottomInset(px: number) {
  document.documentElement.style.setProperty('--shell-bottom-inset', `${Math.round(px)}px`)
}
watch(tabbar, (bar) => {
  tabbarObserver?.disconnect()
  const el = bar?.$el as HTMLElement | undefined
  if (!el || typeof ResizeObserver === 'undefined') return setBottomInset(el?.offsetHeight ?? 0)
  tabbarObserver = new ResizeObserver(() => setBottomInset(el.offsetHeight))
  tabbarObserver.observe(el)
}, { flush: 'post' })
// M5.5 (Figma 121:9984): signed out while working — sign in again in a new tab, this page and what
// was typed stay as they are; a newer build is out — reload when it suits, nothing is lost.
const sessionExpired = ref(false)
const onSessionExpired = () => (sessionExpired.value = true)
const { toast: shellToast } = useToast()
const onNewVersion = () =>
  shellToast({ variant: 'info', title: t('states.newVersion.title'), description: t('states.newVersion.body'), action: { label: t('actions.reload'), onAction: () => window.location.reload() } })
if (typeof window !== 'undefined') {
  window.addEventListener('venttask:session-expired', onSessionExpired)
  window.addEventListener('venttask:new-version', onNewVersion)
}
function signInAgain() {
  window.open('/auth/redirect', '_blank', 'noopener')
}
onBeforeUnmount(() => {
  window.removeEventListener('venttask:session-expired', onSessionExpired)
  window.removeEventListener('venttask:new-version', onNewVersion)
  tabbarObserver?.disconnect()
  document.documentElement.style.removeProperty('--shell-bottom-inset')
})
const isTablet = useMediaQuery('(min-width: 768px) and (max-width: 1023.98px)')
// B12 (Figma 131:13165): the sidebar collapses to the icon rail by hand — its toggle and [ — and the
// choice stays on this device for this person. Without a choice: the rail on tablets, open on desktop.
const sidebarKey = computed(() => `vt-sidebar:${shell.value?.user.sub ?? ''}`)
function readSidebar(): 'rail' | 'expanded' | null {
  try {
    const value = localStorage.getItem(sidebarKey.value)
    return value === 'rail' || value === 'expanded' ? value : null
  } catch {
    return null
  }
}
const sidebarChoice = ref(readSidebar())
const isRail = computed(() => (sidebarChoice.value ?? (isTablet.value ? 'rail' : 'expanded')) === 'rail')
function toggleSidebar() {
  sidebarChoice.value = isRail.value ? 'expanded' : 'rail'
  try {
    localStorage.setItem(sidebarKey.value, sidebarChoice.value)
  } catch {
    // no storage (private window): the choice lasts for this page
  }
}

// Rail tooltips (label + count) on hover and focus: one fixed bubble, outside the clipped sidebar.
const tip = ref<{ text: string; top: number; left: number } | null>(null)
function showTip(event: Event, text: string) {
  if (!isRail.value) return
  const box = (event.currentTarget as HTMLElement).getBoundingClientRect()
  tip.value = { text, top: box.top + box.height / 2, left: box.right + 8 }
}
const hideTip = () => (tip.value = null)
/** A main-nav item's name in the rail: the Inbox says how many are unread. */
const navLabel = (key: string) => (key === 'inbox' && unreadTotal.value > 0 ? t('shell.rail.unread', { label: t(`nav.${key}`), count: unreadTotal.value }) : t(`nav.${key}`))

const switcherOpen = ref(false)
const quickOpen = ref(false)
const paletteOpen = ref(false)
const modKey = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘' : 'Ctrl+'
// ⌘K → "Create task …": the quick add opens with the words already typed (its own draft).
function newTaskFrom(text: string) {
  try {
    sessionStorage.setItem(`vt-quickadd-draft:${props.workspace.slug}`, text)
  } catch {
    // no storage: the field opens empty
  }
  quickOpen.value = true
}
const quickLocale = computed(() => (locale.value === PSEUDO_LOCALE ? 'en' : locale.value))
const quickToday = computed(() => todayIn((page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone))
const quickProjects = computed(() => Object.fromEntries((shell.value?.projects ?? []).map((p) => [p.id, p.name])))
function onQuickAdded(task: TaskPayload, open: boolean) {
  if (!open) return
  quickOpen.value = false
  router.visit(`/w/${props.workspace.slug}?task=${task.id}`)
}
const undo = useUndo()
// Sends what was saved offline once the connection is back (once per page load) — this person's only.
useQueueOf(shell.value?.user.sub ?? '')
installOfflineSync(t)
// The one registry (useHotkeys SHORTCUTS) lists these; the settings tab and the ? sheet show it.
useShortcuts({
  // H16: browsers keep ⌘⇧W (close window) for themselves — "g w" ("go to workspace") instead.
  switchWorkspace: () => (switcherOpen.value = !switcherOpen.value),
  // UI/UX 5.2: G then M — My Day; G then I — Inbox.
  goMyDay: () => router.visit(`/w/${props.workspace.slug}`),
  goInbox: () => router.visit(`/w/${props.workspace.slug}/inbox`),
  undo: { handler: () => undo.undoLatest(), inInputs: false },
  // B12: [ collapses / expands the sidebar (not on phones: there is none).
  sidebar: () => {
    if (!isPhone.value) toggleSidebar()
  },
  // UI/UX 5.2: Q anywhere (never while typing — single keys never fire in a field).
  quickAdd: () => (props.quickAdd ? props.quickAdd() : (quickOpen.value = true)),
  // M6.1: ⌘, — Profile & settings.
  settings: () => openSettings(props.workspace.slug, 'profile'),
  // M6.1 U1: ? — the shortcut sheet (never while typing: a single key).
  help: () => (sheetOpen.value = !sheetOpen.value),
  // M6.4 U7: F — focus mode (today's tasks, nothing else).
  focusMode: () => router.visit(`/w/${props.workspace.slug}/focus`),
  assistant: () => (ask.value = ask.value === null && shell.value?.ai ? '' : null),
})

const main = computed<NavItem[]>(() => [
  { key: 'myDay', icon: 'home', href: `/w/${props.workspace.slug}` },
  { key: 'inbox', icon: 'inbox', href: `/w/${props.workspace.slug}/inbox` },
  { key: 'search', icon: 'search', href: null },
])
// Members · Import · Settings are not shown to a guest at all (§4: absent, not dimmed).
const workspaceNav = computed<NavItem[]>(() =>
  isGuest.value
    ? []
    : [
        // M6.10 (Figma 154:26029): Members · Workload · Dashboard · Import · Settings, with these glyphs.
        { key: 'members', icon: 'users', href: `/w/${props.workspace.slug}/settings/members` },
        // M6.3 N8, N9: the workspace-level Workload and Dashboard (with a project filter).
        { key: 'workload', icon: 'gauge', href: `/w/${props.workspace.slug}/workload` },
        { key: 'dashboard', icon: 'chart', href: `/w/${props.workspace.slug}/dashboard` },
        // Import is for owners and admins (spec 5.3); a member sees it unavailable, with the reason (B7).
        { key: 'import', icon: 'layout', href: props.workspace.role === 'owner' || props.workspace.role === 'admin' ? `/w/${props.workspace.slug}/import` : null },
        // M6.1: the workspace's settings; my own (notifications …) moved into the settings modal.
        { key: 'settings', icon: 'edit', href: `/w/${props.workspace.slug}/settings/labels` },
      ],
)

// The Inbox badge: unread across all my workspaces, live (my own channel says when it changes).
const unreadTotal = ref(Object.values(shell.value?.unread ?? {}).reduce((a, b) => a + b, 0))
watch(() => shell.value?.unread, (u) => (unreadTotal.value = Object.values(u ?? {}).reduce((a, b) => a + b, 0)))
if (shell.value?.user.sub) {
  onChanges(`user.${shell.value.user.sub}`, (c) => {
    if (c.type === 'inbox') inboxApi.count().then(({ unread }) => (unreadTotal.value = unread)).catch(() => {})
  })
}

const projects = computed(() => shell.value?.projects ?? [])
// M6.5 T6: the New project gallery and "Save as template" — their own chunks, loaded when first opened.
const PhoneTimerPill = defineAsyncComponent(() => import('@/time/PhoneTimerPill.vue'))
const NewProjectModal = defineAsyncComponent(() => import('@/sidebar/NewProjectModal.vue'))
const SaveTemplateDialog = defineAsyncComponent(() => import('@/templates/SaveTemplateDialog.vue'))
// M6.10 (Figma 156:26299, 156:26037): a task's "Save as template" and the template manager.
const SaveTaskTemplateDialog = defineAsyncComponent(() => import('@/templates/SaveTaskTemplateDialog.vue'))
const TemplateManager = defineAsyncComponent(() => import('@/templates/TemplateManager.vue'))
// M6.9 "Ask ventTask" (Figma 148:24987): its own chunk and messages, loaded on ⌘J / ✨ / ⌘K only — and
// only where the workspace turned the assistant on (never for a guest; the server says so).
// The settings modal is its own chunk too (opened from the avatar menu or ⌘,) — the budget for ✨ above.
const SettingsModal = defineAsyncComponent(() => import('@/settings/SettingsModal.vue'))
const AssistantDialog = defineAsyncComponent(() => import('@/assistant/AssistantDialog.vue'))
const ask = ref<string | null>(null)
const shellTimeZone = computed(() => (page.props as { preferences?: { timezone?: string } | null }).preferences?.timezone)
// M6.1 U1 (Figma 137:17730): the shortcut sheet — ?, the avatar menu, ⌘K.
const sheetOpen = ref(false)

const initial = (name: string) => Array.from(name.trim())[0]?.toUpperCase() ?? '?'

// M6.1 (Figma 129:12433): the avatar menu — on the topbar button and the sidebar user row alike.
const me = computed(() => shell.value?.user ?? null)
const meAway = computed(() => me.value?.away ?? null)
const displayLocale = computed<Locale>(() => (locale.value === PSEUDO_LOCALE ? 'en' : locale.value))
const themeChoices = computed<Theme[]>(() => (appearance.lightTheme ? ['dark', 'light', 'system'] : ['dark', 'system']))
const contextMenu = useContextMenu()
const settingsKey = isMac() ? '⌘,' : 'Ctrl+,'
function isMac() {
  return typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform)
}
const accountItems = computed<ContextMenuItem[]>(() => [
  { key: 'ooo', label: t('shell.menu.outOfOffice'), icon: 'calendar', testid: 'menu-ooo' },
  { key: 'settings', label: t('shell.menu.settings'), icon: 'user', shortcut: settingsKey, testid: 'menu-settings' },
  {
    key: 'language',
    label: t('shell.menu.language'),
    icon: 'globe',
    meta: LANGUAGE_NAMES[displayLocale.value],
    heading: t('shell.menu.language'),
    testid: 'menu-language',
    children: SUPPORTED_LOCALES.map((l) => ({ key: `lang:${l}`, label: LANGUAGE_NAMES[l], checked: l === displayLocale.value, testid: `menu-language-${l}` })),
  },
  {
    key: 'theme',
    label: t('shell.menu.theme'),
    icon: 'eye',
    meta: t(`settings.appearance.theme.${appearance.theme}`),
    heading: t('shell.menu.theme'),
    testid: 'menu-theme',
    children: themeChoices.value.map((th) => ({ key: `theme:${th}`, label: t(`settings.appearance.theme.${th}`), checked: th === appearance.theme, testid: `menu-theme-${th}` })),
  },
  { key: 'shortcuts', label: t('shell.menu.shortcuts'), icon: 'command', shortcut: '?', testid: 'menu-shortcuts' },
  { key: 'sso', label: t('shell.menu.ssoAccount'), icon: 'external', divider: true, testid: 'menu-sso' },
  { key: 'signOut', label: t('shell.signOut'), icon: 'logout', testid: 'menu-signout' },
])
function openAccountMenu(event: Event, from: 'topbar' | 'sidebar') {
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  const header = me.value ? { title: me.value.name, subtitle: me.value.email ?? undefined, badge: meAway.value ? awayBadge(t, displayLocale.value, meAway.value) : undefined } : null
  if (from === 'topbar') contextMenu.openAt(box.right, box.bottom + 8, accountItems.value, onAccount, button, { header, align: 'end', label: t('shell.account', { name: me.value?.name ?? '' }) })
  else contextMenu.openAt(box.left, box.top - 8, accountItems.value, onAccount, button, { header, label: t('shell.account', { name: me.value?.name ?? '' }) })
}
const tab = (key: SettingsTab) => () => openSettings(props.workspace.slug, key)
const ssoBase = computed(() => String((page.props as { ssoBase?: unknown }).ssoBase ?? ''))
async function onAccount(item: ContextMenuItem) {
  if (item.key === 'signOut') return signOut()
  if (item.key === 'ooo') return tab('out-of-office')()
  if (item.key === 'settings') return tab('profile')()
  if (item.key === 'shortcuts') return void (sheetOpen.value = true)
  if (item.key === 'sso') {
    const back = `${window.location.origin}${window.location.pathname}`
    window.open(`${ssoBase.value.replace(/\/$/, '')}/account/profile?return_to=${encodeURIComponent(back)}`, '_blank', 'noopener')
    return
  }
  if (item.key.startsWith('lang:')) {
    const next = item.key.slice(5) as Locale
    if (next === displayLocale.value) return
    try {
      await switchLanguage(i18n, page, next) // no reload: the page re-renders in the new language
    } catch {
      shellToast({ variant: 'error', title: t('toast.saveFailed') })
    }
    return
  }
  if (item.key.startsWith('theme:')) {
    const next = item.key.slice(6) as Theme
    const before = appearance.theme
    applyAppearance({ theme: next })
    try {
      await settingsApi.savePreferences({ theme: next })
    } catch {
      applyAppearance({ theme: before })
      shellToast({ variant: 'error', title: t('toast.saveFailed') })
    }
  }
}

// M6.1 Appearance: the person's settings on <html>, kept in step with every page (no reload).
const pagePreferences = computed(() => (page.props as { preferences?: Partial<Appearance> | null }).preferences ?? null)
watch(pagePreferences, (p) => {
  if (!p) return
  const known = Object.fromEntries((['theme', 'density', 'dateFormat', 'toastSeconds', 'reduceMotion', 'lightTheme'] as const).filter((key) => p[key] !== undefined).map((key) => [key, p[key]]))
  applyAppearance(known as Partial<Appearance>)
}, { immediate: true })
onMounted(() => {
  followSystemTheme()
  // M6.7 E5: a browser already taking pushes tells ventTask again (refreshed keys, this session's device).
  if (typeof Notification !== 'undefined' && Notification.permission === 'granted') void import('@/push/device').then((m) => m.resyncPush()).catch(() => undefined)
})

// The toast time (Appearance): every new pop-up gets the person's duration; an undo one never under 8 s.
const toastStore = useToast()
const timed = new Set<number>()
watch(() => toastStore.toasts.map((x) => x.id), () => {
  for (const record of toastStore.toasts) {
    if (timed.has(record.id)) continue
    timed.add(record.id)
    const duration = toastMs(record.duration, Boolean(record.action))
    // update() takes the whole toast: everything as it was, only the time changes.
    if (duration !== record.duration) toastStore.update(record.id, { title: record.title, description: record.description, variant: record.variant, action: record.action, duration })
  }
})

// A visit to another page closes the modal (a link inside it, ⌘K …).
const offStart =
  typeof router.on === 'function'
    ? router.on('start', () => {
        if (settingsModal.open && settingsModal.pushed) forgetSettings()
      })
    : null
onBeforeUnmount(() => offStart?.())

function signOut() {
  forgetQueue() // nothing of mine waits on a shared device after sign-out
  forgetCachedApp()
  // M6.7 E5: a browser that takes pushes stops first (never longer than a moment); the server forgets it too.
  if (typeof Notification === 'undefined' || Notification.permission !== 'granted') {
    router.post('/auth/logout')
    return
  }
  const dropped = import('@/push/device').then((m) => m.dropPush())
  void Promise.race([dropped, new Promise((resolve) => setTimeout(resolve, 1500))]).finally(() => router.post('/auth/logout'))
}
</script>

<template>
  <div class="shell" :class="{ 'is-phone': isPhone, 'is-rail': isRail }">
    <a class="shell__skip" href="#main">{{ t('shell.skip') }}</a>

    <aside v-if="!isPhone" class="shell__sidebar">
      <!-- B11: the mark and the name are one link to My Day. -->
      <Link :href="`/w/${workspace.slug}`" class="shell__app" :aria-label="isRail ? t('shell.home') : undefined" @pointerenter="showTip($event, t('nav.myDay'))" @pointerleave="hideTip" @focus="showTip($event, t('nav.myDay'))" @blur="hideTip">
        <VtAppIcon app="task" :size="28" />
        <span v-if="!isRail" class="shell__app-name">{{ t('app.name') }}</span>
      </Link>

      <WorkspaceSwitcher
        v-model:open="switcherOpen"
        :current="workspace"
        :workspaces="workspaces"
        :invitations="shell?.invitations"
        :unread="shell?.unread"
        :compact="isRail"
      />

      <nav class="shell__nav" :aria-label="t('shell.nav.main')">
        <ul class="shell__list">
          <li v-for="item in main" :key="item.key">
            <Link
              v-if="item.href"
              :href="item.href"
              class="shell__item"
              :aria-current="active === item.key ? 'page' : undefined"
              :aria-label="isRail ? navLabel(item.key) : undefined"
              @pointerenter="showTip($event, navLabel(item.key))"
              @pointerleave="hideTip"
              @focus="showTip($event, navLabel(item.key))"
              @blur="hideTip"
            >
              <VtIcon :name="item.icon" :size="isRail ? 24 : 18" />
              <span class="shell__label">{{ t(`nav.${item.key}`) }}</span>
              <span v-if="item.key === 'inbox' && unreadTotal > 0" class="shell__badge" :aria-label="t('inbox.unreadCount', { count: unreadTotal })">{{ unreadTotal > 99 ? '99+' : unreadTotal }}</span>
            </Link>
            <button v-else-if="item.key === 'search'" type="button" class="shell__item shell__item--button" aria-keyshortcuts="Meta+K Control+K" @click="paletteOpen = true" @pointerenter="showTip($event, t(`nav.${item.key}`))" @pointerleave="hideTip" @focus="showTip($event, t(`nav.${item.key}`))" @blur="hideTip">
              <VtIcon :name="item.icon" :size="isRail ? 24 : 18" />
              <span class="shell__label">{{ t(`nav.${item.key}`) }}</span>
            </button>
          </li>
        </ul>

        <!-- M6.1 N3, N4, U6 (Figma 136:17418): favourites, folders, icons, the project menu. -->
        <SidebarProjects
          :workspace="workspace"
          :projects="projects"
          :state="shell?.sidebar ?? null"
          :active-project="activeProject"
          :is-rail="isRail"
          :can-create="!isGuest"
          :tip="showTip"
          :hide-tip="hideTip"
          @new-project="(folderId?: string) => openNewProject(folderId ?? null)"
        />

        <template v-if="workspaceNav.length > 0">
          <p class="shell__section">{{ t('nav.workspace') }}</p>
          <ul class="shell__list">
            <li v-for="item in workspaceNav" :key="item.key">
              <!-- B7: real links. A member sees Import unavailable, with the reason. -->
              <Link
                v-if="item.href"
                :href="item.href"
                class="shell__item"
                :aria-current="active === item.key ? 'page' : undefined"
                :aria-label="isRail ? t(`nav.${item.key}`) : undefined"
                @pointerenter="showTip($event, t(`nav.${item.key}`))"
                @pointerleave="hideTip"
                @focus="showTip($event, t(`nav.${item.key}`))"
                @blur="hideTip"
              >
                <VtIcon :name="item.icon" :size="isRail ? 24 : 18" />
                <span class="shell__label">{{ t(`nav.${item.key}`) }}</span>
              </Link>
              <span v-else class="shell__item is-unavailable" role="link" aria-disabled="true" tabindex="0" :title="t('shell.nav.importAdminsOnly')" @pointerenter="showTip($event, t('shell.nav.importAdminsOnly'))" @pointerleave="hideTip" @focus="showTip($event, t('shell.nav.importAdminsOnly'))" @blur="hideTip">
                <VtIcon :name="item.icon" :size="isRail ? 24 : 18" />
                <span class="shell__label">{{ t(`nav.${item.key}`) }}</span>
              </span>
            </li>
          </ul>
        </template>
      </nav>

      <div v-if="isGuest && !isRail" class="shell__guest" data-testid="guest-card">
        <p class="shell__guest-title">{{ t('shell.guest.title') }}</p>
        <p class="shell__guest-body">{{ t('shell.guest.body') }}</p>
      </div>

      <footer v-if="shell" class="shell__user">
        <!-- M6.1: the user row opens the same menu as the avatar. -->
        <button type="button" class="shell__user-button" :class="{ 'is-away': meAway }" data-testid="sidebar-user" aria-haspopup="menu" :aria-label="t('shell.account', { name: shell.user.name })" @click="openAccountMenu($event, 'sidebar')">
          <span class="shell__user-avatar">
            <VtAvatar :src="shell.user.photo ?? undefined" :name="shell.user.name" size="sm" alt="" />
            <span v-if="meAway" class="shell__away"><VtIcon name="calendar" :size="10" /></span>
          </span>
          <span v-if="!isRail" class="shell__user-text">
            <span class="shell__user-name">{{ shell.user.name }}</span>
            <span class="shell__user-meta">{{ meAway ? awayBadge(t, displayLocale, meAway) : t('nav.workspaceCount', { count: workspaces.length }) }}</span>
          </span>
        </button>
        <button v-if="!isRail" type="button" class="shell__signout" data-testid="signout" :title="t('shell.signOut')" @click="signOut">
          <VtIcon name="logout" :size="16" />
          <span class="shell__sr">{{ t('shell.signOut') }}</span>
        </button>
      </footer>
      <!-- B12: collapse / expand (also [). -->
      <button
        type="button"
        class="shell__collapse"
        data-testid="sidebar-toggle"
        :aria-label="isRail ? t('shell.sidebar.expand') : t('shell.sidebar.collapse')"
        :aria-expanded="isRail ? 'false' : 'true'"
        aria-keyshortcuts="["
        @click="toggleSidebar"
        @pointerenter="showTip($event, t('shell.sidebar.expand'))"
        @pointerleave="hideTip"
        @focus="showTip($event, t('shell.sidebar.expand'))"
        @click.capture="hideTip"
        @blur="hideTip"
      >
        <VtIcon name="chevron-right" :size="16" :class="{ 'shell__collapse-icon--back': !isRail }" />
      </button>
    </aside>

    <header class="shell__topbar">
      <button v-if="isPhone" type="button" class="shell__ws" data-testid="phone-switcher" @click="switcherOpen = true">
        <span class="shell__ws-mark" aria-hidden="true">{{ initial(workspace.name) }}</span>
        <span class="shell__sr">{{ t('shell.switcher.label', { name: workspace.name }) }}</span>
      </button>
      <h1 class="shell__title">{{ title }}</h1>
      <TimerPill v-if="!isPhone" :slug="workspace.slug" />
      <div class="shell__actions"><slot name="actions" /></div>
      <button v-if="shell?.ai" type="button" class="shell__search is-icon" :aria-label="t('search.cmd.ask')" :title="t('search.cmd.ask')" aria-keyshortcuts="Meta+J Control+J" data-testid="ask-button" @click="ask = ''"><VtIcon name="sparkle" :size="16" /></button>
      <button type="button" class="shell__search" :class="{ 'is-icon': isPhone }" :aria-label="t('search.button')" aria-keyshortcuts="Meta+K Control+K" @click="paletteOpen = true">
        <VtIcon name="search" :size="16" />
        <template v-if="!isPhone">
          <span class="shell__search-text" aria-hidden="true">{{ t('search.button') }}</span>
          <kbd class="shell__kbd" aria-hidden="true">{{ t('search.shortcut', { mod: modKey }) }}</kbd>
        </template>
      </button>
      <!-- M6.1 (Figma 129:12433): the avatar menu; an amber ring + calendar glyph while I am out of office. -->
      <button
        v-if="shell"
        type="button"
        class="shell__avatar"
        :class="{ 'is-away': meAway }"
        data-testid="avatar-button"
        aria-haspopup="menu"
        :aria-label="t('shell.account', { name: shell.user.name })"
        @click="openAccountMenu($event, 'topbar')"
      >
        <VtAvatar :src="shell.user.photo ?? undefined" :name="shell.user.name" size="sm" alt="" />
        <span v-if="meAway" class="shell__away" :title="awayBadge(t, displayLocale, meAway)"><VtIcon name="calendar" :size="10" /></span>
      </button>
    </header>

    <main id="main" class="shell__content" tabindex="-1">
      <VtGlowLine app="task" class="shell__glow" />
      <OfflineBanner />
      <slot />
    </main>

    <!-- Phones: the switcher is a bottom sheet (UI/UX plan §4). -->
    <VtDrawer
      v-if="isPhone"
      v-model:open="switcherOpen"
      side="bottom"
      handle
      :title="t('shell.switcher.title')"
      :close-label="t('shell.dismiss')"
    >
      <WorkspaceList
        v-if="switcherOpen"
        :current="workspace"
        :workspaces="workspaces"
        :invitations="shell?.invitations"
        :unread="shell?.unread"
        @chosen="switcherOpen = false"
      />
    </VtDrawer>

    <!-- M6.10 (Figma 155:26239): on phones the timer floats above the tab bar. -->
    <PhoneTimerPill v-if="isPhone && (timer.current || timer.paused)" :slug="workspace.slug" />
    <MobileTabBar
      v-if="isPhone"
      ref="tabbar"
      class="shell__tabbar"
      :slug="workspace.slug"
      :active="active ?? (activeProject ? 'projects' : undefined)"
      :unread="unreadTotal"
      @me="switcherOpen = true"
      @add="quickOpen = true"
    />

    <CommandPalette v-model:open="paletteOpen" :workspace="workspace" :locale="quickLocale" :ai="shell?.ai" @new-task="newTaskFrom" @switch-workspace="switcherOpen = true" @shortcuts="sheetOpen = true" @ask="(q: string) => (ask = q)" />
    <AssistantDialog v-if="ask !== null" :workspace="workspace" :locale="quickLocale" :time-zone="shellTimeZone" :initial-prompt="ask" @close="ask = null" />
    <ShortcutSheet v-model:open="sheetOpen" />
    <NewProjectModal v-if="newProjectDialog.open" :workspace="workspace" :time-zone="shellTimeZone" />
    <SaveTemplateDialog v-if="saveTemplateDialog.open && saveTemplateDialog.kind === 'project'" :workspace="workspace" />
    <SaveTaskTemplateDialog v-if="saveTemplateDialog.open && saveTemplateDialog.kind === 'task'" :key="saveTemplateDialog.id" :workspace="workspace" />
    <TemplateManager v-if="templateManager.open" :key="`${templateManager.projectId}:${templateManager.tab}`" :workspace="workspace" />

    <VtModal :open="sessionExpired" :title="t('states.session.title')" :close-label="t('shell.dismiss')" @update:open="(v) => (sessionExpired = v)">
      <p class="shell__session">{{ t('states.session.body') }}</p>
      <template #footer>
        <VtButton variant="ghost" @click="sessionExpired = false">{{ t('states.session.later') }}</VtButton>
        <VtButton icon="key" @click="signInAgain">{{ t('states.session.signIn') }}</VtButton>
      </template>
    </VtModal>
    <!-- Quick add: a bottom sheet over the keyboard on phones (Figma 122:11990), a dialog elsewhere. -->
    <VtDrawer v-if="isPhone" :open="quickOpen" side="bottom" handle :title="t('myDay.quickAdd.title')" :close-label="t('shell.dismiss')" @update:open="(v: boolean) => (quickOpen = v)">
      <QuickAdd v-if="quickOpen" :slug="workspace.slug" :locale="quickLocale" :today="quickToday" :people="{}" :projects="quickProjects" autofocus @added="onQuickAdded" @close="quickOpen = false" />
    </VtDrawer>
    <VtModal v-else :open="quickOpen" :title="t('myDay.quickAdd.title')" :close-label="t('shell.dismiss')" @update:open="(v) => (quickOpen = v)">
      <QuickAdd v-if="quickOpen" :slug="workspace.slug" :locale="quickLocale" :today="quickToday" :people="{}" :projects="quickProjects" autofocus @added="onQuickAdded" @close="quickOpen = false" />
    </VtModal>

    <!-- B9: the one right-click menu of the app (useContextMenu) — also the avatar menu (M6.1). -->
    <ContextMenu />
    <SettingsModal v-if="settingsModal.open" :workspace="workspace" :sso-base="ssoBase" />

    <div v-if="tip" class="shell__tip" role="tooltip" :style="{ top: `${tip.top}px`, left: `${tip.left}px` }">{{ tip.text }}</div>

    <VtToast
      :position="isPhone ? 'bottom-center' : 'bottom-right'"
      :max="3"
      dismiss-on-escape
      :close-label="t('shell.dismiss')"
      :more-label="(count: number) => t('shell.toastMore', { count })"
    />
  </div>
</template>

<style scoped>
.shell__badge {
  margin-left: auto;
  padding: 0 var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: var(--vt-accent);
  color: var(--vt-text-on-accent);
  font-size: var(--vt-type-caption-size);
}
.shell {
  display: grid;
  grid-template-columns: var(--vt-sidebar-width) minmax(0, 1fr);
  grid-template-rows: var(--vt-topbar-height) minmax(0, 1fr);
  grid-template-areas:
    'sidebar topbar'
    'sidebar content';
  min-height: 100vh;
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m);
}
.shell.is-rail {
  /* B12 (Figma 131:13165): a 72 px rail — 48 × 48 items inside the 12 px padding. */
  grid-template-columns: calc(var(--vt-space-12) + var(--vt-space-6)) minmax(0, 1fr);
}
.shell.is-phone {
  grid-template-columns: minmax(0, 1fr);
  grid-template-rows: auto minmax(0, 1fr) auto;
  grid-template-areas:
    'topbar'
    'content'
    'tabbar';
  --vt-toast-offset-bottom: calc(var(--vt-space-14) + var(--vt-space-4));
}
.shell__skip {
  position: absolute;
  z-index: var(--vt-z-overlay);
  top: var(--vt-space-2);
  left: var(--vt-space-2);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-3);
  color: var(--vt-text-primary);
  transform: translateY(-200%);
}
.shell__skip:focus {
  transform: none;
}
.shell__sidebar {
  position: sticky;
  top: 0;
  box-sizing: border-box; /* 100vh includes its padding: the user row stays on screen */
  overflow: hidden; /* only the navigation scrolls; the person stays pinned at the bottom */
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
  height: 100vh;
  padding: var(--vt-space-4) var(--vt-space-3);
  border-right: 1px solid var(--vt-border-subtle);
  background: var(--vt-bg-raised);
  grid-area: sidebar;
}
.shell__app {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: 0 var(--vt-space-1);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-primary);
  text-decoration: none;
}
.shell__app:focus-visible,
.shell__collapse:focus-visible,
.shell__avatar:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.is-rail .shell__app {
  justify-content: center;
  padding: 0;
}
.shell__collapse {
  all: unset;
  display: inline-grid;
  place-items: center;
  align-self: flex-start;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.is-rail .shell__collapse {
  align-self: center;
}
.shell__collapse-icon--back {
  transform: rotate(180deg);
}
.shell__collapse:hover {
  background: var(--vt-surface-hover);
  color: var(--vt-text-primary);
}
.shell__avatar {
  all: unset;
  position: relative;
  display: inline-grid;
  place-items: center;
  border-radius: var(--vt-radius-full);
  cursor: pointer;
}
/* M6.1 out of office: an amber ring and a calendar glyph on my avatar. */
.shell__avatar.is-away,
.shell__user-button.is-away .shell__user-avatar {
  box-shadow: 0 0 0 2px var(--vt-status-warning);
  border-radius: var(--vt-radius-full);
}
.shell__user-avatar {
  position: relative;
  display: inline-grid;
  flex: none;
  place-items: center;
}
.shell__away {
  position: absolute;
  right: calc(var(--vt-space-1) * -1);
  bottom: calc(var(--vt-space-1) * -1);
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-4);
  height: var(--vt-space-4);
  border-radius: var(--vt-radius-full);
  background: var(--vt-status-warning);
  color: var(--vt-bg-base);
}
.shell__user-button {
  all: unset;
  box-sizing: border-box;
  display: flex;
  flex: 1;
  align-items: center;
  gap: var(--vt-space-2);
  min-width: 0;
  padding: var(--vt-space-1);
  border-radius: var(--vt-radius-md);
  cursor: pointer;
}
.shell__user-button:hover {
  background: var(--vt-surface-hover);
}
.shell__user-button:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.is-rail .shell__user-button {
  flex: none;
}
.shell__tip {
  position: fixed;
  z-index: var(--vt-z-overlay);
  padding: var(--vt-space-1) var(--vt-space-2);
  border: 1px solid var(--vt-border);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-3);
  box-shadow: var(--vt-elevation-popover);
  color: var(--vt-text-primary);
  font: var(--vt-type-caption);
  white-space: nowrap;
  pointer-events: none;
  transform: translateY(-50%);
}
.shell__app-name {
  font: var(--vt-type-heading-h3);
  font-family: var(--vt-font-display);
}
.shell__nav {
  display: flex;
  flex: 1;
  min-height: 0;
  overflow-x: hidden; /* only vertical: a rail's hidden labels never scroll it sideways */
  overflow-y: auto;
  flex-direction: column;
  gap: var(--vt-space-2);
}
.shell__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}
.shell__item {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
  transition: background var(--vt-motion-instant-duration) var(--vt-motion-instant-easing);
}
.shell__item:hover {
  background: var(--vt-surface-hover);
}
.shell__item:focus-visible,
.shell__signout:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.shell__item[aria-current='page'] {
  background: var(--vt-surface-2);
  color: var(--vt-text-primary);
}
.shell__item.is-unavailable {
  color: var(--vt-text-tertiary);
  cursor: default;
}
.shell__item.is-unavailable:hover {
  background: transparent;
}
.is-rail .shell__label,
.is-rail .shell__section {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.is-rail .shell__item {
  justify-content: center;
  min-height: var(--vt-space-12);
  padding: var(--vt-space-3);
  box-sizing: border-box;
}
.is-rail .shell__badge {
  position: absolute;
  top: var(--vt-space-1);
  right: var(--vt-space-1);
  margin: 0;
}
.is-rail .shell__item {
  position: relative;
}
.is-rail .shell__user {
  justify-content: center;
}
.shell__section {
  margin: var(--vt-space-3) var(--vt-space-2) 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-overline);
  text-transform: uppercase;
}
.shell__guest {
  padding: var(--vt-space-3);
  border: 1px solid var(--vt-status-warning);
  border-radius: var(--vt-radius-lg);
  background: var(--vt-status-warning-soft);
}
.shell__guest-title {
  margin: 0;
  color: var(--vt-status-warning);
  font: var(--vt-type-body-s-medium);
}
.shell__guest-body {
  margin: var(--vt-space-1) 0 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.shell__user {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding-top: var(--vt-space-3);
  border-top: 1px solid var(--vt-border-subtle);
}
.shell__user-text {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}
.shell__user-name {
  overflow: hidden;
  font: var(--vt-type-body-s-medium);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.shell__user-meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
.shell__session {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
.shell__signout {
  all: unset;
  display: inline-grid;
  place-items: center;
  padding: var(--vt-space-2);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-secondary);
  cursor: pointer;
}
.shell__signout:hover {
  background: var(--vt-surface-hover);
}
.shell__topbar {
  position: sticky;
  z-index: var(--vt-z-sticky);
  top: 0;
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  padding: 0 var(--vt-space-10);
  border-bottom: 1px solid var(--vt-border-subtle);
  background: var(--vt-bg-base);
  grid-area: topbar;
}
.is-phone .shell__topbar {
  min-height: var(--vt-space-14);
  padding: 0 var(--vt-space-4);
}
.shell__title {
  flex: 1;
  min-width: 0;
  margin: 0;
  overflow: hidden;
  font: var(--vt-type-heading-h3);
  text-overflow: ellipsis;
  white-space: nowrap;
}
.shell__actions {
  display: flex;
  gap: var(--vt-space-2);
}
.shell__search {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
  width: calc(var(--vt-space-14) * 5);
  max-width: 40vw;
  height: calc(var(--vt-space-8) + var(--vt-space-1));
  padding: 0 var(--vt-space-2) 0 var(--vt-space-3);
  border: 1px solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-secondary);
  font: inherit;
  font-size: var(--vt-type-body-s-size);
  cursor: pointer;
}
.shell__search.is-icon {
  justify-content: center;
  width: auto;
  padding: 0 var(--vt-space-2);
}
.shell__search:hover {
  border-color: var(--vt-border-strong);
}
.shell__search-text {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.shell__kbd {
  padding: calc(var(--vt-space-1) / 2) calc(var(--vt-space-1) * 1.5);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-surface-3);
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
}
.shell__item--button {
  width: 100%;
  border: 0;
  background: none;
  font: inherit;
  text-align: left;
  cursor: pointer;
}
.shell__content {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
  min-width: 0;
  padding: var(--vt-space-8) var(--vt-space-10) var(--vt-space-14);
  outline: none;
  grid-area: content;
}
.is-phone .shell__content {
  padding: var(--vt-space-5) var(--vt-space-4) var(--vt-space-8);
}
.shell__glow {
  margin: calc(-1 * var(--vt-space-8)) calc(-1 * var(--vt-space-10)) 0;
}
.is-phone .shell__glow {
  margin: calc(-1 * var(--vt-space-5)) calc(-1 * var(--vt-space-4)) 0;
}
.shell__tabbar {
  position: sticky;
  z-index: var(--vt-z-sticky);
  bottom: 0;
  grid-area: tabbar;
}
.shell__ws {
  all: unset;
  display: inline-grid;
  place-items: center;
  width: var(--vt-space-8);
  height: var(--vt-space-8);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-3);
  font: var(--vt-type-body-s-medium);
  cursor: pointer;
}
.shell__ws:focus-visible {
  outline: 2px solid var(--vt-accent);
  outline-offset: 2px;
}
.shell__sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
