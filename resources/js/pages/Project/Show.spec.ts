import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { enableAutoUnmount, flushPromises as flushMicrotasks, mount } from '@vue/test-utils'

// The list, board and panel are async chunks (M6.10 bundle budget): transformed once up front, so
// their imports land within a flush.
beforeAll(async () => {
  await Promise.all([import('@/project/TaskList.vue'), import('@/project/TaskBoard.vue'), import('@/project/TaskPanel.vue'), import('@/project/ManageViewsDialog.vue'), import('@/project/SaveViewDialog.vue')])
})
/** Let the async components' imports land too. */
async function flushPromises(): Promise<void> {
  for (let i = 0; i < 3; i++) {
    await flushMicrotasks()
    await new Promise((resolve) => setTimeout(resolve, 0))
  }
}
import { useToast } from '@venture-co-group/ui'
import { createI18n, I18N_KEY } from '@/i18n'
import { installHistoryGate } from '@/historyGate'

// As in app.ts: the gate goes in before Inertia's popstate listener (registered in a test below).
installHistoryGate()

vi.mock('@inertiajs/vue3', async (original) => {
  const vue = await import('vue')
  return {
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { shell: { user: { sub: 'me', name: 'Me' }, workspaces: [] }, preferences: { weekStart: 1, timezone: 'UTC' } } }),
    router: { post: vi.fn(), visit: vi.fn() },
    Head: vue.defineComponent({ render: () => null }),
    Link: vue.defineComponent({ props: { href: { type: String, required: true } }, setup: (p, { slots, attrs }) => () => vue.h('a', { ...attrs, href: p.href }, slots.default?.()) }),
  }
})

const Show = (await import('./Show.vue')).default
enableAutoUnmount(afterEach)

const sections = [
  { id: 'S1', name: 'To do', position: 'F', is_done_column: false, wip_limit: null },
  { id: 'S2', name: 'Review', position: 'V', is_done_column: false, wip_limit: null },
]
const task = (id: string, position: string, sectionId = 'S1') => ({
  id, title: `Task ${id}`, assignee_sub: null, priority: 'none', start_on: null, due_on: null, due_at: null, completed: false,
  completed_at: null, version: 1, created_at: null, section_id: sectionId, position, subtasks: { total: 0, done: 0 },
})

let saved: unknown[] = []
let prefsFail = false
let savedPrefs: Record<string, unknown> = {}
let holdPrefs: Promise<void> | null = null
let extraMembers: { sub: string; name: string; role: string }[] = []
let assignable: string[] | null = null
/** M7.3: the saved views the stub serves, and the writes it saw. */
let views: Record<string, unknown>[] = []
let viewWrites: { method: string; url: string; body: unknown; ifMatch: string | null }[] = []
let viewConflict = false
/** Holds every PATCH until released (a write still on its way). */
let holdPatch: Promise<void> | null = null
const savedView = (id: string, over: Record<string, unknown> = {}) => ({
  id, project_id: 'P1', name: `View ${id}`, view_type: 'list', config: { filter: { overdue: true }, sort: { field: 'title', dir: 'desc' } },
  shared: true, mine: false, can_edit: true, position: 'a0', version: 3, created_at: null, updated_at: null, ...over,
})
function stubApi() {
  saved = []
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status })
    if (url.includes('saved-views')) {
      const method = init?.method ?? 'GET'
      if (method !== 'GET') viewWrites.push({ method, url, body: init.body ? JSON.parse(String(init.body)) : null, ifMatch: (init.headers as Record<string, string>)?.['If-Match'] ?? null })
      if (url.endsWith('/projects/P1/saved-views') && method === 'GET') return json({ data: views, meta: { can_save_personal: true, can_save_shared: true } })
      if (url.endsWith('/projects/P1/saved-views')) {
        const body = JSON.parse(String(init.body))
        return json({ data: savedView('01NEWVIEW0000000000000000A', { ...body, mine: true, version: 1 }) }, 201)
      }
      if (method === 'PATCH' && holdPatch) await holdPatch // the server answers once released
      const id = url.split('/saved-views/')[1]!
      const found = views.find((v) => v.id === id)
      if (!found) return json({ message: 'Not found', code: 'not_found' }, 404)
      // As the server: a stale If-Match is a 409 with the current view; a write moves the version on.
      const sent = (init?.headers as Record<string, string> | undefined)?.['If-Match']
      if (method === 'PATCH' && (viewConflict || sent !== `"${found.version}"`)) return json({ message: 'Conflict', code: 'version_conflict', current: found }, 409)
      if (method === 'PATCH') {
        const { after_id: _a, before_id: _b, ...changes } = JSON.parse(String(init.body)) as Record<string, unknown>
        const next = { ...found, ...changes, version: Number(found.version) + 1 }
        views = views.map((v) => (v.id === id ? next : v))
        return json({ data: next })
      }
      return json({ data: found })
    }
    if (url.includes('/tasks?') || url.endsWith('/tasks')) return json({ role: 'editor', sections, data: [task('a', 'F'), task('b', 'V')], next_cursor: null })
    if (url.endsWith('/members')) return json({ data: [{ sub: 'me', name: 'Me', role: 'member' }, ...extraMembers] })
    if (url.endsWith('/assignable')) return assignable ? json({ data: assignable }) : new Response('{}', { status: 403 })
    if (url.endsWith('/view-preferences') && init.method === 'PUT') {
      saved.push(JSON.parse(String(init.body)))
      return json({ data: JSON.parse(String(init.body)) })
    }
    if (url.endsWith('/view-preferences') && holdPrefs) await holdPrefs
    if (url.endsWith('/view-preferences')) return prefsFail ? new Response('{}', { status: 500 }) : json({ data: savedPrefs })
    if (/\/tasks\/[A-Za-z]+\/subtasks$/.test(url)) return json({ data: [], next_cursor: null })
    if (/\/tasks\/[A-Za-z]+$/.test(url) && (!init || !init.method || init.method === 'GET')) return json({ data: { ...task('a', 'F'), role: 'editor', projects: [] } })
    if (url.endsWith('/move')) {
      const body = JSON.parse(String(init.body))
      return json({ data: { ...task('a', 'k', body.section_id), projects: [{ project_id: 'P1', section_id: body.section_id, position: 'k' }] } })
    }
    return json({})
  }))
}

function render(view: 'list' | 'board' = 'list') {
  return mount(Show, {
    attachTo: document.body,
    props: {
      workspace: { id: 'W', slug: 'alpha', name: 'Alpha', role: 'member' },
      project: { id: 'P1', name: 'Launch', color: null, icon: null, visibility: 'workspace', default_view: 'list', archived: false, role: 'editor', version: 1 },
      view,
    },
    global: { provide: { [I18N_KEY as symbol]: createI18n('en') } },
  })
}

beforeEach(() => {
  stubApi()
  useToast().clear()
  window.matchMedia = ((q: string) => ({ matches: false, media: q, addEventListener() {}, removeEventListener() {} })) as unknown as typeof window.matchMedia
})
afterEach(() => {
  vi.unstubAllGlobals()
  prefsFail = false
  savedPrefs = {}
  extraMembers = []
  assignable = null
  views = []
  viewWrites = []
  viewConflict = false
  holdPatch = null
  window.history.replaceState(null, '', '/')
})

describe('who may be assigned — M7.2a (Figma 182:28632, rule 2)', () => {
  const pickerOf = async (w: ReturnType<typeof render>) => {
    await w.get('[data-task-id="a"] [data-testid="assignees-trigger"]').trigger('click')
    await flushPromises()
    return document.querySelector('[data-testid="assignees-picker"]')!
  }

  it('an editor’s page reads the project’s assignable list; a row (its projects unknown) locks nobody', async () => {
    extraMembers = [{ sub: 'kata', name: 'Kata Tóth', role: 'member' }]
    assignable = ['me']
    const w = render()
    await flushPromises()
    const fetched = (fetch as unknown as { mock: { calls: [string][] } }).mock.calls.map((c) => c[0])
    expect(fetched).toContain('/api/v1/w/alpha/projects/P1/assignable')
    const picker = await pickerOf(w)
    expect(picker.querySelector('[data-sub="kata"]')?.classList.contains('is-blocked')).toBe(false)
  })

  it('a list it cannot read locks nobody — and says so in the console, not silently', async () => {
    extraMembers = [{ sub: 'kata', name: 'Kata Tóth', role: 'member' }]
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const w = render()
    await flushPromises()
    expect(warn).toHaveBeenCalledWith(expect.stringContaining('who may be assigned'), expect.anything())
    warn.mockRestore()
    const picker = await pickerOf(w)
    expect(picker.querySelector('[data-sub="kata"]')?.classList.contains('is-blocked')).toBe(false)
  })
})

describe('Project page (M1.2)', () => {
  it('loads the board and shows the progress line', async () => {
    const w = render()
    await flushPromises()
    expect(w.findAll('.row__text').map((r) => r.text())).toEqual(['Task a', 'Task b'])
    expect(w.get('.head__meta').text()).toBe('0 of 2 done')
  })

  it('announces the new place after a keyboard move (UI/UX 9)', async () => {
    const w = render('board')
    await flushPromises()
    await w.get('[data-card-id="a"]').trigger('keydown', { key: 'ArrowRight', metaKey: true })
    await flushPromises()
    expect(w.get('[aria-live="polite"]').text()).toBe('Moved to Review, position 1 of 1')
  })

  it('shows the bulk bar once tasks are selected', async () => {
    const w = render()
    await flushPromises()
    await w.findAll('.row')[0]!.trigger('click', { ctrlKey: true })
    await nextTick()
    expect(document.querySelector('.bulk__count')?.textContent).toBe('1 selected')
  })

  it('remembers a filter chip per person and project (saved after a pause)', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    const w = render()
    await flushPromises()
    const mine = w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!
    await mine.trigger('click')
    vi.advanceTimersByTime(600)
    await flushPromises()
    expect(saved.at(-1)).toMatchObject({ filter: { mine: true } })
    expect(w.findAll('.row')).toHaveLength(0)
    vi.useRealTimers()
  })

  it('a later change (a scroll) never postpones saving an earlier choice: one save carries both', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    const w = render()
    await flushPromises()
    const mine = w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!
    await mine.trigger('click')
    vi.advanceTimersByTime(400)
    await w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.trigger('click')
    await w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.trigger('click')
    vi.advanceTimersByTime(150)
    await flushPromises()
    expect(saved).toHaveLength(1)
    expect(saved.at(-1)).toMatchObject({ filter: { mine: true } })
    vi.useRealTimers()
  })

  it('saves a pending change when the page is left (keepalive), so a reload keeps it', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    const w = render()
    await flushPromises()
    await w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.trigger('click')
    window.dispatchEvent(new Event('pagehide'))
    await flushPromises()
    expect(saved.at(-1)).toMatchObject({ filter: { mine: true } })
    const put = vi.mocked(fetch).mock.calls.find(([url, init]) => String(url).endsWith('/view-preferences') && init?.method === 'PUT')
    expect(put?.[1]?.keepalive).toBe(true)
    vi.advanceTimersByTime(1000)
    await flushPromises()
    expect(saved).toHaveLength(1)
    vi.useRealTimers()
  })

  it('keeps — and saves — a choice made while the saved settings were still loading', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    savedPrefs = { sort: { field: 'due', dir: 'asc' } }
    let release = () => {}
    holdPrefs = new Promise((r) => (release = r))
    const w = render()
    await flushPromises()
    const mine = w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!
    await mine.trigger('click')
    release()
    await flushPromises()
    vi.advanceTimersByTime(600)
    await flushPromises()
    expect(saved.at(-1)).toMatchObject({ filter: { mine: true }, sort: { field: 'due', dir: 'asc' } })
    holdPrefs = null
    savedPrefs = {}
    vi.useRealTimers()
  })

  it('starts with the done section collapsed until the person decides', async () => {
    sections[1]!.is_done_column = true
    try {
      const w = render()
      await flushPromises()
      expect(w.findAll('.group__toggle').map((g) => g.attributes('aria-expanded'))).toEqual(['true', 'false'])
    } finally {
      sections[1]!.is_done_column = false
    }
  })

  it('never overwrites saved settings when they could not be loaded, and never saves the defaults', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    prefsFail = true
    render()
    await flushPromises()
    vi.advanceTimersByTime(1000)
    await flushPromises()
    expect(saved).toEqual([])
    vi.useRealTimers()
  })

  it('narrows the selection to what a new filter still shows', async () => {
    const w = render()
    await flushPromises()
    await w.findAll('.row')[0]!.trigger('click', { ctrlKey: true })
    await nextTick()
    expect(document.querySelector('.bulk__count')?.textContent).toBe('1 selected')
    await w.findAll('.vt-chip').find((c) => c.text() === 'Overdue')!.trigger('click')
    await nextTick()
    await nextTick()
    expect(document.querySelector('.bulk__count')).toBeNull()
  })

  it('refuses a keyboard move while sorted by something else than manual order, and says why', async () => {
    savedPrefs = { sort: { field: 'due', dir: 'asc' } }
    const w = render()
    await flushPromises()
    await w.findAll('.row')[0]!.trigger('keydown', { key: 'ArrowDown', metaKey: true })
    await flushPromises()
    expect(w.get('[aria-live="polite"]').text()).toBe('Keyboard moves work in manual order, grouped by section.')
    expect((fetch as unknown as { mock: { calls: [string][] } }).mock.calls.some(([url]) => url.endsWith('/move'))).toBe(false)
  })

  it('opens the task panel from a title with its own URL (?task=), and Back closes it', async () => {
    window.history.replaceState({}, '', '/w/alpha/p/P1')
    const w = render()
    await flushPromises()
    await w.findAll('.row__text')[0]!.trigger('click')
    await flushPromises()
    expect(new URL(window.location.href).searchParams.get('task')).toBe('a')
    expect(document.querySelector('.panel')).not.toBeNull()

    window.history.replaceState({}, '', '/w/alpha/p/P1')
    window.dispatchEvent(new PopStateEvent('popstate'))
    await flushPromises()
    expect(document.querySelector('.panel')).toBeNull()
  })

  it('opens the panel straight from a shared link', async () => {
    window.history.replaceState({}, '', '/w/alpha/p/P1?task=01JAAAAAAAAAAAAAAAAAAAAAAA')
    render()
    await flushPromises()
    expect(document.querySelector('.panel')).not.toBeNull()
    window.history.replaceState({}, '', '/')
  })

  it('closes the panel by stepping back, keeps Inertia out of it, and never stacks the same task twice', async () => {
    window.history.replaceState({}, '', '/w/alpha/p/P1')
    const inertia = vi.fn()
    window.addEventListener('popstate', inertia)
    const w = render()
    await flushPromises()
    await w.findAll('.row__text')[0]!.trigger('click')
    await w.findAll('.row__text')[0]!.trigger('click')
    await flushPromises()
    const back = vi.spyOn(window.history, 'go')
    await w.get('.panel__close').trigger('click')
    expect(back).toHaveBeenCalledWith(-1)

    window.history.replaceState({}, '', '/w/alpha/p/P1')
    window.dispatchEvent(new PopStateEvent('popstate', { state: {} }))
    await flushPromises()
    expect(document.querySelector('.panel')).toBeNull()
    expect(inertia).not.toHaveBeenCalled()
    window.removeEventListener('popstate', inertia)
  })

  it('leaves ⌘-click on a title to the browser (a new tab, U3) and selects with ⌘-click on the row (U1)', async () => {
    window.history.replaceState({}, '', '/w/alpha/p/P1')
    const w = render()
    await flushPromises()
    const title = w.findAll('.row__text')[0]!
    expect(title.attributes('href')).toMatch(/^\/w\/alpha\/p\/P1\?task=/)
    await title.trigger('click', { metaKey: true })
    await nextTick()
    expect(document.querySelector('.panel')).toBeNull()
    expect(document.querySelector('.bulk__count')).toBeNull()
    await w.findAll('.row')[0]!.trigger('click', { metaKey: true })
    await nextTick()
    expect(document.querySelector('.bulk__count')?.textContent).toBe('1 selected')
    // Esc clears the selection.
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await nextTick()
    expect(document.querySelector('.bulk__count')).toBeNull()
  })
})

describe('saved views — M7.3 (Figma 167:26610)', () => {
  const ID = '01J0000000000000000000000A'

  it('?view= opens the view over my settings; my own default stays what view_preferences keeps', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    views = [savedView(ID, { config: { filter: { mine: true } } })]
    savedPrefs = { filter: { overdue: true }, collapsed: [] }
    window.history.replaceState(null, '', `/w/alpha/p/P1?view=${ID}`)
    const w = render()
    await flushPromises()
    expect(w.get('[data-testid="saved-views-pill"]').text()).toContain(`View ${ID}`)
    expect(w.findAll('.row')).toHaveLength(0) // "only mine": nobody's tasks are mine
    // A personal change (a collapsed group) is saved — with the default's filter, not the view's.
    await w.findAll('.vt-chip').find((c) => c.text() === 'This week')!.trigger('click')
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(true)
    vi.advanceTimersByTime(600)
    await flushPromises()
    expect(saved).toEqual([])
    vi.useRealTimers()
  })

  it('a view that cannot be opened shows the warning banner and the default view', async () => {
    window.history.replaceState(null, '', `/w/alpha/p/P1?view=${ID}`)
    const w = render()
    await flushPromises()
    expect(w.find('[data-testid="saved-view-unavailable"]').text()).toContain('This view isn’t available')
    expect(w.findAll('.row')).toHaveLength(2)
    expect(window.location.search).toBe('')
  })

  it('Modified → Update view sends the current settings with If-Match; Reset goes back', async () => {
    views = [savedView(ID)]
    window.history.replaceState(null, '', `/w/alpha/p/P1?view=${ID}`)
    const w = render()
    await flushPromises()
    expect(w.find('[data-testid="saved-view-changes"]').exists()).toBe(false)
    await w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.trigger('click')
    await w.get('[data-testid="saved-view-update"]').trigger('click')
    await flushPromises()
    expect(viewWrites.at(-1)).toMatchObject({ method: 'PATCH', ifMatch: '"3"', body: { config: { filter: { overdue: true, mine: true }, sort: { field: 'title', dir: 'desc' } } } })
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(false)

    await w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.trigger('click')
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(true)
    await w.get('[data-testid="saved-view-reset"]').trigger('click')
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(false)
  })

  it('a 409 on Update rolls back and says so with Reload — never a silent overwrite', async () => {
    views = [savedView(ID)]
    viewConflict = true
    window.history.replaceState(null, '', `/w/alpha/p/P1?view=${ID}`)
    const w = render()
    await flushPromises()
    await w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.trigger('click')
    await w.get('[data-testid="saved-view-update"]').trigger('click')
    await flushPromises()
    const toast = useToast().toasts.at(-1)
    expect(toast).toMatchObject({ variant: 'error', title: 'Couldn’t update the view', action: { label: 'Reload' } })
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(true)
  })

  it('a newer version from someone else is shown with its settings, never "Modified" (review B1)', async () => {
    views = [savedView(ID)]
    window.history.replaceState(null, '', `/w/alpha/p/P1?view=${ID}`)
    const w = render()
    await flushPromises()
    expect(w.findAll('.row')).toHaveLength(0) // v3: overdue only
    views = [savedView(ID, { version: 4, config: {} })]
    await w.get('[data-testid="saved-views-pill"]').trigger('click') // the menu reads the list again
    await flushPromises()
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(false)
    expect(w.findAll('.row')).toHaveLength(2)
  })

  it('a view chosen before my settings arrived never overwrites my default (review S1)', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    views = [savedView(ID)]
    savedPrefs = { filter: { week: true }, collapsed: [] }
    let release: () => void = () => undefined
    holdPrefs = new Promise<void>((resolve) => (release = resolve))
    const w = render()
    await flushPromises()
    await w.get('[data-testid="saved-views-pill"]').trigger('click')
    await flushPromises()
    await w.get(`[data-view="${ID}"]`).trigger('click')
    release()
    holdPrefs = null
    await flushPromises()
    // A personal change while the view is on: saved with my own filter, not the view's or none.
    await w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.trigger('click')
    vi.advanceTimersByTime(600)
    await flushPromises()
    // Explicit: nothing was saved without my own filter (before the fix, one save dropped it).
    expect(saved.filter((body) => (body as { filter?: { week?: boolean } }).filter?.week !== true)).toEqual([])
    vi.useRealTimers()
  })

  /** Opens the view (v3) from its link and changes it here: "Modified". */
  async function modifiedView(list: Record<string, unknown>[] = [savedView(ID)]) {
    views = list
    window.history.replaceState(null, '', `/w/alpha/p/P1?view=${ID}`)
    const w = render()
    await flushPromises()
    await w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.trigger('click')
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(true)
    return w
  }
  /** Someone else saves v4 of the view; the menu reads the list again. */
  async function colleagueSavesV4(w: ReturnType<typeof render>) {
    views = views.map((v) => (v.id === ID ? { ...v, version: 4, config: { filter: { week: true } } } : v))
    await w.get('[data-testid="saved-views-pill"]').trigger('click')
    await flushPromises()
  }
  /** The dialogs are async chunks: wait until one is there (a loaded machine can be slow). */
  async function element<T extends HTMLElement>(selector: string): Promise<T> {
    await vi.waitFor(() => expect(document.querySelector(selector)).not.toBeNull())
    return document.querySelector<T>(selector)!
  }
  async function renameInManage(w: ReturnType<typeof render>, name: string) {
    await w.get('[data-testid="saved-views-manage"]').trigger('click')
    await flushPromises()
    ;(await element('[data-testid="manage-view-row"] [data-testid="manage-view-rename"]')).click()
    await flushPromises()
    const input = document.querySelector<HTMLInputElement>('[data-testid="manage-view-input"]')!
    input.value = name
    input.dispatchEvent(new Event('input'))
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await flushPromises()
  }

  it('a modified view keeps the version it was built on: Update sends If-Match "3" and gets the 409', async () => {
    const w = await modifiedView()
    await colleagueSavesV4(w)
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(true)
    await w.get('[data-testid="saved-view-update"]').trigger('click')
    await flushPromises()
    expect(viewWrites.at(-1)).toMatchObject({ method: 'PATCH', ifMatch: '"3"' })
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'Couldn’t update the view' })
    expect(views[0]).toMatchObject({ version: 4, config: { filter: { week: true } } }) // the colleague's change stands
  })

  it('a rename does not move a modified view\'s base past someone else\'s change (rule 7)', async () => {
    const w = await modifiedView()
    await colleagueSavesV4(w)
    await renameInManage(w, 'Renamed')
    expect(viewWrites.at(-1)).toMatchObject({ method: 'PATCH', ifMatch: '"4"', body: { name: 'Renamed' } })
    expect(w.get('[data-testid="saved-views-pill"]').text()).toContain('Renamed')
    await w.get('[data-testid="saved-view-update"]').trigger('click')
    await flushPromises()
    expect(viewWrites.at(-1)).toMatchObject({ method: 'PATCH', ifMatch: '"3"' }) // the pre-rename base
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'Couldn’t update the view' })
    expect(views[0]).toMatchObject({ version: 5, config: { filter: { week: true } } })
  })

  it('my own rename, then Update: no false "someone else changed it"', async () => {
    const w = await modifiedView()
    await w.get('[data-testid="saved-views-pill"]').trigger('click')
    await flushPromises()
    await renameInManage(w, 'Renamed')
    await w.get('[data-testid="saved-view-update"]').trigger('click')
    await flushPromises()
    expect(viewWrites.map((x) => x.ifMatch)).toEqual(['"3"', '"4"'])
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'success' })
    expect(views[0]).toMatchObject({ version: 5, name: 'Renamed', config: { filter: { overdue: true, mine: true } } })
  })

  it('Update clicked while my rename is on its way: sent after it, on top of it — no false 409', async () => {
    const w = await modifiedView()
    await w.get('[data-testid="saved-views-pill"]').trigger('click')
    await flushPromises()
    await w.get('[data-testid="saved-views-manage"]').trigger('click')
    await flushPromises()
    ;(await element('[data-testid="manage-view-rename"]')).click()
    await flushPromises()
    const input = await element<HTMLInputElement>('[data-testid="manage-view-input"]')
    input.value = 'Renamed'
    input.dispatchEvent(new Event('input'))
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await w.get('[data-testid="saved-view-update"]').trigger('click') // before the rename's answer
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(false) // clean at once
    await flushPromises()
    expect(viewWrites.map((x) => x.ifMatch)).toEqual(['"3"', '"4"'])
    expect(useToast().toasts.filter((x) => x.variant === 'error')).toEqual([])
    expect(views[0]).toMatchObject({ version: 5, name: 'Renamed', config: { filter: { overdue: true, mine: true } } })
  })

  it('the menu opened while my Update is on its way never takes a newer version over my settings', async () => {
    const w = await modifiedView()
    views = views.map((v) => ({ ...v, version: 4, config: { filter: { week: true } } })) // a colleague saved v4
    await w.get('[data-testid="saved-view-update"]').trigger('click')
    await w.get('[data-testid="saved-views-pill"]').trigger('click') // the list (v4) is read meanwhile
    await flushPromises()
    expect(viewWrites.at(-1)).toMatchObject({ method: 'PATCH', ifMatch: '"3"' })
    expect(useToast().toasts.at(-1)).toMatchObject({ variant: 'error', title: 'Couldn’t update the view' })
    // My settings stay on screen ("Only mine" on, not the colleague's "This week"): still Modified.
    expect(w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.classes()).toContain('is-selected')
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(true)
    expect(views[0]).toMatchObject({ version: 4, config: { filter: { week: true } } })
  })

  it('a newer version of another type, untouched here, opens on its own tab', async () => {
    const { router } = await import('@inertiajs/vue3')
    views = [savedView(ID)]
    window.history.replaceState(null, '', `/w/alpha/p/P1?view=${ID}`)
    const w = render()
    await flushPromises()
    views = [savedView(ID, { version: 4, view_type: 'board' })]
    await w.get('[data-testid="saved-views-pill"]').trigger('click')
    await flushPromises()
    expect(router.visit).toHaveBeenCalledWith(`/w/alpha/p/P1/board?view=${ID}`)
    expect(w.findAll('.row')).toHaveLength(0) // the list page kept the v3 settings meanwhile
  })

  it('the list read while my Update waits never puts a colleague\'s version on screen (held answer)', async () => {
    const w = await modifiedView()
    let release: () => void = () => undefined
    holdPatch = new Promise<void>((resolve) => (release = resolve))
    await w.get('[data-testid="saved-view-update"]').trigger('click')
    await flushPromises()
    views = views.map((v) => ({ ...v, version: 4, config: { filter: { week: true } } })) // a colleague saves v4 meanwhile
    await w.get('[data-testid="saved-views-pill"]').trigger('click')
    await flushPromises()
    // The list (v4) arrived while my Update was on its way: my settings stay, no switch to v4.
    expect(w.findAll('.vt-chip').find((c) => c.text() === 'This week')!.classes()).not.toContain('is-selected')
    expect(w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.classes()).toContain('is-selected')
    release()
    holdPatch = null
    await flushPromises()
    expect(viewWrites.at(-1)).toMatchObject({ method: 'PATCH', ifMatch: '"3"' })
    expect(views[0]).toMatchObject({ version: 4, config: { filter: { week: true } } }) // 409: theirs stands
    expect(w.find('[data-testid="saved-view-modified"]').exists()).toBe(true)
  })

  it('a view opened again while my Update waits: the Update keeps the version it was built on (no overwrite)', async () => {
    const w = await modifiedView()
    await w.get('[data-testid="saved-views-pill"]').trigger('click')
    await flushPromises()
    let release: () => void = () => undefined
    holdPatch = new Promise<void>((resolve) => (release = resolve))
    await renameInManage(w, 'Renamed') // sent with "3", held
    await w.get('[data-testid="saved-view-update"]').trigger('click') // queued behind the rename
    views = views.map((v) => ({ ...v, version: 4, config: { filter: { week: true } } })) // a colleague's v4
    await w.get('[data-testid="saved-views-pill"]').trigger('click')
    await flushPromises()
    await w.get(`[data-view="${ID}"]`).trigger('click') // I open it again: v4 on screen
    await flushPromises()
    release()
    holdPatch = null
    await flushPromises()
    // Neither write went through on top of the colleague's v4 with my old settings.
    expect(viewWrites.filter((x) => x.ifMatch === '"4"')).toEqual([])
    expect(views[0]).toMatchObject({ version: 4, config: { filter: { week: true } } })
    // Two refused writes, one conflict toast.
    expect(useToast().toasts.filter((x) => x.variant === 'error')).toHaveLength(1)
  })

  it('two quick moves go one after the other: the second with the version the first answer gave', async () => {
    views = [savedView(ID, { position: 'a0' }), savedView('01J0000000000000000000000B', { position: 'a1', version: 7 })]
    const w = render()
    await flushPromises()
    await w.get('[data-testid="saved-views-pill"]').trigger('click')
    await flushPromises()
    await w.get('[data-testid="saved-views-manage"]').trigger('click')
    await flushPromises()
    await element(`[data-sv-handle="${ID}"]`)
    const handle = () => document.querySelector<HTMLElement>(`[data-sv-handle="${ID}"]`)!
    handle().dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }))
    await nextTick()
    handle().dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }))
    await flushPromises()
    expect(viewWrites.map((x) => [x.ifMatch, x.body])).toEqual([
      ['"3"', { after_id: '01J0000000000000000000000B' }],
      ['"4"', { before_id: '01J0000000000000000000000B' }],
    ])
    expect(useToast().toasts.filter((x) => x.variant === 'error')).toEqual([])
  })

  it('a commenter on a shared view may only save a personal copy or reset', async () => {
    views = [savedView(ID, { can_edit: false })]
    window.history.replaceState(null, '', `/w/alpha/p/P1?view=${ID}`)
    const w = render()
    await flushPromises()
    await w.findAll('.vt-chip').find((c) => c.text() === 'Only mine')!.trigger('click')
    expect(w.find('[data-testid="saved-view-update"]').exists()).toBe(false)
    expect(w.find('[data-testid="saved-view-save-personal"]').exists()).toBe(true)
    expect(w.find('[data-testid="saved-view-reset"]').exists()).toBe(true)
  })
})
