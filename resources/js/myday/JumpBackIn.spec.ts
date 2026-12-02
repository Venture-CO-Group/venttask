import { afterEach, describe, expect, it } from 'vitest'
import { enableAutoUnmount, mount, RouterLinkStub } from '@vue/test-utils'
import { createI18n, I18N_KEY } from '@/i18n'
import type { RecentItem } from '@/sidebar/api'
import JumpBackIn from './JumpBackIn.vue'

/* M6.10 — My Day "Jump back in" card (Figma 152:25696 + dev note 1 of 152:25876). */
enableAutoUnmount(afterEach)
const ago = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString()
const items: RecentItem[] = [
  { type: 'project', id: 'P1', title: 'Website relaunch', opened_at: ago(5) },
  { type: 'task', id: 'T1', title: 'Review homepage hero copy', opened_at: ago(20), project: { id: 'P1', name: 'Website relaunch' } },
  { type: 'project', id: 'P2', title: 'NKA grant 2026', opened_at: ago(60) },
  { type: 'task', id: 'T2', title: 'Send offer to Redrent', opened_at: ago(60 * 26) },
  { type: 'task', id: 'T3', title: 'Copy guidelines', opened_at: ago(60 * 27) },
  { type: 'task', id: 'T4', title: 'Sixth', opened_at: ago(60 * 30) },
]
const render = (list = items, locale = 'en') =>
  mount(JumpBackIn, { props: { slug: 'alpha', items: list, locale }, global: { provide: { [I18N_KEY as symbol]: createI18n(locale) }, stubs: { Link: RouterLinkStub } } })

describe('Jump back in', () => {
  it('shows at most five, newest first, as links with "type · when"', () => {
    const w = render()
    expect(w.get('h2').text()).toBe('Jump back in')
    const rows = w.findAllComponents(RouterLinkStub)
    expect(rows).toHaveLength(5)
    expect(rows.map((r) => r.attributes('href') ?? (r.vm.$attrs.href as string))).toEqual(['/w/alpha/p/P1', '/w/alpha?task=T1', '/w/alpha/p/P2', '/w/alpha?task=T2', '/w/alpha?task=T3'])
    expect(rows[0].text()).toContain('Website relaunch')
    expect(rows[0].text()).toMatch(/project · 5 min\. ago/)
    expect(rows[1].text()).toMatch(/task · 20 min\. ago/)
    expect(rows[3].text()).toContain('task · yesterday')
  })

  it('M7.2 (a): shows an opened doc with its project, linking into the Docs tab (Figma 167:26654)', () => {
    const w = render([{ type: 'doc', id: 'D1', title: 'Launch brief', opened_at: ago(120), project: { id: 'P1', name: 'Website relaunch' } }])
    const row = w.findAllComponents(RouterLinkStub)[0]!
    expect(row.attributes('href') ?? (row.vm.$attrs.href as string)).toBe('/w/alpha/p/P1/docs?doc=D1')
    expect(row.text()).toContain('Launch brief')
    expect(row.text()).toContain('Doc · Website relaunch')
  })

  it('speaks the person\'s language', () => {
    const w = render(items.slice(0, 1), 'hu')
    expect(w.get('h2').text()).toBe('Folytasd, ahol abbahagytad')
    expect(w.text()).toContain('projekt')
  })
})
