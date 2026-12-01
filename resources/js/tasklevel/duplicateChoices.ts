import { settingsApi } from '@/settings/api'

/**
 * Figma 139:19635 dev note 1: the duplicate options are remembered per person. M6.13 (owner,
 * 2026-12-01; H51 (2)): on the account (user_profiles.ui_prefs.duplicate, the shared
 * `preferences` prop), so every device opens the dialog with the same ticks. This browser keeps a
 * copy only as a fallback (a page without the prop, or a save that has not arrived yet).
 */
export type DuplicateOption = 'description' | 'subtasks' | 'assignee' | 'dates' | 'labels' | 'followers' | 'projects'
export type DuplicateChoices = Record<DuplicateOption, boolean>

export const DUPLICATE_DEFAULTS: DuplicateChoices = {
  description: true, subtasks: true, assignee: false, dates: true, labels: true, followers: false, projects: true,
}
const KEY = 'venttask.duplicate.choices'

interface PageLike {
  props?: Record<string, unknown>
}

function pick(saved: unknown): Partial<DuplicateChoices> {
  if (!saved || typeof saved !== 'object') return {}
  const out: Partial<DuplicateChoices> = {}
  for (const key of Object.keys(DUPLICATE_DEFAULTS) as DuplicateOption[]) {
    const value = (saved as Record<string, unknown>)[key]
    if (typeof value === 'boolean') out[key] = value
  }
  return out
}

function cached(): Partial<DuplicateChoices> {
  try {
    return pick(JSON.parse(localStorage.getItem(KEY) ?? 'null'))
  } catch {
    return {}
  }
}

function cache(choices: DuplicateChoices): void {
  try {
    localStorage.setItem(KEY, JSON.stringify(choices))
  } catch {
    // private window or blocked storage: the account still has them
  }
}

function fromAccount(page: PageLike | null): Partial<DuplicateChoices> | null {
  const preferences = page?.props?.preferences as { duplicate?: unknown } | null | undefined
  return preferences && preferences.duplicate && typeof preferences.duplicate === 'object' ? pick(preferences.duplicate) : null
}

/** The account's ticks; without them (signed-out page, older payload) this browser's copy; else the defaults. */
export function loadChoices(page: PageLike | null = null): DuplicateChoices {
  return { ...DUPLICATE_DEFAULTS, ...(fromAccount(page) ?? cached()) }
}

/**
 * Saved for the person: shown at once (the shared prop and the local copy), then the PATCH. Refused
 * — the prop goes back and the caller tells the person (rule 6); the duplicate itself is not undone.
 */
export async function saveChoices(choices: DuplicateChoices, page: PageLike | null = null): Promise<void> {
  const preferences = (page?.props?.preferences ?? null) as Record<string, unknown> | null
  const before = preferences?.duplicate
  const same = before !== undefined && JSON.stringify(loadChoices(page)) === JSON.stringify(choices)
  cache(choices)
  if (same) return
  if (page?.props && preferences) page.props.preferences = { ...preferences, duplicate: { ...choices } }
  try {
    await settingsApi.savePreferences({ duplicate: { ...choices } })
  } catch (error) {
    if (page?.props && preferences) page.props.preferences = { ...preferences, duplicate: before }
    throw error
  }
}
