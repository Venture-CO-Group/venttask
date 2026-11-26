import { describe, expect, it, vi } from 'vitest'
import { installHistoryGate, onOwnHistory } from './historyGate'

describe('history gate', () => {
  it('keeps a handled step from listeners added after it (Inertia), and lets the rest through', () => {
    installHistoryGate()
    const inertia = vi.fn()
    window.addEventListener('popstate', inertia)
    const off = onOwnHistory((event) => event.state?.mine === true)

    window.dispatchEvent(new PopStateEvent('popstate', { state: { mine: true } }))
    expect(inertia).not.toHaveBeenCalled()

    window.dispatchEvent(new PopStateEvent('popstate', { state: { mine: false } }))
    expect(inertia).toHaveBeenCalledTimes(1)

    off()
    window.dispatchEvent(new PopStateEvent('popstate', { state: { mine: true } }))
    expect(inertia).toHaveBeenCalledTimes(2)
    window.removeEventListener('popstate', inertia)
  })
})
