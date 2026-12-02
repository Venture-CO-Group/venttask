import { idempotencyKey, requestJson } from '@/http'

/** M7.6 (ADR-0020, Figma 167:26622): Workspace settings → API keys. Never the secret, except once in `create`. */
export type ApiKeyScope = 'read' | 'write'
export type ApiKeyStatus = 'active' | 'expired' | 'revoked'

export interface ApiKey {
  id: string
  name: string
  /** `vtk_` + 4 characters — all the list ever shows of the key */
  prefix: string
  scope: ApiKeyScope
  status: ApiKeyStatus
  created_at: string
  expires_at: string
  last_used_at: string | null
  revoked_at: string | null
  revoked_by: { system: boolean; name: string | null } | null
  owner: { sub: string; name: string | null }
  mine: boolean
  can_revoke: boolean
}

export interface ApiKeyList {
  data: ApiKey[]
  /** owners and admins see every member's keys */
  can_see_all: boolean
}

export interface CreatedKey {
  data: ApiKey
  /** the secret — shown once, kept only in the reveal dialog's memory */
  token: string
}

export interface RevokedKey {
  data: ApiKey
  undo_token: string
  undo_expires_at: string
}

export function apiKeysApi(slug: string) {
  const base = `/api/v1/w/${encodeURIComponent(slug)}/api-tokens`
  return {
    list: () => requestJson<ApiKeyList>('GET', base),
    create: (body: { name: string; scope: ApiKeyScope; expires_at: string | null }) => requestJson<CreatedKey>('POST', base, body, idempotencyKey()),
    revoke: (id: string) => requestJson<RevokedKey>('DELETE', `${base}/${encodeURIComponent(id)}`),
  }
}
