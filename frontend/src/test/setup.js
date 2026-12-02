// Runs before every frontend test file (vite.config.js → test.setupFiles).
// jest-dom adds readable checks such as expect(button).toBeDisabled(); cleanup removes what a test rendered.
import '@testing-library/jest-dom/vitest'
import { afterEach } from 'vitest'
import { cleanup } from '@testing-library/react'

afterEach(() => cleanup())
