import path from 'node:path'
import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const devApiOrigin = env.VITE_DEV_API_ORIGIN || 'http://127.0.0.1:9110'

  return {
    plugins: [vue()],
    base: mode === 'production' ? '/data-factory/' : '/',
    build: {
      outDir: path.resolve(__dirname, '../public/data-factory'),
      emptyOutDir: true,
    },
    server: {
      proxy: {
        '/api': {
          target: devApiOrigin,
          changeOrigin: true,
        },
      },
    },
  }
})
