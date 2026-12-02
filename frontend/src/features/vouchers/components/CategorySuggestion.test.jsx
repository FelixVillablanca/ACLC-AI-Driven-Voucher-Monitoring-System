import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import CategorySuggestion from './CategorySuggestion'
import { suggestCategory } from '../api'

// The ML service is not called: the API function is replaced by a fake that answers what each test needs.
vi.mock('../api', () => ({ suggestCategory: vi.fn() }))

const categories = [
  { id: 1, name: 'Office supplies' },
  { id: 2, name: 'Travel' },
]
const props = { payeeName: '', purpose: '', lines: [], categories }

describe('CategorySuggestion (voucher form)', () => {
  beforeEach(() => {
    suggestCategory.mockReset() // in braces: a function RETURNED from beforeEach would run as a cleanup step
  })

  it('suggests a category and fills it on “Use it”', async () => {
    suggestCategory.mockResolvedValue({ status: 'suggested', category: { id: 1, name: 'Office supplies' }, confidence: 87 })
    const onUse = vi.fn()
    render(<CategorySuggestion {...props} description="Bond paper and toner" categoryId="" onUse={onUse} />)

    expect(await screen.findByText(/Office supplies/, {}, { timeout: 3000 })).toBeInTheDocument()
    expect(screen.getByText(/87% sure/)).toBeInTheDocument()
    expect(suggestCategory).toHaveBeenCalledWith(expect.objectContaining({ description: 'Bond paper and toner' }), expect.anything())

    await userEvent.click(screen.getByRole('button', { name: 'Use it' }))
    expect(onUse).toHaveBeenCalledWith(1)
  })

  it('says it matches when the clerk already picked that category', async () => {
    suggestCategory.mockResolvedValue({ status: 'suggested', category: { id: 2, name: 'Travel' }, confidence: 91 })
    render(<CategorySuggestion {...props} description="Bus fare to the client" categoryId="2" onUse={() => {}} />)
    expect(await screen.findByText(/Matches the AI suggestion \(91% sure\)/, {}, { timeout: 3000 })).toBeInTheDocument()
  })

  it('explains when the company has no model yet', async () => {
    suggestCategory.mockResolvedValue({ status: 'not_trained' })
    render(<CategorySuggestion {...props} description="Bond paper and toner" categoryId="" onUse={() => {}} />)
    expect(await screen.findByText(/enough reviewed vouchers/, {}, { timeout: 3000 })).toBeInTheDocument()
  })

  it('stays quiet and never asks with too little text', async () => {
    render(<CategorySuggestion {...props} description="pen" categoryId="" onUse={() => {}} />)
    await new Promise((r) => setTimeout(r, 900))
    expect(suggestCategory).not.toHaveBeenCalled()
    expect(screen.queryByRole('status')).not.toBeInTheDocument()
  })

  it('shows a calm note when the service fails', async () => {
    suggestCategory.mockRejectedValue(new Error('down'))
    render(<CategorySuggestion {...props} description="Bond paper and toner" categoryId="" onUse={() => {}} />)
    expect(await screen.findByText(/aren’t available right now/, {}, { timeout: 3000 })).toBeInTheDocument()
  })
})
