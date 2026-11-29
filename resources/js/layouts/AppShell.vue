<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { VtAppIcon, VtAvatar, VtButton, VtDrawer, VtGlowLine, VtIcon, VtMenu, VtModal, VtToast, useToast, type VtMenuItem } from '@venture-co-group/ui'
import { useI18n, PSEUDO_LOCALE } from '@/i18n'
import QuickAdd from '@/myday/QuickAdd.vue'
import CommandPalette from '@/search/CommandPalette.vue'
import { todayIn } from '@/project/dates'
import type { TaskPayload } from '@/project/api'
import { useHotkeys } from '@/composables/useHotkeys'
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
const { t, locale } = useI18n()
const page = usePage()
const shell = computed(() => (page?.props?.shell ?? null) as ShellProps | null)
const workspaces = computed(() => shell.value?.workspaces ?? [props.workspace])
const isGuest = computed(() => props.workspace.role === 'guest')

const isPhone = useMediaQuery('(max-width: 767.98px)')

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
useHotkeys({
  // H16: browsers keep ⌘⇧W (close window) for themselves — "g w" ("go to workspace") instead.
  'g w': () => (switcherOpen.value = !switcherOpen.value),
  // UI/UX 5.2: G then M — My Day; G then I — Inbox.
  'g m': () => router.visit(`/w/${props.workspace.slug}`),
  'g i': () => router.visit(`/w/${props.workspace.slug}/inbox`),
  'mod+z': { handler: () => undo.undoLatest(), inInputs: false },
  // B12: [ collapses / expands the sidebar (not on phones: there is none).
  '[': () => {
    if (!isPhone.value) toggleSidebar()
  },
  // UI/UX 5.2: Q anywhere (never while typing — single keys never fire in a field).
  q: () => (props.quickAdd ? props.quickAdd() : (quickOpen.value = true)),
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
        { key: 'members', icon: 'users', href: `/w/${props.workspace.slug}/settings/members` },
        // Import is for owners and admins (spec 5.3); a member sees it unavailable, with the reason (B7).
        { key: 'import', icon: 'upload', href: props.workspace.role === 'owner' || props.workspace.role === 'admin' ? `/w/${props.workspace.slug}/import` : null },
        { key: 'settings', icon: 'sliders', href: `/w/${props.workspace.slug}/settings/notifications` },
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
// A project's colour is an app identity hue name (spec 7.1); unknown names fall back to ventTask's.
const APP_HUES = ['hub', 'pay', 'sso', 'sec', 'mail', 'cookie', 'vault', 'sign', 'support', 'url', 'docs', 'studio', 'pass', 'os', 'post', 'engh', 'task']
const dotColor = (color: string | null) => `var(--vt-app-${color && APP_HUES.includes(color) ? color : 'task'})`

const initial = (name: string) => Array.from(name.trim())[0]?.toUpperCase() ?? '?'

// B13: the avatar button next to search; M6.1 builds the full menu (Figma 129:12433) on it.
const accountItems = computed<VtMenuItem[]>(() => [{ key: 'signOut', label: t('shell.signOut') }])
function onAccount(item: VtMenuItem) {
  if (item.key === 'signOut') signOut()
}

function signOut() {
  forgetQueue() // nothing of mine waits on a shared device after sign-out
  forgetCachedApp()
  router.post('/auth/logout')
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

        <p class="shell__section">{{ t('nav.projects') }}</p>
        <ul v-if="projects.length > 0" class="shell__list">
          <li v-for="project in projects" :key="project.id">
            <Link
              :href="`/w/${workspace.slug}/p/${project.id}`"
              class="shell__item shell__project"
              :aria-current="activeProject === project.id ? 'page' : undefined"
              :aria-label="isRail ? t('shell.rail.project', { name: project.name, count: project.open }) : undefined"
              @pointerenter="showTip($event, t('shell.rail.project', { name: project.name, count: project.open }))"
              @pointerleave="hideTip"
              @focus="showTip($event, t('shell.rail.project', { name: project.name, count: project.open }))"
              @blur="hideTip"
            >
              <span class="shell__dot" :style="{ background: dotColor(project.color) }" aria-hidden="true" />
              <span class="shell__label">{{ project.name }}</span>
              <span v-if="!isRail" class="shell__open" :title="t('nav.openTasks', { count: project.open })">{{ project.open }}</span>
            </Link>
          </li>
        </ul>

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
        <VtAvatar :name="shell.user.name" size="sm" alt="" />
        <span v-if="!isRail" class="shell__user-text">
          <span class="shell__user-name">{{ shell.user.name }}</span>
          <span class="shell__user-meta">{{ t('nav.workspaceCount', { count: workspaces.length }) }}</span>
        </span>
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
      <div class="shell__actions"><slot name="actions" /></div>
      <button type="button" class="shell__search" :class="{ 'is-icon': isPhone }" :aria-label="t('search.button')" aria-keyshortcuts="Meta+K Control+K" @click="paletteOpen = true">
        <VtIcon name="search" :size="16" />
        <template v-if="!isPhone">
          <span class="shell__search-text" aria-hidden="true">{{ t('search.button') }}</span>
          <kbd class="shell__kbd" aria-hidden="true">{{ t('search.shortcut', { mod: modKey }) }}</kbd>
        </template>
      </button>
      <VtMenu v-if="shell" :items="accountItems" :label="t('shell.account', { name: shell.user.name })" align="end" class="shell__account" @select="onAccount">
        <template #trigger="slot">
          <button type="button" class="shell__avatar" data-testid="avatar-button" v-bind="slot" :aria-label="t('shell.account', { name: shell.user.name })">
            <VtAvatar :name="shell.user.name" size="sm" alt="" />
          </button>
        </template>
      </VtMenu>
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

    <CommandPalette v-model:open="paletteOpen" :workspace="workspace" :locale="quickLocale" @new-task="newTaskFrom" @switch-workspace="switcherOpen = true" />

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

    <!-- B9: the one right-click menu of the app (useContextMenu). -->
    <ContextMenu />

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
  display: inline-grid;
  place-items: center;
  border-radius: var(--vt-radius-full);
  cursor: pointer;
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
.is-rail .shell__dot {
  width: var(--vt-space-3);
  height: var(--vt-space-3);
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
.shell__dot {
  width: var(--vt-space-2);
  height: var(--vt-space-2);
  flex: none;
  margin: 0 var(--vt-space-1);
  border-radius: var(--vt-radius-full);
}
.shell__open {
  margin-left: auto;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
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
