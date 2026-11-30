import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * M6.0 B2: VtMenu / VtDropdown panels and the @ list are teleported to <body>, outside the shell —
 * <body> itself must carry the body font, text colour and background tokens, or they fall back to the
 * browser's serif. (The computed style of every teleported surface is checked in tests/e2e/m6-fixes.)
 */
const appCss = readFileSync(join(__dirname, '..', 'css', 'app.css'), 'utf8')
// The rule whose only selector is `body` (not the shared `html, body` reset).
const bodyRule = ([...appCss.matchAll(/(?:^|\n)\s*body\s*\{([^}]*)\}/g)].map((m) => m[1]).join(' ') || '').replace(/\s+/g, ' ')

describe('the portal root (body) is tokenised', () => {
  it('sets the body font family', () => expect(bodyRule).toMatch(/font-family: var\(--vt-font-body\)/))
  it('sets the body text style', () => expect(bodyRule).toMatch(/font: var\(--vt-type-body-m\)/))
  it('sets the text colour', () => expect(bodyRule).toMatch(/color: var\(--vt-text-primary\)/))
  it('sets the background', () => expect(bodyRule).toMatch(/background: var\(--vt-bg-base\)/))
})
