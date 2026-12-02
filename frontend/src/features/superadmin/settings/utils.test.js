import { describe, expect, it } from 'vitest'
import { KEYS, draftErrors, normalizeMoney, pendingChanges } from './utils'

describe('Global settings: what counts as a change', () => {
  it('reads typed money the way the server stores it', () => {
    expect(normalizeMoney('₱50,000')).toBe('50000.00')
    expect(normalizeMoney('0025.5')).toBe('25.50')
    expect(normalizeMoney('12.345')).toBeNull()
    expect(normalizeMoney('abc')).toBeNull()
  })

  it('lists only settings that really differ from the saved value', () => {
    const saved = { [KEYS.THRESHOLD]: '50000.00', [KEYS.SENSITIVITY]: 'balanced' }
    expect(pendingChanges(saved, { [KEYS.THRESHOLD]: '50,000' })).toEqual([]) // same amount, typed differently
    expect(pendingChanges(saved, { [KEYS.SENSITIVITY]: 'strict' })).toEqual([{ key: KEYS.SENSITIVITY, from: 'balanced', to: 'strict' }])
  })

  it('explains a bad amount before anything is sent', () => {
    expect(draftErrors({ [KEYS.THRESHOLD]: 'lots' })[KEYS.THRESHOLD]).toMatch(/Type an amount/)
    expect(draftErrors({ [KEYS.OPENAI_CAP]: '5000' })[KEYS.OPENAI_CAP]).toMatch(/at most/)
    expect(draftErrors({ [KEYS.THRESHOLD]: '50000' })).toEqual({})
  })
})
