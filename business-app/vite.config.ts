import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

const devHost = process.env.RESTOFLOW_DEV_HOST || '127.0.0.1'
const apiHost = process.env.RESTOFLOW_API_HOST || '127.0.0.1'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  build: {
    rolldownOptions: {
      input: ['index.html', 'qr.html'],
    },
  },
  server: {
    host: devHost,
    port: 5174,
    strictPort: true,
    proxy: {
      '/api': {
        target: `http://${apiHost}:8000`,
        changeOrigin: true,
      },
      '/up': `http://${apiHost}:8000`,
    },
  },
})
