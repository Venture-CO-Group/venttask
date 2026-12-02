import { afterEach, describe, expect, it, vi } from 'vitest'
import { relative, setup } from './public-board'

/** M7.9: the public board page's own small script (ADR-0023; Figma 167:26634 dev note 4). */
afterEach(() => vi.unstubAllGlobals())

const NOW = Date.parse('2026-12-02T10:00:00Z')

describe('the public board script — M7.9', () => {
  it('says “updated … ago” in the page language with Intl', () => {
    expect(relative('2026-12-02T09:58:00Z', 'en', NOW)).toBe('2 min. ago')
    expect(relative('2026-12-02T09:58:00Z', 'hu', NOW)).toContain('2')
    expect(relative('not a date', 'en', NOW)).toBe('')
  })

  it('fills the relative time, keeps the server stamp as a title, and leaves an all-day date alone', () => {
    document.documentElement.lang = 'en'
    document.body.innerHTML = `
      <p><time datetime="2026-12-02T09:00:00+00:00" data-relative>Dec 2, 2026, 9:00 AM</time></p>
      <time id="day" datetime="2026-12-04">Dec 4</time>
      <details class="pb-column" open><summary>To do</summary></details>`
    setup(document, NOW)
    const rel = document.querySelector('time[data-relative]')!
    expect(rel.textContent).toBe('1 hr. ago')
    expect(rel.getAttribute('title')).toBe('Dec 2, 2026, 9:00 AM')
    expect(document.getElementById('day')!.textContent).toBe('Dec 4')
  })

  it('shows a timed due date on the reader’s own day (a day boundary in Budapest)', () => {
    document.documentElement.lang = 'en'
    document.body.innerHTML = '<time id="at" datetime="2026-12-04T23:30:00+00:00" data-timed>Dec 4</time><time id="day" datetime="2026-12-04">Dec 4</time>'
    setup(document, NOW, 'Europe/Budapest')
    expect(document.getElementById('at')!.textContent).toBe('Dec 5')
    expect(document.getElementById('day')!.textContent).toBe('Dec 4')
    document.getElementById('at')!.textContent = 'Dec 4'
    setup(document, NOW, 'America/Mexico_City')
    expect(document.getElementById('at')!.textContent).toBe('Dec 4')
  })

  it('folds a section only on a phone', () => {
    document.body.innerHTML = '<details class="pb-column" open><summary>To do</summary><p>x</p></details>'
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('min-width') }))
    setup(document, NOW)
    const event = new MouseEvent('click', { cancelable: true, bubbles: true })
    document.querySelector('summary')!.dispatchEvent(event)
    expect(event.defaultPrevented).toBe(true)

    document.body.innerHTML = '<details class="pb-column" open><summary>To do</summary><p>x</p></details>'
    vi.stubGlobal('matchMedia', () => ({ matches: false }))
    setup(document, NOW)
    const tap = new MouseEvent('click', { cancelable: true, bubbles: true })
    document.querySelector('summary')!.dispatchEvent(tap)
    expect(tap.defaultPrevented).toBe(false)
  })
})
