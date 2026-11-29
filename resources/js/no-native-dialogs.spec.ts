import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * M6.0 B4 (TILOS): the browser's own prompt / alert / confirm never appear on the app surface — a
 * link gets the inline popover, a destructive action an undo toast (or one of the four ADR-0005
 * dialogs). The whole of resources/js is scanned (tests included only where they stub them).
 */
const root = join(__dirname, '..', '..')

function sources(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) return sources(path)
    return /\.(ts|vue|js|mjs)$/.test(name) && !/\.spec\.ts$/.test(name) ? [path] : []
  })
}

// window.prompt(…), globalThis.alert(…), self.confirm(…) and the bare global calls — not a method of
// another object (editor.confirm(), x.prompt) and not a function of our own named confirm (RemoveDialog).
const NATIVE = /(?:\b(?:window|globalThis|self)\s*\.\s*|(?<![\w$.]\s*))\b(prompt|alert|confirm)\s*\(/g

function offenders(source: string): string[] {
  const code = source.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:])\/\/.*$/gm, '$1')
  const ownFunctions = new Set([...code.matchAll(/\bfunction\s+(prompt|alert|confirm)\b/g)].map((m) => m[1]))
  return [...code.matchAll(NATIVE)].filter((m) => m[0].includes('.') || !ownFunctions.has(m[1]!)).map((m) => m[0])
}

describe('no native prompt / alert / confirm (B4)', () => {
  it('the scanner catches every form', () => {
    expect(offenders('const href = window.prompt("x")')).toHaveLength(1)
    expect(offenders('if (confirm("sure?")) go()')).toHaveLength(1)
    expect(offenders('globalThis.alert(1)')).toHaveLength(1)
    expect(offenders('async function confirm() {}\nawait confirm()')).toHaveLength(0)
    expect(offenders('dialog.confirm(); // window.prompt()')).toHaveLength(0)
  })

  it.each(sources(join(root, 'resources/js')).map((path) => relative(root, path)))('%s', (path) => {
    expect(offenders(readFileSync(join(root, path), 'utf8'))).toEqual([])
  })
})
