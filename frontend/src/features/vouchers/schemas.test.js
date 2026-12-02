import { describe, expect, it } from 'vitest'
import { toPayload } from './schemas'

describe('toPayload', () => {
  it('sends empty optional fields as null, never as ""', () => {
    const p = toPayload({
      payee_name: '',
      payee_email: '',
      payee_type_id: '',
      voucher_type_id: '3',
      department_id: '',
      description: 'Paper',
      purpose: '',
      reference_number: '',
      due_date: '',
      bank_name: '',
      bank_account_number: '',
      bank_account_name: '',
      line_items: [{ description: 'A4', quantity: '1', unit: '', unit_price: '250.00' }],
    })
    expect(p).toMatchObject({ payee_name: null, department_id: null, voucher_type_id: '3', description: 'Paper', due_date: null })
    expect(p.line_items[0]).toEqual({ description: 'A4', quantity: '1', unit: null, unit_price: '250.00' })
    expect(p).not.toHaveProperty('amount') // the server adds up the total itself
  })
})
