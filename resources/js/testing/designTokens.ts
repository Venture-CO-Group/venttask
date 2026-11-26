import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'

/** Test helper: the published design tokens (dist/tokens.css) as `name → value`, :root only. */
export function designTokens(): { css: string; vars: Map<string, string> } {
  const require = createRequire(import.meta.url)
  const css = readFileSync(require.resolve('@venture-co-group/design/tokens.css'), 'utf8')
  const vars = new Map<string, string>()
  for (const match of css.matchAll(/(--vt-[a-z0-9-]+)\s*:\s*([^;]+);/g)) {
    if (!vars.has(match[1]!)) vars.set(match[1]!, match[2]!.trim())
  }
  return { css, vars }
}
