import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import AiCategoryNote from './AiCategoryNote'

describe('AiCategoryNote (reviewers’ pages)', () => {
  it('says the AI agrees, with its confidence', () => {
    render(<AiCategoryNote ai={{ name: 'Travel', confidence: 92, matches: true }} />)
    expect(screen.getByText(/AI agrees · 92%/)).toBeInTheDocument()
  })

  it('names the other category when the AI disagrees', () => {
    render(<AiCategoryNote ai={{ name: 'Travel', confidence: 82, matches: false }} />)
    expect(screen.getByText(/AI would say Travel/)).toBeInTheDocument()
  })

  it('shows nothing without an AI answer', () => {
    const { container } = render(<AiCategoryNote ai={null} />)
    expect(container).toBeEmptyDOMElement()
  })
})
