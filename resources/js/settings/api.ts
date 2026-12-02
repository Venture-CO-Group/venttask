import { requestJson } from '@/http'

/** M6.1: the settings modal's own endpoints — always the signed-in person's own data. */
export interface ProfileDetails {
  name: string | null
  display_name: string | null
  email: string | null
  photo_url: string | null
  job_title: string | null
  department: string | null
  bio: string | null
  version: number
  /** The form fields that save from here; the rest are edited in ventSSO (H42). */
  writable: string[]
  sso: { profile: string; security: string; privacy: string }
}

export type ProfileField = 'name' | 'display_name' | 'job_title' | 'department' | 'bio'

export type Theme = 'dark' | 'light' | 'system'
export type Density = 'comfortable' | 'compact'
export type DateFormat = 'auto' | 'medium' | 'iso'

export interface UiPreferences {
  theme: Theme
  density: Density
  date_format: DateFormat
  toast_seconds: number
  reduce_motion: boolean | null
  /** M6.4 U7 + M6.10 (Figma 155:26096): the Pomodoro's lengths, rounds and switches — set in the timer's popover. */
  pomodoro: { focus: number; short: number; long: number; rounds: number; log?: boolean; sound?: boolean; auto_start?: boolean }
  /** M6.13 (H51 (2)): the task duplicate dialog's ticks, on the account. */
  duplicate: Record<'description' | 'subtasks' | 'assignee' | 'dates' | 'labels' | 'followers' | 'projects', boolean>
}

export interface Away {
  until: string
  message: string | null
  delegate: { sub: string; name: string } | null
}

export interface OutOfOfficeSetting {
  starts_on: string
  ends_on: string
  message: string | null
  delegate: { sub: string; name: string } | null
  pause_digest: boolean
  inbox_only: boolean
  active: boolean
}

export interface OutOfOfficeInput {
  starts_on: string
  ends_on: string
  message: string | null
  delegate_sub: string | null
  pause_digest: boolean
  inbox_only: boolean
}

export const settingsApi = {
  profile: (returnPath: string) => requestJson<{ data: ProfileDetails }>('GET', `/api/v1/me/profile?return=${encodeURIComponent(returnPath)}`),
  saveProfile: (changes: Partial<Record<ProfileField, string | null>>, version: number) =>
    requestJson<{ data: ProfileDetails }>('PATCH', '/api/v1/me/profile', changes, { 'If-Match': `"${version}"`, 'Idempotency-Key': crypto.randomUUID() }),
  savePreferences: (changes: Partial<UiPreferences>) => requestJson<{ data: UiPreferences }>('PATCH', '/api/v1/me/preferences', changes),
  outOfOffice: () => requestJson<{ data: OutOfOfficeSetting | null }>('GET', '/api/v1/me/out-of-office'),
  saveOutOfOffice: (input: OutOfOfficeInput) => requestJson<{ data: OutOfOfficeSetting }>('PUT', '/api/v1/me/out-of-office', input),
  clearOutOfOffice: () => requestJson('DELETE', '/api/v1/me/out-of-office'),
}
