import { afterEach, describe, expect, it, vi } from 'vitest'
import { HttpError, postJson } from './http'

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
