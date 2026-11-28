import { afterEach, describe, expect, it, vi } from 'vitest'
import { forgetCachedApp, keepOfflinePageIn, registerServiceWorker } from './pwa'

function stubWorker() {
  const register = vi.fn().mockResolvedValue({})
  const postMessage = vi.fn()
  Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { register, controller: { postMessage } } })
  return { register, postMessage }
}

describe('pwa', () => {
  afterEach(() => {
    Reflect.deleteProperty(navigator, 'serviceWorker')
  })

  it('registers the worker for the whole site in a production build', () => {
    const { register } = stubWorker()
    registerServiceWorker(true)
    expect(register).toHaveBeenCalledWith('/sw.js', { scope: '/' })
  })

  it('never registers it while developing', () => {
    const { register } = stubWorker()
    registerServiceWorker(false)
    expect(register).not.toHaveBeenCalled()
  })

  it('does nothing where service workers do not exist', () => {
    expect(() => registerServiceWorker(true)).not.toThrow()
    expect(() => forgetCachedApp()).not.toThrow()
  })

  it('asks the worker to drop its cache on sign-out', () => {
    const { postMessage } = stubWorker()
    forgetCachedApp()
    expect(postMessage).toHaveBeenCalledWith('venttask:sign-out')
  })
})

describe('the offline page follows the account language', () => {
  afterEach(() => {
    Reflect.deleteProperty(navigator, 'serviceWorker')
    localStorage.clear()
  })

  it('asks the worker to fetch it again once per language change', async () => {
    const postMessage = vi.fn()
    Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { ready: Promise.resolve({ active: { postMessage } }) } })
    keepOfflinePageIn('hu')
    await Promise.resolve()
    await Promise.resolve()
    keepOfflinePageIn('hu')
    await Promise.resolve()
    expect(postMessage).toHaveBeenCalledTimes(1)
    expect(postMessage).toHaveBeenCalledWith({ type: 'venttask:refresh-offline', locale: 'hu' })
  })
})
