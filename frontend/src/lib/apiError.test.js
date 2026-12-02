import { describe, expect, it, vi } from 'vitest'
import { ApiError, applyFieldErrors, normalizeApiError } from './apiError'

describe('normalizeApiError', () => {
  it('reads the server’s error envelope', () => {
    const e = normalizeApiError({
      response: { status: 409, data: { message: 'Changed elsewhere', code: 'VOUCHER_CHANGED', request_id: 'r1' }, headers: {} },
    })
    expect(e).toBeInstanceOf(ApiError)
    expect(e).toMatchObject({ status: 409, code: 'VOUCHER_CHANGED', message: 'Changed elsewhere', requestId: 'r1' })
  })

  it('names an unreachable server plainly', () => {
    expect(normalizeApiError({ request: {} })).toMatchObject({ status: 0, code: 'NETWORK_ERROR' })
  })

  it('falls back to HTTP_<status> when the body has no code', () => {
    expect(normalizeApiError({ response: { status: 500, data: null, headers: {} } }).code).toBe('HTTP_500')
  })

  it('returns an ApiError unchanged', () => {
    const e = new ApiError({ message: 'x', code: 'X', status: 400 })
    expect(normalizeApiError(e)).toBe(e)
  })
})

describe('applyFieldErrors', () => {
  it('puts each 422 field error under its input', () => {
    const setError = vi.fn()
    const err = {
      response: { status: 422, data: { code: 'VALIDATION_FAILED', errors: { payee_name: ['Enter the payee.'] } }, headers: {} },
    }
    expect(applyFieldErrors(normalizeApiError(err), setError)).toBe(true)
    expect(setError).toHaveBeenCalledWith('payee_name', expect.objectContaining({ message: 'Enter the payee.' }), expect.anything())
  })
})
