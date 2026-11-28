import { afterEach, describe, expect, it, vi } from 'vitest'
import { HttpError, postJson, requestJson, resetNotices } from './http'

afterEach(() => vi.unstubAllGlobals())

describe('postJson', () => {
  it('sends the CSRF token only to a same-origin path', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    await expect(postJson('https://evil.example/x')).rejects.toThrow('same-origin path')
    await expect(postJson('//evil.example/x')).rejects.toThrow('same-origin')
    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('posts JSON with the XSRF cookie as header and returns the body', async () => {
    document.cookie = 'XSRF-TOKEN=abc%3D'
    const fetchMock = vi.fn().mockResolvedValue(new Response('{"ok":true}', { status: 200 }))
    vi.stubGlobal('fetch', fetchMock)
    expect(await postJson('/api/v1/x', { a: 1 })).toEqual({ ok: true })
    const [, init] = fetchMock.mock.calls[0]!
    expect(init.headers['X-XSRF-TOKEN']).toBe('abc=')
    expect(init.credentials).toBe('same-origin')
  })

  it('throws HttpError with the API error code', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{"message":"x","code":"undo_expired"}', { status: 410 })))
    await expect(postJson('/api/v1/undo/t')).rejects.toMatchObject({ status: 410, code: 'undo_expired', body: { message: 'x', code: 'undo_expired' } })
  })
})

describe('what a response tells the app (M5.5)', () => {
  afterEach(() => resetNotices())

  it('says once that the session expired, on 401 or 419', async () => {
    const heard = vi.fn()
    window.addEventListener('venttask:session-expired', heard)
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('{}', { status: 419 })))
    await expect(requestJson('GET', '/api/v1/x')).rejects.toBeInstanceOf(HttpError)
    await expect(requestJson('GET', '/api/v1/x')).rejects.toBeInstanceOf(HttpError)
    expect(heard).toHaveBeenCalledTimes(1)
    window.removeEventListener('venttask:session-expired', heard)
  })

  it('says once that a newer build answered, and nothing while the build is the same', async () => {
    const heard = vi.fn()
    window.addEventListener('venttask:new-version', heard)
    ;(window as unknown as { __venttaskVersion?: string }).__venttaskVersion = 'v1'
    const answer = (version: string) => new Response('{}', { status: 200, headers: { 'X-Venttask-Version': version } })
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(answer('v1')).mockResolvedValueOnce(answer('v2')).mockResolvedValueOnce(answer('v2')))
    await requestJson('GET', '/api/v1/x')
    expect(heard).not.toHaveBeenCalled()
    await requestJson('GET', '/api/v1/x')
    await requestJson('GET', '/api/v1/x')
    expect(heard).toHaveBeenCalledTimes(1)
    window.removeEventListener('venttask:new-version', heard)
  })
})

