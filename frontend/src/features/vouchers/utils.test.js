import { describe, expect, it } from 'vitest'
import { centsToAmount, lineCents, statusPill } from './utils'

// The live total on the voucher form must match the server's (backend VoucherMoney, bcmath, half-up).
describe('line totals in centavos', () => {
  it('rounds half up exactly like the server: 2.5 × 19.99 = 49.98', () => {
    expect(lineCents('2.5', '19.99')).toBe(4998)
    expect(centsToAmount(lineCents('2.5', '19.99'))).toBe('49.98')
  })

  it('avoids floating-point drift (0.1 + 0.2 style errors)', () => {
    expect(lineCents('3', '0.10')).toBe(30)
    expect(lineCents('1', '12980.00') + lineCents('2.5', '19.99')).toBe(1302998) // ₱13,029.98, as in ClerkVouchersTest
  })

  it('treats empty or invalid input as zero instead of NaN', () => {
    expect(lineCents('', '')).toBe(0)
    expect(lineCents('abc', '5')).toBe(0)
  })
})

describe('status pills', () => {
  it('falls back to a neutral pill for an unknown status', () => {
    expect(statusPill('something_new')).toEqual({ tone: 'neutral', text: 'something_new' })
  })
})
