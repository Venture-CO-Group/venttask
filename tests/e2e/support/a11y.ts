import type { Page } from '@playwright/test'

/**
 * M5.6 — an in-house WCAG 2.2 AA audit of the rendered page (no third-party rule engine). It checks
 * what a page can get wrong on its own; the design tokens' own contrast is the design package's.
 *
 *  1.3.1 / 4.1.2  every visible control has an accessible name; images have alt; ids are unique;
 *                 nothing focusable hides under aria-hidden
 *  2.4.2 / 3.1.1  a page title and a document language
 *  1.3.1 / 2.4.1  one main landmark and a level-1 heading
 *  2.4.3          no positive tabindex
 *  1.4.3          text contrast ≥ 4.5:1 (≥ 3:1 for large text) against the painted background
 *  2.5.8          pointer targets at least 24×24 px, or spaced so a 24 px circle around each
 *                 touches no other target
 */
export interface Violation {
  rule: string
  target: string
  detail: string
}

export async function audit(page: Page): Promise<Violation[]> {
  return page.evaluate(() => {
    const out: { rule: string; target: string; detail: string }[] = []
    const describe = (el: Element): string => {
      const id = el.id ? `#${el.id}` : ''
      const cls = typeof el.className === 'string' && el.className.trim() ? `.${el.className.trim().split(/\s+/).slice(0, 2).join('.')}` : ''
      const text = (el.textContent ?? '').trim().replace(/\s+/g, ' ').slice(0, 30)
      return `${el.tagName.toLowerCase()}${id}${cls}${text ? ` "${text}"` : ''}`
    }
    const visible = (el: Element): boolean => {
      const style = getComputedStyle(el)
      if (style.visibility === 'hidden' || style.display === 'none') return false
      const r = el.getBoundingClientRect()
      if (r.width === 0 && r.height === 0) return false
      // Visually hidden (sr-only) text is for assistive technology: not painted, not a target.
      if (r.width <= 1 && r.height <= 1) return false
      return !el.closest('[hidden], [inert]')
    }
    const hiddenFromAt = (el: Element) => Boolean(el.closest('[aria-hidden="true"]'))

    // ---- document ---------------------------------------------------------------------------
    if (!document.documentElement.lang) out.push({ rule: 'html-lang', target: 'html', detail: 'no lang attribute' })
    if (!document.title.trim()) out.push({ rule: 'document-title', target: 'title', detail: 'empty title' })
    const mains = [...document.querySelectorAll('main, [role="main"]')].filter(visible)
    if (mains.length !== 1) out.push({ rule: 'landmark-main', target: 'main', detail: `${mains.length} main landmarks` })
    const h1s = [...document.querySelectorAll('h1, [role="heading"][aria-level="1"]')].filter((el) => visible(el) || el.getBoundingClientRect().width <= 1)
    if (h1s.length === 0) out.push({ rule: 'page-has-heading-one', target: 'h1', detail: 'no level-1 heading' })

    // ---- ids ----------------------------------------------------------------------------------
    const ids = new Map<string, number>()
    for (const el of document.querySelectorAll('[id]')) ids.set(el.id, (ids.get(el.id) ?? 0) + 1)
    for (const [id, n] of ids) if (n > 1 && id) out.push({ rule: 'duplicate-id', target: `#${id}`, detail: `${n} elements` })

    // ---- names ---------------------------------------------------------------------------------
    const nameOf = (el: Element): string => {
      const label = el.getAttribute('aria-label')?.trim()
      if (label) return label
      const by = el.getAttribute('aria-labelledby')
      if (by) {
        const text = by.split(/\s+/).map((id) => document.getElementById(id)?.textContent ?? '').join(' ').trim()
        if (text) return text
      }
      if (el instanceof HTMLInputElement || el instanceof HTMLSelectElement || el instanceof HTMLTextAreaElement) {
        const labels = [...(el.labels ?? [])].map((l) => l.textContent ?? '').join(' ').trim()
        if (labels) return labels
        if (el instanceof HTMLInputElement && ['submit', 'button', 'reset'].includes(el.type) && el.value) return el.value
        const placeholder = el.getAttribute('placeholder')?.trim()
        if (placeholder) return placeholder
      }
      const text = (el.textContent ?? '').trim()
      if (text) return text
      const alt = [...el.querySelectorAll('img[alt], [role="img"][aria-label]')].map((i) => i.getAttribute('alt') ?? i.getAttribute('aria-label') ?? '').join(' ').trim()
      if (alt) return alt
      return el.getAttribute('title')?.trim() ?? ''
    }
    const controls = [
      ...document.querySelectorAll(
        'a[href], button, input:not([type="hidden"]), select, textarea, [role="button"], [role="link"], [role="checkbox"], [role="switch"], [role="tab"], [role="menuitem"], [role="radio"], [role="combobox"], [role="option"], [contenteditable="true"]',
      ),
    ]
    for (const el of controls) {
      if (hiddenFromAt(el)) continue
      // A native control hidden visually but kept for AT (radio inside a styled label) still needs its name.
      const shown = visible(el) || el instanceof HTMLInputElement
      if (!shown) continue
      if (!nameOf(el)) out.push({ rule: 'control-name', target: describe(el), detail: 'no accessible name' })
    }
    for (const img of document.querySelectorAll('img')) {
      if (!hiddenFromAt(img) && visible(img) && !img.hasAttribute('alt')) out.push({ rule: 'image-alt', target: describe(img), detail: 'no alt' })
    }

    // ---- focus -------------------------------------------------------------------------------
    for (const el of document.querySelectorAll('[tabindex]')) {
      if (Number(el.getAttribute('tabindex')) > 0) out.push({ rule: 'tabindex', target: describe(el), detail: `tabindex=${el.getAttribute('tabindex')}` })
    }
    const focusable = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"]), [contenteditable="true"]'
    for (const hidden of document.querySelectorAll('[aria-hidden="true"]')) {
      for (const el of hidden.querySelectorAll(focusable)) {
        if (visible(el)) out.push({ rule: 'aria-hidden-focus', target: describe(el), detail: 'focusable inside aria-hidden' })
      }
    }

    // ---- contrast ------------------------------------------------------------------------------
    const parse = (c: string): [number, number, number, number] | null => {
      const m = c.match(/rgba?\(([^)]+)\)/)
      if (!m) return null
      const p = m[1]!.split(/[ ,/]+/).filter(Boolean).map(Number)
      return [p[0]!, p[1]!, p[2]!, p[3] ?? 1]
    }
    const lum = ([r, g, b]: number[]) => {
      const f = (v: number) => {
        const s = v / 255
        return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4
      }
      return 0.2126 * f(r!) + 0.7152 * f(g!) + 0.0722 * f(b!)
    }
    const blend = (top: number[], bottom: number[]) => {
      const a = top[3]!
      return [0, 1, 2].map((i) => top[i]! * a + bottom[i]! * (1 - a)).concat(1)
    }
    /** The painted background behind an element, or null where an image or gradient makes it unknowable. */
    const backgroundOf = (start: Element): number[] | null => {
      const layers: number[][] = []
      for (let el: Element | null = start; el; el = el.parentElement) {
        const style = getComputedStyle(el)
        if (style.backgroundImage && style.backgroundImage !== 'none') return null
        const bg = parse(style.backgroundColor)
        if (bg && bg[3] > 0) {
          layers.push(bg)
          if (bg[3] >= 1) break
        }
      }
      let color = [255, 255, 255, 1]
      for (const layer of layers.reverse()) color = blend(layer, color)
      return color
    }
    const seen = new Set<Element>()
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      const el = node.parentElement
      if (!el || seen.has(el) || !(node.textContent ?? '').trim()) continue
      seen.add(el)
      if (!visible(el) || hiddenFromAt(el)) continue
      // WCAG 1.4.3 exempts disabled controls, and text that is part of a logo.
      if (el.closest('[disabled], [aria-disabled="true"], .vt-appicon, .is-unavailable')) continue
      const style = getComputedStyle(el)
      if (Number(style.opacity) === 0) continue
      const fg = parse(style.color)
      const bg = backgroundOf(el)
      if (!fg || !bg) continue
      let opacity = 1
      for (let p: Element | null = el; p; p = p.parentElement) opacity *= Number(getComputedStyle(p).opacity)
      const painted = blend([fg[0], fg[1], fg[2], fg[3] * opacity], bg)
      const l1 = lum(painted)
      const l2 = lum(bg)
      const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05)
      const size = parseFloat(style.fontSize)
      const bold = Number(style.fontWeight) >= 700
      const large = size >= 24 || (bold && size >= 18.66)
      const need = large ? 3 : 4.5
      if (ratio + 0.005 < need) out.push({ rule: 'color-contrast', target: describe(el), detail: `${ratio.toFixed(2)}:1 < ${need}:1 (${style.color} on rgb(${bg.slice(0, 3).map(Math.round).join(',')}))` })
    }

    // ---- target size ---------------------------------------------------------------------------
    // A target covered by something else at its centre (under the fixed tab bar, behind a dialog's
    // veil) cannot be hit now: it is judged where it can be, not where it is hidden.
    const covered = (el: Element) => {
      const r = el.getBoundingClientRect()
      const x = r.left + r.width / 2
      const y = r.top + r.height / 2
      if (x < 0 || y < 0 || x > innerWidth || y > innerHeight) return false
      const hit = document.elementFromPoint(x, y)
      return hit !== null && hit !== el && !el.contains(hit) && !hit.contains(el)
    }
    const targets = controls.filter((el) => visible(el) && !hiddenFromAt(el) && !covered(el) && !(el instanceof HTMLInputElement && getComputedStyle(el).opacity === '0'))
    const rects = targets.map((el) => el.getBoundingClientRect())
    targets.forEach((el, i) => {
      const r = rects[i]!
      if (r.width >= 24 && r.height >= 24) return
      // Inline links in a sentence are exempt; so is a control the user agent sizes (native inputs).
      if (el.tagName === 'A' && el.closest('p, li') && getComputedStyle(el).display === 'inline') return
      const cx = r.left + r.width / 2
      const cy = r.top + r.height / 2
      const clash = rects.findIndex((o, j) => {
        if (j === i || targets[j]!.contains(el) || el.contains(targets[j]!)) return false
        const dx = Math.max(o.left - cx, 0, cx - o.right)
        const dy = Math.max(o.top - cy, 0, cy - o.bottom)
        return Math.hypot(dx, dy) < 12
      })
      if (clash >= 0) out.push({ rule: 'target-size', target: describe(el), detail: `${Math.round(r.width)}×${Math.round(r.height)} px, closer than 12 px to ${describe(targets[clash]!)}` })
    })

    return out
  })
}
