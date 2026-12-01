import type { VtIconName } from '@venture-co-group/ui'

/**
 * M6.10 (Figma 152:25740, dev note 2) — the helpers every page uses to draw a project's mark. What the
 * picker offers (emoji, glyphs, the ten colours) lives with the picker (picker.ts): not in every page.
 */
/** Every app hue a stored colour may name (older projects, templates); unknown → ventTask's yellow. */
const APP_HUES = ['hub', 'pay', 'sso', 'sec', 'mail', 'cookie', 'vault', 'sign', 'support', 'url', 'docs', 'studio', 'pass', 'os', 'post', 'engh', 'task']
export const hueVar = (color: string | null | undefined): string => `var(--vt-app-${color && APP_HUES.includes(color) ? color : 'task'})`

/** A glyph name (Venture icon) vs. an emoji. */
export const isGlyphIcon = (icon: string | null | undefined): icon is string => !!icon && /^[a-z0-9-]+$/.test(icon)
export const isEmojiIcon = (icon: string | null | undefined): icon is string => !!icon && !/^[a-z0-9-]+$/.test(icon)
/** A glyph name drawn with `VtIcon` (a name the icon set lacks — only via the API — draws nothing). */
export const glyphName = (icon: string | null | undefined): VtIconName | null => (isGlyphIcon(icon) ? (icon as VtIconName) : null)
