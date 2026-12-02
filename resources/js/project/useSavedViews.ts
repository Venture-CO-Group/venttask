import { computed, ref, shallowRef, type Ref } from 'vue'
import { useToast } from '@venture-co-group/ui'
import { useI18n } from '@/i18n'
import { HttpError } from '@/http'
import { useUndo } from '@/composables/useUndo'
import type { ViewPreferences } from './types'
import {
  applyConfig, configOf, persistedPrefs, reorder, sameConfig, savedViewsApi, viewKeysOf,
  type SavedView, type SavedViewConfig, type SavedViewMeta, type SavedViewType,
} from './savedViews'

const ULID = /^[0-9A-HJKMNP-TV-Z]{26}$/

export interface SavedViewsOptions {
  slug: string
  projectId: string
  /** The view type this page shows (null: Messages, Docs, … — no saved views there). */
  viewType: () => Exclude<SavedViewType, 'table'> | null
  prefs: Ref<ViewPreferences>
  /** Opens a view of another type (another page: list, board, calendar). */
  navigate: (view: SavedView) => void
}

/**
 * M7.3 (Figma 167:26610, dev notes 1–5): the Views menu's state. A saved view goes over the person's
 * preferences while it is on; their own view settings are kept aside and are what view_preferences
 * keeps saving (`persisted`), so the default view never changes under a saved one. Every write is
 * optimistic: shown at once, rolled back with an error toast (rule 6); an update sends If-Match and a
 * 409 is a danger toast with Reload, never a silent overwrite (rule 7); a delete offers Undo (rule 4).
 */
export function useSavedViews(options: SavedViewsOptions) {
  const { t } = useI18n()
  const { toast } = useToast()
  const undo = useUndo()
  const api = savedViewsApi(options.slug)
  const { prefs } = options

  const views = ref<SavedView[] | null>(null)
  const meta = ref<SavedViewMeta>({ can_save_personal: false, can_save_shared: false })
  const loadFailed = ref(false)
  /**
   * The open view as this screen was built on it: its config and its version are the *base* the
   * Modified badge compares with and "Update view" sends in If-Match. Only opening a view (activate,
   * Reload) and the answers to this person's own config writes (Update, Save) move the base; a rename
   * or a move changes its name and place, and its version only when nobody else wrote in between.
   * The list (`views`) always holds the newest version known.
   */
  const active = ref<SavedView | null>(null)
  /** Dev note 5: ?view= of a deleted, foreign or other-workspace view → warning banner. */
  const unavailable = ref(false)
  /** The person's own view settings while a saved view is on. */
  let defaults: ViewPreferences | null = null

  /** The config an "Update view" on its way will make the base (the screen is clean at once). */
  const pending = shallowRef<SavedViewConfig | null>(null) // shallow: compared by identity
  const modified = computed(() => active.value !== null && !sameConfig(pending.value ?? active.value.config, configOf(prefs.value, options.viewType())))
  /** What view_preferences saves now. */
  const persisted = computed<ViewPreferences>(() => (active.value && defaults ? persistedPrefs(prefs.value, defaults) : prefs.value))

  let loading: Promise<void> | null = null
  function load(): Promise<void> {
    loading ??= api.list(options.projectId).then(({ data, meta: m }) => {
      // A list read before one of my writes answered must not step a view back to an older version.
      const known = new Map((views.value ?? []).map((v) => [v.id, v]))
      views.value = (Array.isArray(data) ? data : []).map((v) => {
        const mine = known.get(v.id)
        return mine && mine.version > v.version ? mine : v
      })
      meta.value = m ?? { can_save_personal: false, can_save_shared: false }
      loadFailed.value = false
      // The open view as the list has it now (renamed or changed elsewhere).
      const fresh = active.value && views.value.find((v) => v.id === active.value!.id)
      if (!fresh || !active.value || fresh.version <= active.value.version) return
      if (modified.value || pending.value !== null || queues.has(active.value.id)) {
        // Changed here, or my own write still on its way: the base stays the version the screen was
        // built on, so "Update view" gets the 409 instead of overwriting someone's change, and my
        // settings stay on screen; only its name and place follow.
        active.value = { ...active.value, name: fresh.name, position: fresh.position }
        return
      }
      // Untouched here: the newer view is shown, with its settings — on its own tab if its type changed.
      if (fresh.view_type !== options.viewType()) return options.navigate(fresh)
      activate(fresh)
    }).catch(() => {
      loadFailed.value = true
    }).finally(() => {
      loading = null
    })
    return loading
  }

  function setUrl(id: string | null) {
    const url = new URL(window.location.href)
    if (id) url.searchParams.set('view', id)
    else url.searchParams.delete('view')
    window.history.replaceState(window.history.state, '', url)
  }

  /** Moves on each time a view is opened: a queued Update built on an earlier opening knows it. */
  let generation = 0
  function activate(view: SavedView) {
    generation++
    if (active.value === null) defaults = viewKeysOf(prefs.value)
    pending.value = null
    active.value = view
    unavailable.value = false
    prefs.value = applyConfig(prefs.value, view.config)
    setUrl(view.id)
  }

  /**
   * The person's own settings arrived after a saved view was opened (the menu answers from the first
   * paint): they are the default kept aside, never the empty settings of before.
   */
  function rebaseDefaults(loaded: ViewPreferences) {
    if (active.value !== null) defaults = viewKeysOf(loaded)
  }

  /**
   * One write at a time per view: the next one is sent with the version the previous answer gave
   * (two quick moves, or a rename then a move, are never a 409 against oneself).
   */
  const queues = new Map<string, Promise<unknown>>()
  function queued<T>(id: string, write: () => Promise<T>): Promise<T> {
    const next = (queues.get(id) ?? Promise.resolve()).catch(() => undefined).then(write)
    queues.set(id, next)
    void next.catch(() => undefined).finally(() => {
      if (queues.get(id) === next) queues.delete(id)
    })
    return next
  }
  const versionOf = (id: string, fallback: number) => views.value?.find((v) => v.id === id)?.version ?? (active.value?.id === id ? active.value.version : fallback)

  function deactivate() {
    if (active.value !== null && defaults !== null) prefs.value = { ...applyConfig(prefs.value, {}), ...defaults }
    active.value = null
    defaults = null
    setUrl(null)
  }

  /** On load: ?view={id} opens that view; one that cannot be read leaves the default and says so. */
  async function fromUrl(): Promise<void> {
    const id = new URL(window.location.href).searchParams.get('view')
    if (!id) return
    if (!ULID.test(id)) {
      unavailable.value = true
      setUrl(null)
      return
    }
    try {
      const { data } = await api.get(id)
      if (data.view_type !== options.viewType()) {
        // Opened on the wrong tab: the view decides where it shows.
        options.navigate(data)
        return
      }
      activate(data)
    } catch (error) {
      if (error instanceof HttpError && error.status === 404) {
        unavailable.value = true
        setUrl(null)
        return
      }
      toast({ variant: 'error', title: t('savedViews.menu.loadFailed'), action: { label: t('actions.retry'), onAction: () => void fromUrl() } })
    }
  }

  function select(id: string | null) {
    if (id === null) return deactivate()
    const view = views.value?.find((v) => v.id === id)
    if (!view) return
    if (view.view_type !== options.viewType()) return options.navigate(view)
    activate(view)
  }

  function reset() {
    if (active.value) prefs.value = applyConfig(prefs.value, pending.value ?? active.value.config)
  }

  /** The newest known version of a view, in the list. */
  function replaceInList(view: SavedView) {
    if (views.value) views.value = views.value.map((v) => (v.id === view.id ? view : v))
  }
  /** The list and the open view's base alike (opening, Reload, my own config write). */
  function replace(view: SavedView) {
    replaceInList(view)
    if (active.value?.id === view.id) active.value = view
  }
  /**
   * The answer to my own rename or move: the list takes it; the open view takes its name and place,
   * and its version only when the write went on top of the base itself (nobody else's change between)
   * and left the config as the base has it.
   */
  function settle(view: SavedView, sentVersion: number) {
    replaceInList(view)
    const base = active.value
    if (!base || base.id !== view.id) return
    const onTop = base.version === sentVersion && sameConfig(view.config, base.config)
    active.value = { ...base, name: view.name, position: view.position, ...(onTop ? { version: view.version } : {}) }
  }
  /** The open view's base version, read when a queued write is finally sent. */
  const baseVersion = (id: string, fallback: number) => (active.value?.id === id ? active.value.version : fallback)

  let reloading = false
  async function reloadActive() {
    const current = active.value
    // A merged conflict toast runs every merged action: one Reload is enough.
    if (!current || reloading) return
    reloading = true
    try {
      const { data } = await api.get(current.id)
      replace(data)
      activate(data)
    } catch (error) {
      if (error instanceof HttpError && error.status === 404) {
        deactivate()
        unavailable.value = true
        void load()
        return
      }
      toast({ variant: 'error', title: t('toast.saveFailed') })
    } finally {
      reloading = false
    }
  }

  function conflict() {
    // One toast for a run of refused writes (a rename's 409 and the Update queued behind it).
    toast({
      variant: 'error', title: t('savedViews.toast.conflict'), description: t('savedViews.toast.conflictText'),
      action: { label: t('actions.reload'), onAction: () => void reloadActive() },
      coalesce: { key: 'saved-view-conflict', render: () => ({ title: t('savedViews.toast.conflict'), description: t('savedViews.toast.conflictText') }) },
    })
  }

  /** "Update view": the open view takes the current settings (If-Match). */
  async function update(): Promise<void> {
    const before = active.value
    if (!before || !before.can_edit) return
    const config = configOf(prefs.value, options.viewType())
    const opened = generation
    pending.value = config // clean at once (optimistic); the base itself moves with the answer
    try {
      // After any rename / move still on its way; If-Match is the base as it is then — unless the view
      // was opened again meanwhile (reselected, Reload): then the version this config was built on, so
      // a newer one from someone else answers 409 instead of being overwritten.
      const { data } = await queued(before.id, () => api.update(before.id, generation === opened ? baseVersion(before.id, before.version) : before.version, { config }))
      if (pending.value === config) pending.value = null // a later Update keeps its own
      if (generation === opened) replace(data)
      else replaceInList(data)
      toast({ variant: 'success', title: t('savedViews.toast.updated') })
    } catch (error) {
      if (pending.value === config) pending.value = null
      if (error instanceof HttpError && error.status === 409) return conflict()
      toast({ variant: 'error', title: t('savedViews.toast.failed') })
    }
  }

  /** "Save as view…", "Save as new", "Save as personal view": a new view of the current settings, opened at once. */
  async function create(name: string, shared: boolean): Promise<boolean> {
    const type = options.viewType()
    if (!type) return false
    const config = configOf(prefs.value, options.viewType())
    const temp: SavedView = {
      id: `tmp-${Date.now()}`, project_id: options.projectId, name: name.trim(), view_type: type, config, shared, mine: true, can_edit: true,
      position: '~', version: 1, created_at: null, updated_at: null,
    }
    const list = views.value ?? []
    views.value = shared ? [...list, temp] : [...list.filter((v) => !v.shared), temp, ...list.filter((v) => v.shared)]
    try {
      const { data } = await api.create(options.projectId, { name: name.trim(), view_type: type, config, shared })
      views.value = (views.value ?? []).map((v) => (v.id === temp.id ? data : v))
      activate(data)
      toast({ variant: 'success', title: t('savedViews.toast.saved') })
      return true
    } catch (error) {
      views.value = (views.value ?? []).filter((v) => v.id !== temp.id)
      toast({ variant: 'error', title: error instanceof HttpError && error.code === 'saved_views_limit' ? t('savedViews.toast.limit') : t('savedViews.toast.failed') })
      return false
    }
  }

  async function rename(id: string, name: string): Promise<void> {
    const before = views.value?.find((v) => v.id === id)
    if (!before || name.trim() === '' || name.trim() === before.name) return
    const renamed = (to: string) => {
      replaceInList({ ...(views.value?.find((v) => v.id === id) ?? before), name: to })
      if (active.value?.id === id) active.value = { ...active.value, name: to }
    }
    renamed(name.trim())
    let sent = before.version
    try {
      const { data } = await queued(id, () => api.update(id, (sent = versionOf(id, before.version)), { name: name.trim() }))
      settle(data, sent)
    } catch (error) {
      renamed(before.name)
      if (error instanceof HttpError && error.status === 409) {
        void load()
        return conflict()
      }
      toast({ variant: 'error', title: t('savedViews.toast.failed') })
    }
  }

  async function move(id: string, target: { after_id: string } | { before_id: string }): Promise<boolean> {
    const list = views.value
    const view = list?.find((v) => v.id === id)
    if (!list || !view) return false
    views.value = reorder(list, id, target)
    let sent = view.version
    try {
      const { data } = await queued(id, () => api.update(id, (sent = versionOf(id, view.version)), target))
      settle(data, sent)
      return true
    } catch (error) {
      views.value = list
      void load() // several moves may have been waiting: the list as the server has it
      if (error instanceof HttpError && error.status === 409) {
        conflict()
        return false
      }
      toast({ variant: 'error', title: t('savedViews.toast.failed') })
      return false
    }
  }

  async function remove(id: string): Promise<void> {
    const list = views.value
    const view = list?.find((v) => v.id === id)
    if (!list || !view) return
    views.value = list.filter((v) => v.id !== id)
    const wasActive = active.value?.id === id
    if (wasActive) deactivate()
    try {
      const { undo_token } = await api.remove(id)
      undo.offer({
        token: undo_token,
        title: t('savedViews.toast.deleted'),
        description: t('savedViews.toast.deletedText', { name: view.name }),
        onUndone: () => void load().then(() => {
          const back = views.value?.find((v) => v.id === id)
          if (wasActive && back) activate(back)
        }),
      })
    } catch {
      views.value = list
      if (wasActive) activate(view)
      toast({ variant: 'error', title: t('savedViews.toast.failed') })
    }
  }

  return {
    views, meta, loadFailed, active, unavailable, modified, persisted,
    load, fromUrl, select, reset, update, create, rename, move, remove, reloadActive, rebaseDefaults,
  }
}

export type SavedViewsState = ReturnType<typeof useSavedViews>
