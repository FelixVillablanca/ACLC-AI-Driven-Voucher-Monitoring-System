import { describe, expect, it } from 'vitest'
import { isAiForecast, methodText, windowLabel } from './utils'

describe('forecast wording', () => {
  it('says "AI" only when the ML service made the forecast', () => {
    expect(isAiForecast('model')).toBe(true)
    expect(methodText('model')).toMatch(/AI forecast/)
    expect(isAiForecast('linear_trend')).toBe(false)
    expect(methodText('linear_trend')).toBe('Linear trend')
    expect(methodText(undefined)).toBe('Linear trend')
  })

  it('labels the forecast window', () => {
    expect(windowLabel({ months: ['Dec', 'Jan', 'Feb'] }, 3)).toBe('Next 3 months (Dec – Feb)')
    expect(windowLabel(null, 1)).toBe('Next month')
  })
})
