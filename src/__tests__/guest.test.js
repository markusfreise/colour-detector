import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useAccountStore } from '../stores/account.js'
import { useProStore } from '../stores/pro.js'

// A visitor with a sample but without an account: the app is open, everything of their own asks
// them to sign up first.
describe('guest', () => {
  let account
  let sent

  beforeEach(() => {
    setActivePinia(createPinia())
    sent = []
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
      sent.push([url.replace(/^.*\/(?=[^/]+$)/, ''), options.body ? JSON.parse(options.body) : null])
      return { ok: true, json: async () => ({ user: { email: 'painter@example.org', consent: true }, providers: [] }) }
    }))
    account = useAccountStore()
    account.enabled = true
  })
  afterEach(() => vi.unstubAllGlobals())

  it('opens the app without an account', () => {
    expect(account.ready).toBe(false)
    account.tryOut()
    expect(account.ready).toBe(true)
    expect(account.user).toBe(null)
  })

  it('is asked to sign up, somebody signed in is not', () => {
    expect(account.askToSignUp()).toBe(false)
    expect(account.signUpOpen).toBe(false)
    account.tryOut()
    expect(account.askToSignUp()).toBe(true)
    expect(account.signUpOpen).toBe(true)
  })

  it('ends with signing in', async () => {
    account.tryOut()
    account.askToSignUp()
    await account.refresh()
    expect(account.guest).toBe(false)
    expect(account.signUpOpen).toBe(false)
    expect(account.ready).toBe(true)
  })

  it('counts an event once per page, and only its name', () => {
    account.count('visit')
    account.count('visit')
    expect(sent.filter(([path]) => path === 'count')).toEqual([['count', { name: 'visit' }]])
    account.enabled = false
    account.count('recipe_seen')
    expect(sent.filter(([, body]) => body?.name === 'recipe_seen')).toEqual([])
  })

  it('gets the sign-up instead of the plans', () => {
    account.tryOut()
    const pro = useProStore()
    expect(pro.require(null, 'reason')).toBe(false)
    expect(account.signUpOpen).toBe(true)
    expect(pro.offered).toBe(false)
  })
})
