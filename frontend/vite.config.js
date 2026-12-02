import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import path from 'path'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react()],
  // Frontend tests (Phase 7, 2026-11-30): `npm test`. jsdom = a pretend browser page inside Node,
  // so components can be rendered and clicked without opening a real browser.
  test: {
    environment: 'jsdom',
    setupFiles: './src/test/setup.js',
    css: false,
  },
  resolve: {
    alias: {
      '@': path.resolve(import.meta.dirname, './src'),
    },
  },
  server: {
    port: 5173,
    // Fail loudly instead of quietly moving to 5174 (the backend only trusts :5173 for login cookies)
    strictPort: true,
    proxy : {
      //Forward API requests to the backend server
      '/api' : {
        target: 'http://localhost:8000',
        changeOrigin: true,
        secure: false,
      },
      //Forward Sanctum cookie requests to the backend server 
      '/sanctum' : {
        target: 'http://localhost:8000',
        changeOrigin:true,
        secure:false,
      }
    }
  }
})
