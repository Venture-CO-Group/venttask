import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const savePreferences = vi.fn()
vi.mock('@/settings/api', () => ({ settingsApi: { savePreferences: (changes: unknown) => savePreferences(changes) } }))

const { DUPLICATE_DEFAULTS, loadChoices, saveChoices } = await import('./duplicateChoices')

/** M6.13 (H51 (2)): the duplicate dialog's ticks live on the account; this browser keeps a fallback copy. */
describe('duplicate choices on the account', () => {
  beforeEach(() => {
    localStorage.clear()
    savePreferences.mockReset()
  })
  afterEach(() => localStorage.clear())

  it('reads the account first, then this browser, then the Figma defaults', () => {
    expect(loadChoices(null)).toEqual(DUPLICATE_DEFAULTS)
    localStorage.setItem('venttask.duplicate.choices', JSON.stringify({ assignee: true }))
    expect(loadChoices(null).assignee).toBe(true)
    const page = { props: { preferences: { duplicate: { ...DUPLICATE_DEFAULTS, followers: true } } } }
    expect(loadChoices(page)).toEqual({ ...DUPLICATE_DEFAULTS, followers: true }) // the account wins over the browser
  })

  it('saves to the account at once and goes back when refused', async () => {
    const page = { props: { preferences: { theme: 'dark', duplicate: { ...DUPLICATE_DEFAULTS } } as Record<string, unknown> } }
    savePreferences.mockResolvedValueOnce({ data: {} })
    await saveChoices({ ...DUPLICATE_DEFAULTS, assignee: true }, page)
    expect(savePreferences).toHaveBeenCalledWith({ duplicate: { ...DUPLICATE_DEFAULTS, assignee: true } })
    expect((page.props.preferences as { duplicate: Record<string, boolean> }).duplicate.assignee).toBe(true)

    savePreferences.mockRejectedValueOnce(new Error('offline'))
    await expect(saveChoices({ ...DUPLICATE_DEFAULTS, assignee: true, labels: false }, page)).rejects.toThrow('offline')
    expect((page.props.preferences as { duplicate: Record<string, boolean> }).duplicate).toEqual({ ...DUPLICATE_DEFAULTS, assignee: true })
    expect((page.props.preferences as { theme: string }).theme).toBe('dark')
  })

  it('does not call the server when nothing changed', async () => {
    const page = { props: { preferences: { duplicate: { ...DUPLICATE_DEFAULTS } } as Record<string, unknown> } }
    await saveChoices({ ...DUPLICATE_DEFAULTS }, page)
    expect(savePreferences).not.toHaveBeenCalled()
  })
})
