import { readFileSync, statSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/** M6.0 B1: favicon.ico was 0 bytes and no document linked an icon. */
const root = resolve(__dirname, '../..')
const ICON_LINKS = ['<link rel="icon" href="/favicon.ico" sizes="48x48">', '<link rel="icon" href="/favicon.svg" type="image/svg+xml">']

describe('favicon (B1)', () => {
  it('ships a multi-size favicon.ico (16/32/48) made of PNG images', () => {
    const ico = readFileSync(resolve(root, 'public/favicon.ico'))
    expect(ico.length).toBeGreaterThan(0)
    expect(ico.readUInt16LE(2)).toBe(1)
    const sizes = Array.from({ length: ico.readUInt16LE(4) }, (_, i) => ico.readUInt8(6 + 16 * i))
    expect(sizes).toEqual([16, 32, 48])
    const first = ico.readUInt32LE(6 + 12)
    expect(ico.subarray(first, first + 4).toString('latin1')).toBe('\x89PNG')
  })

  it('ships favicon.svg and icon-32.png', () => {
    expect(readFileSync(resolve(root, 'public/favicon.svg'), 'utf8')).toMatch(/^<svg xmlns="http:\/\/www.w3.org\/2000\/svg"/)
    expect(statSync(resolve(root, 'public/icons/icon-32.png')).size).toBeGreaterThan(0)
  })

  it.each(['app.blade.php', 'landing.blade.php', 'legal.blade.php'])('%s links both icons', (view) => {
    const html = readFileSync(resolve(root, 'resources/views', view), 'utf8')
    for (const link of ICON_LINKS) expect(html).toContain(link)
  })
})
