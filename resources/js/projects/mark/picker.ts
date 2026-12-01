import type { VtIconName } from '@venture-co-group/ui'

/**
 * M6.10 (Figma 152:25740, dev note 2) — what the icon & colour picker offers. Emoji: a fixed, curated set (no dependency), each
 * with a translated name + search words (`iconpicker.emoji.<id>`: the name, then comma-separated words,
 * in five languages — the iconpicker namespace). Glyphs: Venture icons (`VtIcon`). Colours: the ten app identity tokens (`--vt-app-<name>`; the
 * server takes only these — ProjectColor). Only the picker's chunk loads this.
 */
export const PICKER_EMOJI = [
  ['rocket', '🚀'], ['check', '✅'], ['megaphone', '📣'], ['target', '🎯'], ['calendar', '📅'], ['bulb', '💡'], ['receipt', '🧾'], ['tools', '🛠️'],
  ['palette', '🎨'], ['package', '📦'], ['trophy', '🏆'], ['mic', '🎤'], ['books', '📚'], ['globe', '🌍'], ['speech', '💬'], ['bolt', '⚡'],
  ['chart', '📈'], ['compass', '🧭'], ['memo', '📝'], ['briefcase', '💼'], ['flag', '🏁'], ['seedling', '🌱'], ['fire', '🔥'], ['star', '⭐'],
  ['heart', '❤️'], ['house', '🏠'], ['money', '💰'], ['camera', '📷'], ['music', '🎵'], ['laptop', '💻'], ['phone', '📱'], ['lock', '🔒'],
  ['key', '🔑'], ['gift', '🎁'], ['coffee', '☕'], ['plane', '✈️'], ['car', '🚗'], ['people', '👥'], ['handshake', '🤝'], ['sparkles', '✨'],
] as const satisfies readonly (readonly [string, string])[]

export type PickerEmojiId = (typeof PICKER_EMOJI)[number][0]

/** An emoji's words for the search: the name first, then the rest; lower-case, accents kept. */
export const emojiWords = (text: string): string[] => text.split(',').map((w) => w.trim().toLocaleLowerCase()).filter(Boolean)

export const PICKER_GLYPHS = [
  'layout', 'target', 'briefcase', 'building', 'calendar', 'chart', 'pie', 'gauge',
  'clipboard', 'book', 'file', 'folder', 'inbox', 'mail', 'message', 'megaphone',
  'code', 'database', 'server', 'shield', 'globe', 'home', 'image', 'video',
  'cart', 'wallet', 'users', 'flag', 'star', 'zap', 'sparkle', 'layers',
] as const satisfies readonly VtIconName[]

export type PickerGlyph = (typeof PICKER_GLYPHS)[number]

/** The ten colour tokens, in the Figma order (yellow first: ventTask's own). */
export const PROJECT_COLORS = ['task', 'pay', 'sso', 'mail', 'sec', 'docs', 'post', 'studio', 'url', 'support'] as const
export type ProjectColor = (typeof PROJECT_COLORS)[number]

