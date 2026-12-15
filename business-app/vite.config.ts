import { fileURLToPath } from 'node:url'
import { defineConfig, searchForWorkspaceRoot } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

const devHost = process.env.RESTOFLOW_DEV_HOST || '127.0.0.1'
const apiHost = process.env.RESTOFLOW_API_HOST || '127.0.0.1'
const apiPort = process.env.RESTOFLOW_API_PORT || '8000'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  resolve: { dedupe: ['react', 'react-dom'] },
  build: {
    rolldownOptions: {
      input: ['index.html', 'qr.html'],
    },
  },
  server: {
    fs: { allow: [searchForWorkspaceRoot(process.cwd()), fileURLToPath(new URL('../lite-ui', import.meta.url))] },
    host: devHost,
    port: 5174,
    strictPort: true,
    proxy: {
      '/api': {
        target: `http://${apiHost}:${apiPort}`,
        changeOrigin: true,
      },
      '/up': `http://${apiHost}:${apiPort}`,
    },
  },
})
