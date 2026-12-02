import { requestJson } from '@/http'

/** M7.14 (Figma 167:26650): a Claude (Team) project linked to a project or a task — link only. */
export type ClaudeSubject = 'project' | 'task'

export interface ClaudeLink {
  id: string
  subject_type: ClaudeSubject
  subject_id: string
  /** Only ever https://claude.ai/project/<uuid> (the server refuses anything else; checked here again). */
  url: string
  label: string | null
  created_at: string
  updated_at: string
}

export interface ClaudeLinkResponse {
  data: ClaudeLink | null
  meta: { can_edit: boolean }
}

/** The one address shape a link may have (dev note 2) — the server's rule, byte for byte. */
export const CLAUDE_PROJECT_URL = /^https:\/\/claude\.ai\/project\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/
export const CLAUDE_LABEL_MAX = 120

export function isClaudeProjectUrl(value: string): boolean {
  return CLAUDE_PROJECT_URL.test(value)
}

/** The label's rule (the server's ClaudeProjectUrl::LABEL_PATTERN): no control, bidi, invisible or tag characters; ZWJ stays. */
const LABEL_REFUSED = /[\p{Cc}\p{Zl}\p{Zp}؜​‌‎‏‪-‮⁠-⁤⁦-⁩﻿\u{E0000}-\u{E007F}]/u

export function isPlainLabel(value: string): boolean {
  return [...value].length <= CLAUDE_LABEL_MAX && !LABEL_REFUSED.test(value)
}

/** Which field a 422 names: the server's errors object decides (`url` or `label`). */
export function refusedField(body: Record<string, unknown> | null | undefined): 'url' | 'label' {
  const errors = (body?.errors ?? {}) as Record<string, unknown>
  return 'label' in errors && !('url' in errors) ? 'label' : 'url'
}

/** The href the chip opens — null for anything that is not a Claude project address (never rendered). */
export function safeClaudeHref(url: string | null | undefined): string | null {
  return typeof url === 'string' && isClaudeProjectUrl(url) ? url : null
}

export function claudeLinkApi(slug: string, type: ClaudeSubject, id: string) {
  const url = `/api/v1/w/${encodeURIComponent(slug)}/${type === 'project' ? 'projects' : 'tasks'}/${encodeURIComponent(id)}/claude-link`
  return {
    get: () => requestJson<ClaudeLinkResponse>('GET', url),
    save: (body: { url: string; label: string | null }) => requestJson<ClaudeLinkResponse>('PUT', url, body),
    unlink: () => requestJson<{ undo_token: string; undo_expires_at: string }>('DELETE', url),
  }
}
