import { mergeConfig } from 'vite'
import base from './vite.config.ts'

export default mergeConfig(base, {
  server: {
    host: '127.0.0.1',
    port: 5374,
    strictPort: true,
    proxy: {
      '/api': { target: 'http://127.0.0.1:8011', changeOrigin: true },
      '/up': 'http://127.0.0.1:8011',
    },
  },
})
