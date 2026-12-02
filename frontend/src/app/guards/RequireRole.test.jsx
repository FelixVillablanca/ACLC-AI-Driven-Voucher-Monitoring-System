import { afterEach, describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { useAuthStore } from '@/stores/useAuthStore'
import RequireRole from './RequireRole'

// The real check is on the server (role middleware); this guard only keeps people off pages they can't use.
function renderAt(role) {
  useAuthStore.getState().setUser(role ? { id: 1, role } : null)
  render(
    <MemoryRouter initialEntries={['/admin']}>
      <Routes>
        <Route element={<RequireRole roles={['admin']} />}>
          <Route path="/admin" element={<p>Admin console</p>} />
        </Route>
        <Route path="/403" element={<p>No access</p>} />
      </Routes>
    </MemoryRouter>,
  )
}

describe('RequireRole', () => {
  afterEach(() => useAuthStore.getState().clear())

  it('lets the right role in', () => {
    renderAt('admin')
    expect(screen.getByText('Admin console')).toBeInTheDocument()
  })

  it('sends any other role to the no-access page', () => {
    renderAt('accounting_clerk')
    expect(screen.getByText('No access')).toBeInTheDocument()
    expect(screen.queryByText('Admin console')).not.toBeInTheDocument()
  })

  it('sends a missing user to the no-access page too', () => {
    renderAt(null)
    expect(screen.getByText('No access')).toBeInTheDocument()
  })
})
