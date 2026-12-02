import { describe, expect, it } from 'vitest'
import { formatBytes, formatInitials, formatMoney, formatTimeAgo, formatTimeLeft, plural } from './formatters'

describe('formatters', () => {
  it('shows money in pesos with two decimals, from the API’s DECIMAL strings', () => {
    expect(formatMoney('48250')).toBe('₱48,250.00')
    expect(formatMoney(null)).toBe('₱0.00')
  })

  it('pluralises', () => {
    expect(plural(1, 'company', 'companies')).toBe('1 company')
    expect(plural(3, 'company', 'companies')).toBe('3 companies')
  })

  it('makes avatar initials, with a fallback', () => {
    expect(formatInitials({ first_name: 'Felix', last_name: 'Villablanca' })).toBe('FV')
    expect(formatInitials(null)).toBe('?')
  })

  it('says how long ago and how long until', () => {
    const now = new Date('2026-11-30T12:00:00')
    expect(formatTimeAgo('2026-11-30T11:59:40', now)).toBe('just now')
    expect(formatTimeAgo('2026-11-30T11:55:00', now)).toBe('5 min ago')
    expect(formatTimeLeft('2026-11-30T12:40:00', now)).toBe('in 40 min')
    expect(formatTimeLeft('2026-12-03T12:00:00', now)).toBe('in 3 days')
  })

  it('shows file sizes', () => {
    expect(formatBytes(null)).toBe('—')
    expect(formatBytes(1024 * 1024 * 412)).toMatch(/^412 MB$/)
  })
})
