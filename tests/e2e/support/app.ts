import { IntlMessageFormat } from 'intl-messageformat'
import { readFileSync } from 'node:fs'
import { expect, type Page } from '@playwright/test'

/**
 * Helpers for the signed-in e2e account (tests/e2e/auth.setup.ts). Calls go through the page's own
 * fetch, so the session cookie and the XSRF header are exactly what the app itself sends.
 */
export const LOCALES = ['en', 'hu', 'de', 'ru', 'es'] as const
export type Locale = (typeof LOCALES)[number]

export const unique = (prefix: string) => `${prefix} ${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`

export async function call<T = unknown>(page: Page, method: string, url: string, body?: unknown, extra: Record<string, string> = {}): Promise<{ status: number; json: T }> {
  if (!page.url().startsWith('http')) await page.goto('/me/workspaces')
  return page.evaluate(
    async ([m, u, b, x]) => {
      const xsrf = decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1] ?? '')
      const response = await fetch(u as string, {
        method: m as string,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'Idempotency-Key': crypto.randomUUID(), ...(x as Record<string, string>) },
        body: b === undefined ? undefined : JSON.stringify(b),
      })
      const text = await response.text()
      return { status: response.status, json: text ? JSON.parse(text) : null }
    },
    [method, url, body, extra] as const,
  ) as Promise<{ status: number; json: T }>
}

/** The account's language for the pages that follow (the profile decides, ADR-0008). */
export async function useLocale(page: Page, locale: Locale) {
  if (!page.url().startsWith('http')) await page.goto('/me/workspaces')
  // The profile endpoint is throttled: change it only when the page is in another language.
  if ((await page.evaluate(() => document.documentElement.lang)) === locale) return
  const { status } = await call(page, 'PATCH', '/me/profile', { locale })
  expect(status).toBeLessThan(400)
}

/**
 * One of the e2e account's workspaces (0 or 1), made only when missing and then reused: a free
 * account may create three (WorkspaceLimitReached), and creating is throttled. Flows use unique titles.
 */
export async function workspace(page: Page, index: 0 | 1 = 0): Promise<{ slug: string; name: string }> {
  const list = async () =>
    (await call<{ workspaces: { slug: string; name: string }[] }>(page, 'GET', '/me/workspaces')).json.workspaces.sort((x, y) => x.slug.localeCompare(y.slug))
  let rows = await list()
  while (rows.length <= index) {
    const { status, json } = await call(page, 'POST', '/workspaces', { name: unique('E2E') })
    expect(status, JSON.stringify(json)).toBeLessThan(400)
    rows = await list()
  }
  return { slug: rows[index]!.slug, name: rows[index]!.name }
}

const made: { slug: string; id: string }[] = []
const madeTasks: { slug: string; id: string }[] = []
/** A task the flow made outside a project of its own (quick add without #project): cleaned up too. */
export function track(slug: string, id: string) {
  madeTasks.push({ slug, id })
}
export async function newProject(page: Page, slug: string, name = unique('Project')): Promise<{ id: string; name: string }> {
  const { status, json } = await call<{ data: { id: string; name: string } }>(page, 'POST', `/api/v1/w/${slug}/projects`, { name, visibility: 'workspace' })
  expect(status, JSON.stringify(json)).toBe(201)
  made.push({ slug, id: json.data.id })
  return json.data
}

/** Moves the projects a flow made to the trash, so the reused workspaces stay small (afterEach). */
/** A project the flow made through the UI (onboarding): cleaned up too. */
export function trackProject(slug: string, id: string) {
  made.push({ slug, id })
}
export async function cleanUp(page: Page) {
  while (madeTasks.length > 0) {
    const { slug, id } = madeTasks.pop()!
    await call(page, 'DELETE', `/api/v1/w/${slug}/tasks/${id}`).catch(() => undefined)
  }
  while (made.length > 0) {
    const { slug, id } = made.pop()!
    await call(page, 'DELETE', `/api/v1/w/${slug}/projects/${id}`).catch(() => undefined)
  }
}

type Messages = { [key: string]: string | Messages }
const cache = new Map<string, Messages>()
/** A message from lang/{locale}/app.json, formatted like the app does (ICU arguments and plurals). */
export function msg(locale: Locale, key: string, values: Record<string, string | number> = {}): string {
  return msgIn('app', locale, key, values)
}

/** The same from another catalogue: a lazy namespace (notifsettings) or the server's (notify). */
export function msgIn(file: string, locale: Locale, key: string, values: Record<string, string | number> = {}): string {
  const id = `${file}:${locale}`
  if (!cache.has(id)) cache.set(id, JSON.parse(readFileSync(`lang/${locale}/${file}.json`, 'utf8')) as Messages)
  let node: string | Messages | undefined = cache.get(id)
  for (const part of key.split('.')) node = typeof node === 'object' ? node[part] : undefined
  if (typeof node !== 'string') throw new Error(`missing message ${locale}:${key}`)
  if (!/[{]\w+, (plural|select)/.test(node)) return node.replace(/\{(\w+)\}/g, (_, name: string) => String(values[name] ?? `{${name}}`))
  return String(new IntlMessageFormat(node, locale).format(values))
}

/** The first word of a quick-add vocabulary list (app/Modules/Localization/Data/quickadd). */
export function word(locale: Locale, key: 'today' | 'tomorrow'): string {
  const data = JSON.parse(readFileSync(`app/Modules/Localization/Data/quickadd/${locale}.json`, 'utf8')) as Record<string, string[]>
  return data[key]![0]!
}

export const isoDay = (offset = 0) => new Date(Date.now() + offset * 86_400_000).toISOString().slice(0, 10)

export async function newTask(page: Page, slug: string, body: Record<string, unknown>): Promise<{ id: string; title: string; version: number }> {
  const { status, json } = await call<{ data: { id: string; title: string; version: number } }>(page, 'POST', `/api/v1/w/${slug}/tasks`, body)
  expect(status, JSON.stringify(json)).toBe(201)
  track(slug, json.data.id)
  return json.data
}

export async function getTask(page: Page, slug: string, id: string) {
  return (await call<{ data: Record<string, unknown> & { title: string; due_on: string | null; priority: string; assignee_sub: string | null; completed: boolean } }>(page, 'GET', `/api/v1/w/${slug}/tasks/${id}`)).json.data
}

/** The e2e account's own sub (the only member of its workspaces). */
export async function mySub(page: Page, slug: string): Promise<string> {
  return (await call<{ data: { sub: string }[] }>(page, 'GET', `/api/v1/w/${slug}/members`)).json.data[0]!.sub
}

/** Makes the server refuse the next matching write (an optimistic change must jump back). */
export async function refuseNext(page: Page, method: string, pattern: RegExp) {
  let done = false
  await page.route(pattern, async (route) => {
    if (!done && route.request().method() === method) {
      done = true
      await route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: 'refused', errors: {}, code: 'server_error' }) })
    } else {
      await route.fallback()
    }
  })
}

export const errorToast = (page: Page) => page.locator('.vt-toast--error')
